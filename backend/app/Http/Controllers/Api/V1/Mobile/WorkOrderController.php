<?php

namespace App\Http\Controllers\Api\V1\Mobile;

use App\Enums\WorkOrderStatus;
use App\Http\Controllers\Controller;
use App\Models\P0Item;
use App\Models\WorkEscalation;
use App\Models\WorkOrder;
use App\Models\WorkOrderIssue;
use App\Models\WorkOrderLocationTarget;
use App\Models\WorkOrderMedia;
use App\Models\WorkOrderReport;
use App\Services\Work\FieldActor;
use App\Services\Work\FieldWorkScope;
use App\Services\Work\LocationTargetResolver;
use App\Services\Work\MediaStore;
use App\Services\Work\PoskoWorkOrderCrewReview;
use App\Services\Work\WorkOrderExecutionService;
use App\Support\ClientRequestId;
use App\Support\FieldWorkflowSchema;
use App\Support\WorkOrderManagementSchema;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Work feed dan tindakan pelaksanaan WO untuk tim lapangan. WO di luar cakupan tim
 * dibalas 404 agar keberadaan WO tim lain tidak terungkap.
 */
class WorkOrderController extends Controller
{
    public function __construct(private readonly WorkOrderExecutionService $execution) {}

    /**
     * WP-04 (aditif, opsional): revisi target dan siklus kerja yang dilihat klien saat data WO diunduh.
     * Bila dikirim dan tidak lagi berlaku, server membalas 409 WO_TARGET_CHANGED / WO_CYCLE_CHANGED.
     *
     * @return array<string, array<int, string>>
     */
    private static function revisionRules(): array
    {
        return [
            'target_revision' => ['nullable', 'integer', 'min:1'],
            'work_cycle' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function index(Request $request): JsonResponse
    {
        // Filter the authorized query before pagination, never the returned page.
        $dateRules = ['sometimes', 'required', 'string', 'date_format:Y-m-d', 'regex:/^(?!0000)[0-9]{4}-[0-9]{2}-[0-9]{2}$/D'];
        $filters = Validator::make($request->query(), [
            'scope' => ['sometimes', 'required', 'string', Rule::in(['active', 'history', 'all'])],
            'status' => ['sometimes', 'required', 'string', 'max:256'],
            'work_date' => $dateRules,
            'date_from' => $dateRules,
            'date_to' => $dateRules,
        ])->validate();

        $statuses = [];
        if (isset($filters['status'])) {
            $statuses = array_values(array_unique(array_map('trim', explode(',', $filters['status']))));
            $allowed = array_column(WorkOrderStatus::cases(), 'value');
            if (array_diff($statuses, $allowed) !== []) {
                throw ValidationException::withMessages(['status' => 'Gunakan kode status WO yang sah, dipisahkan koma.']);
            }
        }

        $from = $filters['date_from'] ?? null;
        $to = $filters['date_to'] ?? null;
        $date = $filters['work_date'] ?? null;
        if ($date !== null && ($from !== null || $to !== null)) {
            throw ValidationException::withMessages(['work_date' => 'Pilih work_date atau rentang date_from dan date_to, bukan keduanya.']);
        }
        if (($from === null) !== ($to === null)) {
            throw ValidationException::withMessages([$from === null ? 'date_from' : 'date_to' => 'Kedua batas tanggal wajib diisi.']);
        }
        if ($from !== null && $to < $from) {
            throw ValidationException::withMessages(['date_to' => 'Tanggal akhir tidak boleh sebelum tanggal awal.']);
        }

        $scope = $filters['scope'] ?? 'active';
        $query = FieldWorkScope::query($request->user())->with(['apkukTarget', 'locationTarget', 'penyulang', 'posko']);
        if ($scope === 'active') {
            $query->active()->orderBy('due_at');
            if (WorkOrderManagementSchema::ready()) {
                // WP-04: WO yang targetnya diganti berada di urutan terakhir pada jadwal yang sama.
                $query->orderByRaw('CASE WHEN priority_requeued_at IS NULL THEN 0 ELSE 1 END')->orderBy('priority_requeued_at');
            }
            $query->orderBy('code');
        } else {
            if ($scope === 'history') {
                $query->whereNotIn('status', array_map(fn ($s) => $s->value, WorkOrderStatus::active()));
            }
            $query->orderByDesc('updated_at')->orderBy('code');
        }
        if ($statuses !== []) {
            $query->whereIn('status', $statuses);
        }
        if ($date !== null) {
            $query->whereDate('work_date', $date);
        } elseif ($from !== null) {
            $query->whereDate('work_date', '>=', $from)->whereDate('work_date', '<=', $to);
        }

        $page = $query->paginate(50);

        return response()->json([
            'data' => $page->getCollection()->map(fn (WorkOrder $wo) => $this->summary($wo))->all(),
            'meta' => [
                'scope' => $scope,
                'page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
                'server_time' => now()->toIso8601String(),
            ],
        ]);
    }

    public function show(Request $request, string $workOrder, PoskoWorkOrderCrewReview $crewReview): JsonResponse
    {
        $wo = $this->scoped($request, $workOrder);
        $wo->load(['apkukTarget', 'locationTarget', 'penyulang', 'posko', 'reports.personnel', 'reports.media', 'reschedules', 'escalations.childWorkOrder', 'issues']);

        $detail = $this->escalationRelations($request, $wo, $this->detail($wo));
        if ($wo->team_type === WorkOrder::TEAM_POSKO
            && in_array($wo->work_type, [WorkOrder::TYPE_P0, WorkOrder::TYPE_PEMASANGAN_APKUK], true)) {
            // Audit informatif dihitung setelah pemeriksaan scope; tidak mengubah POST/status WO.
            $detail['crew_audit'] = $crewReview->forWorkOrder($wo);
        }

        return $this->respond($detail);
    }

    /**
     * Foto laporan privat, hanya untuk akun yang berhak melihat WO.
     */
    public function media(Request $request, string $workOrder, string $media): Response
    {
        $wo = $this->scoped($request, $workOrder);

        $photo = WorkOrderMedia::query()
            ->whereKey($media)
            ->where('work_order_id', $wo->getKey())
            ->whereNotNull('work_order_report_id')
            ->whereHas('report', fn ($query) => $query
                ->where('work_order_id', $wo->getKey()))
            ->first();

        abort_if($photo === null, 404, 'Foto laporan tidak ditemukan.');

        $disk = Storage::disk($photo->disk);

        abort_unless(
            $disk->exists($photo->storage_path),
            404,
            'Foto laporan tidak ditemukan.'
        );

        $allowedMimeTypes = [
            'image/jpeg',
            'image/png',
            'image/webp',
            'image/heic',
            'image/heif',
        ];

        $mime = in_array($photo->mime_type, $allowedMimeTypes, true)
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

    public function start(Request $request, string $workOrder): JsonResponse
    {
        $revision = $request->validate(self::revisionRules());
        $wo = $this->execution->start($this->scoped($request, $workOrder), FieldActor::mobile($request->user()), $revision);

        return $this->respond($this->summary($wo->fresh(['apkukTarget', 'locationTarget', 'penyulang', 'posko'])));
    }

    public function report(Request $request, string $workOrder): JsonResponse
    {
        $wo = $this->scoped($request, $workOrder);
        $image = ['file', 'mimes:'.implode(',', MediaStore::MIMES), 'max:'.MediaStore::MAX_KILOBYTES];
        $data = $request->validate([
            'client_request_id' => ['required', 'string', 'max:64'],
            'report_type' => ['required', 'string', Rule::in(WorkOrderExecutionService::reportTypesFor($wo))],
            'installed_quantity' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'gps_accuracy_m' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'occurred_at' => ['nullable', 'date'],
            'personnel_ids' => ['nullable', 'array', 'max:20'],
            'personnel_ids.*' => ['uuid'],
            'personnel_names' => ['nullable', 'array', 'max:20'],
            'personnel_names.*' => ['string', 'max:255'],
            'photos_before' => ['nullable', 'array', 'max:10'],
            'photos_before.*' => $image,
            'photos_after' => ['nullable', 'array', 'max:10'],
            'photos_after.*' => $image,
            'photos_evidence' => ['nullable', 'array', 'max:10'],
            'photos_evidence.*' => $image,
            // WP-05 (opsional): kondisi pohon setelah pekerjaan ROW; jarak mentah + satuan eksplisit.
            'vegetation_id_pohon' => ['nullable', 'string', 'max:64'],
            'vegetation_condition_note' => ['nullable', 'string', 'max:2000'],
            'vegetation_distance_value' => ['nullable', 'string', 'max:32'],
            'vegetation_distance_unit' => ['nullable', 'string', Rule::in(['M', 'CM', 'm', 'cm'])],
            // Kontrak rollout: build yang mengirim 1 wajib menyertakan kondisi + jarak pada laporan ROW.
            'vegetation_contract' => ['nullable', 'integer', 'min:0', 'max:9'],
        ] + self::revisionRules());

        $report = $this->execution->submitReport($wo, FieldActor::mobile($request->user()), $data, [
            'before' => $request->file('photos_before', []),
            'after' => $request->file('photos_after', []),
            'evidence' => $request->file('photos_evidence', []),
        ]);

        return $this->respond([
            'report_id' => $report->getKey(),
            'verification_status' => $report->verification_status,
            'work_order' => $this->summary($wo->fresh(['apkukTarget', 'locationTarget', 'penyulang', 'posko'])),
        ], 201, $report->wasRecentlyCreated);
    }

    /**
     * Rekonsiliasi laporan WO setelah timeout/jaringan putus. Hanya membaca: tidak membuat,
     * mengubah, atau menjalankan ulang laporan, dan tidak mengubah status WO. Cakupan = WO yang
     * terlihat lewat GET /work-orders/{id} (FieldWorkScope); laporan harus milik WO itu. WO di luar
     * cakupan, kunci milik WO lain, dan kunci yang belum ada dibalas 404 yang sama.
     */
    public function reportByClientRequestId(Request $request, string $workOrder, string $clientRequestId): JsonResponse
    {
        $wo = $this->scoped($request, $workOrder);
        $clientRequestId = ClientRequestId::fromPath($clientRequestId);

        $report = WorkOrderReport::query()
            ->where('work_order_id', $wo->getKey())
            ->where('client_request_id', $clientRequestId)
            ->withCount([
                'media as before_count' => fn ($q) => $q->where('work_order_id', $wo->getKey())->where('photo_type', WorkOrderMedia::PHOTO_BEFORE),
                'media as after_count' => fn ($q) => $q->where('work_order_id', $wo->getKey())->where('photo_type', WorkOrderMedia::PHOTO_AFTER),
                'media as total_count' => fn ($q) => $q->where('work_order_id', $wo->getKey()),
            ])
            ->first();
        abort_if($report === null, 404, 'Laporan dengan client_request_id ini tidak ditemukan pada WO ini.');

        return $this->respond([
            'client_request_id' => $report->client_request_id,
            'submission_status' => 'DITERIMA',
            'report_id' => $report->getKey(),
            'report_type' => $report->report_type,
            'verification_status' => $report->verification_status,
            'received_at' => ($report->received_at ?? $report->created_at)?->toIso8601String(),
            // photos_evidence disimpan server sebagai AFTER (lihat WorkOrderExecutionService), jadi
            // 'after' = photos_after + photos_evidence; server tidak memisahkan keduanya.
            'photo_counts' => [
                'before' => (int) $report->before_count,
                'after' => (int) $report->after_count,
                'total' => (int) $report->total_count,
            ],
            // Kontrak rekonsiliasi dibekukan (struktur persis). Revisi/siklus WP-04 dibaca dari GET /work-orders/{id}.
            'work_order' => [
                'id' => $wo->getKey(),
                'code' => $wo->code,
                'status' => $wo->status->value,
                'status_label' => $wo->status->label(),
            ],
        ]);
    }

    public function reschedule(Request $request, string $workOrder): JsonResponse
    {
        $wo = $this->scoped($request, $workOrder);
        $data = $request->validate([
            'client_request_id' => ['required', 'string', 'max:64'],
            'reason_code' => ['required', 'string', 'max:80'],
            'note' => ['required', 'string', 'min:5', 'max:2000'],
            'proposed_work_date' => ['required', 'date_format:Y-m-d'],
            'proposed_shift_code' => ['nullable', 'string', 'size:1'],
        ] + self::revisionRules());

        $reschedule = $this->execution->requestReschedule($wo, FieldActor::mobile($request->user()), $data);

        return $this->respond(['reschedule_id' => $reschedule->getKey(), 'status' => $reschedule->status], 201, $reschedule->wasRecentlyCreated);
    }

    public function escalate(Request $request, string $workOrder): JsonResponse
    {
        $wo = $this->scoped($request, $workOrder);
        $data = $request->validate([
            'client_request_id' => ['required', 'string', 'max:64'],
            'target_team_type' => ['required', 'string', 'max:24'],
            'target_work_type' => ['required', 'string', 'max:40'],
            'reason_code' => ['required', 'string', 'max:80'],
            'note' => ['required', 'string', 'min:5', 'max:2000'],
            // WP-03 (aditif, opsional): tanpa escalation_kind perilaku lama berlaku.
            'escalation_kind' => ['nullable', 'string', Rule::in(WorkEscalation::KINDS)],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'asset_label' => ['nullable', 'string', 'max:160'],
        ] + self::revisionRules());

        $escalation = $this->execution->requestEscalation($wo, FieldActor::mobile($request->user()), $data);

        return $this->respond($this->escalationData($escalation), 201, $escalation->wasRecentlyCreated);
    }

    /**
     * Rekonsiliasi limpahan setelah timeout. 404 = belum ada yang ter-commit dengan kunci ini pada WO ini.
     * DITERIMA bukan berarti disetujui: status MENUNGGU_ACC sampai TL Teknik memutuskan.
     */
    public function escalationByClientRequestId(Request $request, string $workOrder, string $clientRequestId): JsonResponse
    {
        $wo = $this->scoped($request, $workOrder);
        $key = ClientRequestId::fromPath($clientRequestId);
        $escalation = WorkEscalation::query()
            ->where('source_work_order_id', $wo->getKey())
            ->where('client_request_id', $key)
            ->first();
        abort_if($escalation === null, 404, 'Limpahan dengan client_request_id ini tidak ditemukan pada WO ini.');

        return $this->respond(['client_request_id' => $key, 'submission_status' => 'DITERIMA'] + $this->escalationData($escalation));
    }

    /**
     * @return array<string, mixed>
     */
    private function escalationData(WorkEscalation $escalation): array
    {
        return [
            'escalation_id' => $escalation->getKey(),
            'status' => $escalation->status,
            'escalation_kind' => FieldWorkflowSchema::ready() ? $escalation->escalation_kind : null,
            'target_team_type' => $escalation->target_team_type,
            'target_work_type' => $escalation->target_work_type,
            'child_work_order_id' => $escalation->child_work_order_id,
        ];
    }

    /**
     * WP-09A (aditif): relasi limpahan pada detail WO.
     * - escalations[].escalation_kind: null untuk limpahan legacy atau skema WP-03 belum ada (tidak ditebak).
     * - escalations[].child_work_order_id + child_work_order: ringkasan WO tindak lanjut.
     * - parent_work_order: pada WO anak, WO asal limpahan.
     * WO lintas tim hanya diringkas (kode, tim, jenis, status); `accessible` menyatakan apakah
     * akun ini boleh membuka detailnya. Detail/media tetap mengikuti FieldWorkScope (404 di luar cakupan).
     *
     * @param  array<string, mixed>  $detail
     * @return array<string, mixed>
     */
    private function escalationRelations(Request $request, WorkOrder $wo, array $detail): array
    {
        $kindReady = FieldWorkflowSchema::ready();
        $parentEscalation = WorkEscalation::query()->where('child_work_order_id', $wo->getKey())->with('sourceWorkOrder')->first();
        $related = $wo->escalations->pluck('child_work_order_id')->filter()
            ->push($parentEscalation?->source_work_order_id)->filter()->unique()->values()->all();
        $accessible = $related === [] ? [] : FieldWorkScope::query($request->user())->whereKey($related)->pluck('id')->flip()->all();
        $brief = fn (?WorkOrder $other): ?array => $other === null ? null : [
            'id' => $other->getKey(),
            'code' => $other->code,
            'team_type' => $other->team_type,
            'work_type' => $other->work_type,
            'status' => $other->status->value,
            'status_label' => $other->status->label(),
            'accessible' => isset($accessible[$other->getKey()]),
        ];

        $detail['escalations'] = $wo->escalations->map(fn (WorkEscalation $e) => [
            'id' => $e->getKey(),
            'status' => $e->status,
            'target_team_type' => $e->target_team_type,
            'target_work_type' => $e->target_work_type,
            'review_note' => $e->review_note,
            'escalation_kind' => $kindReady ? $e->escalation_kind : null,
            'child_work_order_id' => $e->child_work_order_id,
            'child_work_order' => $brief($e->childWorkOrder),
        ])->all();
        $detail['parent_work_order'] = $parentEscalation === null ? null : ($brief($parentEscalation->sourceWorkOrder) ?? []) + [
            'escalation_id' => $parentEscalation->getKey(),
            'escalation_kind' => $kindReady ? $parentEscalation->escalation_kind : null,
        ];

        return $detail;
    }

    public function issue(Request $request, string $workOrder): JsonResponse
    {
        $wo = $this->scoped($request, $workOrder);
        $data = $request->validate([
            'client_request_id' => ['required', 'string', 'max:64'],
            'issue_type' => ['required', 'string', Rule::in(array_keys(WorkOrderIssue::TYPE_LABELS))],
            'description' => ['required', 'string', 'min:10', 'max:2000'],
        ] + self::revisionRules());

        $issue = $this->execution->reportIssue($wo, FieldActor::mobile($request->user()), $data);

        return $this->respond(['issue_id' => $issue->getKey(), 'status' => $issue->status], 201, $issue->wasRecentlyCreated);
    }

    private function scoped(Request $request, string $id): WorkOrder
    {
        $wo = preg_match('/^[0-9a-f-]{36}$/i', $id) ? FieldWorkScope::find($request->user(), $id) : null;
        abort_if($wo === null, 404, 'WO tidak ditemukan.');

        return $wo;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  bool|null  $created  untuk pengiriman ber-client_request_id: false = replay record yang sudah ada
     */
    private function respond(array $data, int $status = 200, ?bool $created = null): JsonResponse
    {
        $meta = ['server_time' => now()->toIso8601String()];
        if ($created !== null) {
            $meta['idempotent_replay'] = ! $created;
        }

        return response()->json(['data' => $data, 'meta' => $meta], $status);
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(WorkOrder $wo): array
    {
        $coordinates = $wo->targetCoordinates();

        return [
            'id' => $wo->getKey(),
            'code' => $wo->code,
            'team_type' => $wo->team_type,
            'work_type' => $wo->work_type,
            'source' => $wo->source,
            'status' => $wo->status->value,
            'status_label' => $wo->status->label(),
            'is_overdue' => $wo->isOverdue(),
            'work_date' => $wo->work_date?->toDateString(),
            'shift_code' => $wo->shift_code,
            'scheduled_start_at' => $wo->scheduled_start_at?->toIso8601String(),
            'due_at' => $wo->due_at?->toIso8601String(),
            'penyulang' => $wo->penyulang ? ['id' => $wo->penyulang->getKey(), 'name' => $wo->penyulang->nama_penyulang] : null,
            'posko' => $wo->posko ? ['id' => $wo->posko->getKey(), 'name' => $wo->posko->nama_posko] : null,
            'section_name' => $wo->section_name,
            'target' => [
                'label' => $wo->targetLabel(),
                'latitude' => $coordinates[0] ?? null,
                'longitude' => $coordinates[1] ?? null,
                // Navigasi: aplikasi membuka Google Maps eksternal dengan koordinat ini.
                'google_maps_url' => $coordinates ? 'https://www.google.com/maps/search/?api=1&query='.$coordinates[0].','.$coordinates[1] : null,
                'apkuk_target_quantity' => $wo->apkukTarget?->target_quantity,
            ] + self::targetIdentity($wo),
            'report_types' => WorkOrderExecutionService::reportTypesFor($wo),
            // WP-04 (aditif): kirim kembali kedua nilai ini pada start/laporan/reschedule/limpahan/kendala.
            'target_revision' => $wo->currentTargetRevision(),
            'work_cycle' => $wo->currentWorkCycle(),
            'priority_requeued' => $wo->getAttribute('priority_requeued_at') !== null,
            'notes' => $wo->notes,
            // P0: keterkaitan dengan sesi PASILA dan sumber masalah (null untuk WO lain).
            'p0' => $wo->isP0() && ($p0 = $wo->loadMissing('p0Item.session:id,code')->p0Item)
                ? [
                    'id' => $p0->getKey(),
                    'code' => $p0->code,
                    // null untuk P0 lapangan dari WO harian (tanpa sesi PASILA; WP-03).
                    'pasila_session_code' => $p0->session?->code,
                    'pasila_session_id' => $p0->pasila_session_id,
                    'source_type' => $p0->source_type,
                    'source_work_order_id' => $p0->source_work_order_id,
                    'description' => $p0->description,
                    // Nilai baru MENJADI_TEMUAN hanya di monitoring_stage; `stage` tetap nilai lama.
                    'stage' => ($stage = $p0->stage()) === P0Item::STAGE_MENJADI_TEMUAN ? P0Item::STAGE_SELESAI_DITERUSKAN : $stage,
                    'monitoring_stage' => $stage,
                    'section' => $p0->section_name,
                ]
                : null,
        ];
    }

    /**
     * WP-09A (aditif): identitas target dari kunci target WO, bukan dari label tampilan.
     * - type: POHON (target VEGETASI), ASET (keypoint/aset internal), LOKASI (lokasi temuan,
     *   PASILA, temuan lapangan, atau WO asal limpahan), TIANG_APKUK (target APKUK), null bila tidak ada target.
     * - id_pohon: hanya untuk POHON, dari target_key `POHON:<id>`; null bila tidak sah.
     * - tree_origin: SPS atau INTERNAL (pohon internal TL) untuk POHON; null selain itu.
     * - report_requires_id_pohon: hanya WO ROW. true = laporan pekerjaan yang membawa data vegetasi
     *   wajib menyebut ID POHON (target bukan pohon); false = ID POHON diambil server dari target dan
     *   kiriman ID lain ditolak 422. null untuk tim lain. Aturan tetap diputuskan server.
     *
     * @return array{type: ?string, id_pohon: ?string, tree_origin: ?string, report_requires_id_pohon: ?bool}
     */
    private static function targetIdentity(WorkOrder $wo): array
    {
        $target = $wo->locationTarget;
        $type = match (true) {
            $target === null => $wo->apkukTarget !== null ? 'TIANG_APKUK' : null,
            $target->target_type === WorkOrderLocationTarget::TYPE_VEGETASI => 'POHON',
            in_array($target->target_type, [WorkOrderLocationTarget::TYPE_KEYPOINT, WorkOrderLocationTarget::TYPE_ASET_INTERNAL], true) => 'ASET',
            default => 'LOKASI',
        };
        $idPohon = null;
        if ($type === 'POHON' && str_starts_with((string) $target->target_key, LocationTargetResolver::VEGETATION_KEY_PREFIX)) {
            $idPohon = mb_substr((string) $target->target_key, mb_strlen(LocationTargetResolver::VEGETATION_KEY_PREFIX));
            $idPohon = $idPohon === '' ? null : $idPohon;
        }

        return [
            'type' => $type,
            'id_pohon' => $idPohon,
            'tree_origin' => $type === 'POHON' ? ((($target->snapshot['origin'] ?? null) === 'POHON_INTERNAL') ? 'INTERNAL' : 'SPS') : null,
            'report_requires_id_pohon' => $wo->team_type === WorkOrder::TEAM_ROW ? $type !== 'POHON' : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function detail(WorkOrder $wo): array
    {
        return $this->summary($wo) + [
            // Terbaru dahulu; pada waktu yang sama versi koreksi yang lebih tinggi di atas (WP-04).
            'reports' => $wo->reports->sortBy([
                fn ($a, $b) => $b->created_at <=> $a->created_at,
                fn ($a, $b) => ($b->getAttribute('report_revision') ?? 1) <=> ($a->getAttribute('report_revision') ?? 1),
            ])->values()->map(fn ($r) => [
                'id' => $r->getKey(),
                'report_type' => $r->report_type,
                'verification_status' => $r->verification_status,
                'verification_note' => $r->verification_note,
                'installed_quantity' => $r->installed_quantity,
                'occurred_at' => $r->occurred_at?->toIso8601String(),
                // WP-04 (aditif): versi laporan. Koreksi TL Teknik = versi baru; versi lama tetap tampil.
                'work_cycle' => (int) ($r->getAttribute('work_cycle') ?? 1),
                'target_revision' => (int) ($r->getAttribute('target_revision') ?? 1),
                'report_revision' => (int) ($r->getAttribute('report_revision') ?? 1),
                'is_current' => $r->isCurrentVersion(),
                'is_correction' => $r->isCorrection(),
                'supersedes_report_id' => $r->getAttribute('supersedes_report_id'),
                'superseded_by_report_id' => $r->getAttribute('superseded_by_report_id'),
                'correction_reason' => $r->getAttribute('correction_reason'),
                'personnel' => $r->personnel->pluck('personnel_name')->all(),
                'photos' => $r->media
                    ->filter(fn (WorkOrderMedia $photo) => $photo->work_order_id === $wo->getKey())
                    ->sortBy('id')
                    ->values()
                    ->map(fn (WorkOrderMedia $photo) => [
                        'id' => $photo->getKey(),
                        'type' => $photo->photo_type,
                        'mime_type' => $photo->mime_type,
                        'size_bytes' => $photo->size_bytes,
                        'captured_at' => $photo->captured_at?->toIso8601String(),
                        'uploaded_at' => $photo->uploaded_at?->toIso8601String(),
                        'url' => route('api.mobile.work-orders.media', [
                            'workOrder' => $wo->getKey(),
                            'media' => $photo->getKey(),
                        ], false),
                    ])->all(),
            ])->all(),
            'reschedules' => $wo->reschedules->map(fn ($r) => [
                'id' => $r->getKey(),
                'status' => $r->status,
                'reason_code' => $r->reason_code,
                'proposed_work_date' => $r->proposed_work_date?->toDateString(),
                'proposed_shift_code' => $r->proposed_shift_code,
                'review_note' => $r->review_note,
            ])->all(),
            'escalations' => $wo->escalations->map(fn ($e) => [
                'id' => $e->getKey(),
                'status' => $e->status,
                'target_team_type' => $e->target_team_type,
                'target_work_type' => $e->target_work_type,
                'review_note' => $e->review_note,
            ])->all(),
            'issues' => $wo->issues->map(fn ($i) => [
                'id' => $i->getKey(),
                'issue_type' => $i->issue_type,
                'status' => $i->status,
                'resolution_note' => $i->resolution_note,
            ])->all(),
        ];
    }
}
