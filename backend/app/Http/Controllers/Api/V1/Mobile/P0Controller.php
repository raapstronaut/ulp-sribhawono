<?php

namespace App\Http\Controllers\Api\V1\Mobile;

use App\Enums\WorkOrderStatus;
use App\Http\Controllers\Controller;
use App\Models\FieldFinding;
use App\Models\FieldTeam;
use App\Models\InspectionFinding;
use App\Models\P0Item;
use App\Models\PasilaFinding;
use App\Models\WorkOrder;
use App\Models\WorkOrderMedia;
use App\Services\Pasila\FieldP0Service;
use App\Services\ShiftService;
use App\Services\Work\FieldWorkScope;
use App\Services\Work\MediaStore;
use App\Support\ClientRequestId;
use App\Support\FieldWorkflowSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * P0 API POSKO. Baca: daftar/detail/foto. WP-03 (di balik P0_FIELD_WORKFLOW_ENABLED + skema):
 * buat P0 lapangan tanpa ACC awal, konversi P0 tidak tuntas menjadi temuan, dan rekonsiliasi
 * berdasarkan client_request_id. Pelaksanaan, laporan BEFORE/AFTER, dan verifikasi tetap lewat
 * endpoint work-orders (laporan P0 selalu menunggu verifikasi TL Teknik). P0 tidak memakai kuota.
 */
class P0Controller extends Controller
{
    private const STAGES = [
        P0Item::STAGE_AKTIF,
        P0Item::STAGE_MENUNGGU_VERIFIKASI,
        P0Item::STAGE_SELESAI,
        P0Item::STAGE_SELESAI_DITERUSKAN,
        P0Item::STAGE_TIDAK_DILANJUTKAN,
        P0Item::STAGE_MENJADI_TEMUAN,
    ];

    public function store(Request $request, FieldP0Service $service): JsonResponse
    {
        $this->assertPosko($request);
        $service->assertEnabled();
        $data = $request->validate([
            'client_request_id' => ['required', 'string', 'max:64'],
            'source_type' => ['required', 'string', Rule::in([P0Item::SOURCE_WORK_ORDER, P0Item::SOURCE_PASILA_SESSION])],
            'source_id' => ['required', 'uuid'],
            'description' => ['required', 'string', 'min:10', 'max:2000'],
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'asset_label' => ['nullable', 'string', 'max:160'],
            'section' => ['nullable', 'string', 'max:160'],
            'occurred_at' => ['nullable', 'date'],
        ]);

        $created = $service->create($request->user(), $data);

        return $this->respond($this->item($this->findScoped($request, $created->getKey())), 201, $created->wasRecentlyCreated);
    }

    public function toFinding(Request $request, string $p0, FieldP0Service $service): JsonResponse
    {
        $this->assertPosko($request);
        $service->assertEnabled();
        $item = $this->findScoped($request, $p0);
        $data = $request->validate([
            'client_request_id' => ['required', 'string', 'max:64'],
            'reason' => ['required', 'string', 'min:10', 'max:2000'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'occurred_at' => ['nullable', 'date'],
            'photos_before' => ['nullable', 'array', 'max:10'],
            'photos_before.*' => ['file', 'mimes:'.implode(',', MediaStore::MIMES), 'max:'.MediaStore::MAX_KILOBYTES],
            'photos_after' => ['nullable', 'array', 'max:10'],
            'photos_after.*' => ['file', 'mimes:'.implode(',', MediaStore::MIMES), 'max:'.MediaStore::MAX_KILOBYTES],
        ]);

        $finding = $service->convertToFinding($item, $request->user(), $data, [
            'before' => $request->file('photos_before', []),
            'after' => $request->file('photos_after', []),
        ]);

        return $this->respond($this->fieldFindingData($finding->load('media')), 201, $finding->wasRecentlyCreated);
    }

    /**
     * Rekonsiliasi setelah timeout: P0 lapangan yang dibuat tim ini dengan kunci tersebut.
     * 404 berarti belum ada yang ter-commit dengan kunci ini (kirim ulang payload yang sama aman),
     * bukan bukti kiriman sebelumnya ditolak. Diterima bukan berarti sudah diverifikasi.
     */
    public function showByClientRequestId(Request $request, string $clientRequestId): JsonResponse
    {
        $team = $this->assertPosko($request);
        $key = ClientRequestId::fromPath($clientRequestId);
        $item = FieldWorkflowSchema::ready()
            ? P0Item::query()->where('client_request_id', $key)->where('field_team_id', $team->getKey())->first()
            : null;
        abort_if($item === null, 404, 'P0 dengan client_request_id ini tidak ditemukan untuk tim ini.');
        $item = $this->findScoped($request, $item->getKey());

        return $this->respond(['client_request_id' => $key, 'submission_status' => 'DITERIMA'] + $this->item($item));
    }

    public function findingByClientRequestId(Request $request, string $p0, string $clientRequestId): JsonResponse
    {
        $item = $this->findScoped($request, $p0);
        $key = ClientRequestId::fromPath($clientRequestId);
        $finding = FieldWorkflowSchema::ready()
            ? FieldFinding::query()->with('media')->where('p0_item_id', $item->getKey())->where('client_request_id', $key)->first()
            : null;
        abort_if($finding === null, 404, 'Temuan dengan client_request_id ini tidak ditemukan pada P0 ini.');

        return $this->respond(['client_request_id' => $key, 'submission_status' => 'DITERIMA'] + $this->fieldFindingData($finding));
    }

    public function index(Request $request, ShiftService $shifts): JsonResponse
    {
        $base = $this->scopedQuery($request);

        $filters = Validator::make($request->query(), [
            'work_date' => [
                'sometimes',
                'required',
                'string',
                'date_format:Y-m-d',
                'regex:/^(?!0000)[0-9]{4}-[0-9]{2}-[0-9]{2}$/D',
            ],
            'shift_code' => [
                'sometimes',
                'required',
                'string',
                Rule::in($shifts->codes()),
            ],
            'stage' => [
                'sometimes',
                'required',
                'string',
                Rule::in(self::STAGES),
            ],
        ])->validate();

        $now = now();
        $current = $shifts->instanceAt($now);

        $date = $filters['work_date'] ?? null;
        $shift = $filters['shift_code'] ?? null;

        $listQuery = $this->scheduled(clone $base, $date, $shift);

        if (isset($filters['stage'])) {
            $listQuery = $this->atStage($listQuery, $filters['stage']);
        }

        $page = $listQuery
            ->with($this->relations())
            ->latest()
            ->orderByDesc('id')
            ->paginate(30);

        // Without explicit date/shift filters, summarize the current shift.
        // With filters, summarize the selected schedule, ignoring stage.
        $summaryDate = $date;
        $summaryShift = $shift;

        if ($date === null && $shift === null) {
            $summaryDate = $current['operational_date'];
            $summaryShift = $current['code'];
        }

        $summaryQuery = $this->scheduled(
            clone $base,
            $summaryDate,
            $summaryShift
        );

        $summary = $this->counts($summaryQuery);

        return response()->json([
            'data' => $page->getCollection()
                ->map(fn (P0Item $item) => $this->item($item))
                ->all(),
            'meta' => [
                'page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
                'server_time' => $now->toIso8601String(),
                'filters' => [
                    'work_date' => $date,
                    'shift_code' => $shift,
                    'stage' => $filters['stage'] ?? null,
                ],
                'current_shift' => [
                    'work_date' => $current['operational_date'],
                    'shift_code' => $current['code'],
                ],
                'summary' => [
                    'work_date' => $summaryDate,
                    'shift_code' => $summaryShift,
                    'target' => null,
                ] + $summary,
            ],
        ]);
    }

    public function show(Request $request, string $p0): JsonResponse
    {
        $item = $this->findScoped($request, $p0);

        $finding = $this->finding($item);
        $data = $this->item($item) + [
            'finding' => $finding
                ? $this->findingData($item, $finding)
                : null,
        ];
        // WP-09B (aditif, detail saja): foto temuan lapangan hasil "P0 tidak tuntas → temuan".
        // Terpisah dari `finding.photos` (foto temuan sumber PASILA/INSPEKSI).
        if ($data['field_finding'] !== null) {
            $fieldFinding = $item->finding->loadMissing('media');
            $data['field_finding']['photos'] = $fieldFinding->media->sortBy('id')->values()->map(fn (WorkOrderMedia $photo) => [
                'id' => $photo->getKey(),
                'type' => $photo->photo_type,
                'mime_type' => $photo->mime_type,
                'size_bytes' => $photo->size_bytes,
                'captured_at' => $photo->captured_at?->toIso8601String(),
                'uploaded_at' => $photo->uploaded_at?->toIso8601String(),
                'url' => route('api.mobile.p0.field-finding-media', ['p0' => $item->getKey(), 'media' => $photo->getKey()], false),
            ])->all();
        }

        return response()->json([
            'data' => $data,
            'meta' => ['server_time' => now()->toIso8601String()],
        ]);
    }

    public function media(
        Request $request,
        string $p0,
        string $media
    ): Response {
        $item = $this->findScoped($request, $p0);

        $finding = $this->finding($item);

        abort_if($finding === null, 404, 'Foto temuan tidak ditemukan.');

        $photo = $finding->media()->whereKey($media)->first();

        abort_if($photo === null, 404, 'Foto temuan tidak ditemukan.');

        $disk = Storage::disk($photo->disk);

        abort_unless(
            $disk->exists($photo->storage_path),
            404,
            'Foto temuan tidak ditemukan.'
        );

        $mime = in_array($photo->mime_type, [
            'image/jpeg',
            'image/png',
            'image/webp',
            'image/heic',
            'image/heif',
        ], true)
            ? $photo->mime_type
            : 'application/octet-stream';

        return $disk->response(
            $photo->storage_path,
            basename($photo->storage_path),
            [
                'Content-Type' => $mime,
                'Cache-Control' => 'private, no-store',
                'X-Content-Type-Options' => 'nosniff',
            ],
            'inline'
        );
    }

    /**
     * WP-09B: foto temuan lapangan (FieldFinding) milik P0 ini. Cakupan = P0 POSKO tim ini
     * (findScoped); media harus ber-field_finding_id temuan P0 tersebut. Berkas tidak diduplikasi:
     * baris work_order_media yang sama dengan yang disimpan saat konversi.
     */
    public function fieldFindingMedia(Request $request, string $p0, string $media): Response
    {
        $item = $this->findScoped($request, $p0);
        $fieldFinding = FieldWorkflowSchema::ready() ? $item->finding : null;
        abort_if($fieldFinding === null, 404, 'Foto temuan lapangan tidak ditemukan.');

        $photo = WorkOrderMedia::query()->whereKey($media)->where('field_finding_id', $fieldFinding->getKey())->first();
        abort_if($photo === null, 404, 'Foto temuan lapangan tidak ditemukan.');
        $disk = Storage::disk($photo->disk);
        abort_unless($disk->exists($photo->storage_path), 404, 'Foto temuan lapangan tidak ditemukan.');
        $mime = in_array($photo->mime_type, ['image/jpeg', 'image/png', 'image/webp', 'image/heic', 'image/heif'], true)
            ? $photo->mime_type
            : 'application/octet-stream';

        return $disk->response($photo->storage_path, basename($photo->storage_path), [
            'Content-Type' => $mime,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ], 'inline');
    }

    private function scopedQuery(Request $request): Builder
    {
        $account = $request->user();
        $team = $this->assertPosko($request);

        $authorized = FieldWorkScope::query($account)
            ->where('work_type', WorkOrder::TYPE_P0)
            ->select('id');

        return P0Item::query()
            ->where('posko_id', $team->posko_id)
            ->whereIn('approval_status', [
                P0Item::APPROVAL_DISETUJUI,
                P0Item::APPROVAL_TIDAK_PERLU,
            ])
            ->whereIn('work_order_id', $authorized);
    }

    private function assertPosko(Request $request): FieldTeam
    {
        $team = $request->user()->fieldTeam;

        abort_unless(
            $team !== null
                && $team->role === WorkOrder::TEAM_POSKO
                && $team->posko_id !== null,
            403,
            'Hanya akun tim POSKO yang dapat melihat P0.'
        );

        return $team;
    }

    /**
     * @return array<int, string|\Closure>
     */
    private function relations(): array
    {
        $relations = ['session:id,code', 'workOrder.escalations.childWorkOrder.fieldTeam', 'penyulang:id,kode_penyulang'];
        if (FieldWorkflowSchema::ready()) {
            $relations[] = 'finding.followUpWorkOrder';
            $relations[] = 'sourceWorkOrder:id,code,status';
        }

        return $relations;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function respond(array $data, int $status = 200, ?bool $created = null): JsonResponse
    {
        $meta = ['server_time' => now()->toIso8601String()];
        if ($created !== null) {
            $meta['idempotent_replay'] = ! $created;
        }

        return response()->json(['data' => $data, 'meta' => $meta], $status);
    }

    private function findScoped(Request $request, string $id): P0Item
    {
        $item = $this->scopedQuery($request)
            ->with($this->relations())
            ->whereKey($id)
            ->first();

        abort_if($item === null, 404, 'P0 tidak ditemukan.');

        return $item;
    }

    private function scheduled(
        Builder $query,
        ?string $date,
        ?string $shift
    ): Builder {
        return $query->whereHas('workOrder', function (Builder $wo) use ($date, $shift) {
            if ($date !== null) {
                $wo->whereDate('work_date', $date);
            }

            if ($shift !== null) {
                $wo->where('shift_code', $shift);
            }
        });
    }

    private function atStage(Builder $query, string $stage): Builder
    {
        $statuses = match ($stage) {
            P0Item::STAGE_AKTIF => [
                WorkOrderStatus::Ditugaskan->value,
                WorkOrderStatus::Dikerjakan->value,
                WorkOrderStatus::RescheduleDiajukan->value,
                WorkOrderStatus::DijadwalkanUlang->value,
            ],
            P0Item::STAGE_MENUNGGU_VERIFIKASI => [
                WorkOrderStatus::MenungguVerifikasi->value,
            ],
            P0Item::STAGE_SELESAI => [
                WorkOrderStatus::Selesai->value,
            ],
            P0Item::STAGE_SELESAI_DITERUSKAN => [
                WorkOrderStatus::SelesaiDiteruskan->value,
            ],
            P0Item::STAGE_TIDAK_DILANJUTKAN => [
                WorkOrderStatus::Dibatalkan->value,
            ],
            P0Item::STAGE_MENJADI_TEMUAN => [
                WorkOrderStatus::SelesaiDiteruskan->value,
            ],
        };

        // P0 yang menjadi temuan juga berstatus WO SELESAI_DITERUSKAN; dipisahkan lewat relasi temuan.
        if (FieldWorkflowSchema::ready()) {
            if ($stage === P0Item::STAGE_MENJADI_TEMUAN) {
                $query->whereHas('finding');
            } elseif ($stage === P0Item::STAGE_SELESAI_DITERUSKAN) {
                $query->whereDoesntHave('finding');
            }
        } elseif ($stage === P0Item::STAGE_MENJADI_TEMUAN) {
            $query->whereRaw('1 = 0');
        }

        return $query->whereHas(
            'workOrder',
            fn (Builder $wo) => $wo->whereIn('status', $statuses)
        );
    }

    private function counts(Builder $query): array
    {
        $ids = (clone $query)->select('work_order_id');

        $rows = WorkOrder::query()
            ->whereIn('id', $ids)
            ->selectRaw('status, COUNT(*) AS aggregate')
            ->groupBy('status')
            ->toBase()
            ->pluck('aggregate', 'status');

        $byStatus = [];

        foreach (WorkOrderStatus::cases() as $status) {
            $byStatus[$status->value] = (int) $rows->get($status->value, 0);
        }

        $active = $byStatus['DITUGASKAN']
            + $byStatus['DIKERJAKAN']
            + $byStatus['RESCHEDULE_DIAJUKAN']
            + $byStatus['DIJADWALKAN_ULANG'];

        $awaiting = $byStatus['MENUNGGU_VERIFIKASI'];
        $completed = $byStatus['SELESAI'];
        $cancelled = $byStatus['DIBATALKAN'];
        $forwarded = $byStatus['SELESAI_DITERUSKAN'];

        return [
            'total' => array_sum($byStatus),
            'active' => $active,
            'awaiting_verification' => $awaiting,
            'completed' => $completed,
            'cancelled' => $cancelled,
            'forwarded' => $forwarded,
            'execution_total' => $active + $awaiting + $completed,
            'resolved_total' => $completed + $forwarded + $cancelled,
            'by_status' => $byStatus,
        ];
    }

    private function item(P0Item $item): array
    {
        $monitoringStage = $item->stage();
        // `stage` tetap memakai nilai legacy agar aplikasi Flutter lama tidak
        // menghitung WO forwarded sebagai aktif. Konsumen baru memakai field aditif.
        // MENJADI_TEMUAN (WP-03) juga bukan pekerjaan aktif bagi klien lama.
        $legacyStage = in_array($monitoringStage, [P0Item::STAGE_SELESAI_DITERUSKAN, P0Item::STAGE_MENJADI_TEMUAN], true)
            ? P0Item::STAGE_TIDAK_DILANJUTKAN
            : $monitoringStage;
        $fieldFinding = FieldWorkflowSchema::ready() ? $item->finding : null;
        $forwarding = $item->workOrder->escalations
            ->first(fn ($escalation) => $escalation->childWorkOrder !== null);
        $receiver = $forwarding?->childWorkOrder;

        return [
            'id' => $item->getKey(),
            'code' => $item->code,
            // P0 lapangan dari WO harian tidak memiliki sesi PASILA (null; bukan sesi fiktif).
            'pasila_session' => $item->pasila_session_id === null ? null : [
                'id' => $item->pasila_session_id,
                'code' => $item->session?->code,
            ],
            'workflow_version' => $item->workflow_version,
            'origin' => $item->origin,
            'source_work_order' => $item->source_work_order_id === null ? null : [
                'id' => $item->source_work_order_id,
                'code' => $item->sourceWorkOrder?->code,
            ],
            'operational_date' => $item->operational_date?->toDateString(),
            'occurred_at' => $item->occurred_at?->toIso8601String(),
            'latitude' => $item->latitude === null ? null : (float) $item->latitude,
            'longitude' => $item->longitude === null ? null : (float) $item->longitude,
            'asset_label' => $item->asset_label,
            'client_request_id' => $item->client_request_id,
            'field_finding' => $fieldFinding === null ? null : $this->fieldFindingData($fieldFinding, withMedia: false),
            'stage' => $legacyStage,
            'monitoring_stage' => $monitoringStage,
            'source_type' => $item->source_type,
            'section' => $item->section_name,
            'penyulang' => $item->penyulang->kode_penyulang,
            'description' => $item->description,
            'work_order' => [
                'id' => $item->workOrder->getKey(),
                'code' => $item->workOrder->code,
                'status' => $item->workOrder->status->value,
                'work_date' => $item->workOrder->work_date?->toDateString(),
                'shift_code' => $item->workOrder->shift_code,
            ],
            'forwarding' => $receiver === null ? null : [
                'work_order' => [
                    'id' => $receiver->getKey(),
                    'code' => $receiver->code,
                    'status' => $receiver->status->value,
                ],
                'team' => [
                    'type' => $receiver->team_type,
                    'name' => $receiver->fieldTeam?->name,
                    'is_active' => $receiver->fieldTeam?->is_active,
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function fieldFindingData(FieldFinding $finding, bool $withMedia = true): array
    {
        $followUp = $finding->followUpWorkOrder;

        return [
            'id' => $finding->getKey(),
            'code' => $finding->code,
            'kind' => $finding->kind,
            'p0_item_id' => $finding->p0_item_id,
            'reason' => $finding->reason,
            'notes' => $finding->notes,
            'operational_date' => $finding->operational_date?->toDateString(),
            'shift_code' => $finding->shift_code,
            'occurred_at' => $finding->occurred_at?->toIso8601String(),
            'latitude' => $finding->latitude === null ? null : (float) $finding->latitude,
            'longitude' => $finding->longitude === null ? null : (float) $finding->longitude,
            // Diterima ≠ divalidasi: MENUNGGU_VALIDASI sampai TL Teknik memutuskan.
            'validation_status' => $finding->validation_status,
            'follow_up' => $followUp === null ? null : [
                'team_type' => $finding->follow_up_team_type,
                'work_order' => ['id' => $followUp->getKey(), 'code' => $followUp->code, 'status' => $followUp->status->value],
            ],
            'received_at' => $finding->created_at?->toIso8601String(),
        ] + ($withMedia ? [
            'photo_counts' => [
                'before' => $finding->media->where('photo_type', WorkOrderMedia::PHOTO_BEFORE)->count(),
                'after' => $finding->media->where('photo_type', WorkOrderMedia::PHOTO_AFTER)->count(),
            ],
        ] : []);
    }

    private function finding(P0Item $item): PasilaFinding|InspectionFinding|null
    {
        if ($item->source_type === P0Item::SOURCE_PASILA_FINDING) {
            return $item->pasilaFinding()
                ->where('posko_id', $item->posko_id)
                ->first();
        }

        if ($item->source_type === P0Item::SOURCE_INSPECTION_FINDING) {
            return $item->inspectionFinding()
                ->where(
                    'validation_status',
                    InspectionFinding::VALIDATION_DISETUJUI
                )
                ->first();
        }

        return null;
    }

    private function findingData(
        P0Item $item,
        PasilaFinding|InspectionFinding $finding
    ): array {
        return [
            'id' => $finding->getKey(),
            'source_type' => $item->source_type,
            'finding_code' => $finding->finding_code,
            'description' => $finding->description,
            'asset_label' => $finding->asset_label,
            'latitude' => $finding->latitude === null
                ? null
                : (float) $finding->latitude,
            'longitude' => $finding->longitude === null
                ? null
                : (float) $finding->longitude,
            'occurred_at' => $finding->occurred_at?->toIso8601String(),
            'photos' => $finding->media()
                ->orderBy('id')
                ->get()
                ->map(fn ($photo) => [
                    'id' => $photo->getKey(),
                    'mime_type' => $photo->mime_type,
                    'size_bytes' => $photo->size_bytes,
                    'captured_at' => $photo->captured_at?->toIso8601String(),
                    'uploaded_at' => $photo->uploaded_at?->toIso8601String(),
                    'url' => route('api.mobile.p0.media', [
                        'p0' => $item->getKey(),
                        'media' => $photo->getKey(),
                    ], false),
                ])->all(),
        ];
    }
}
