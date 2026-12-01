<?php

namespace App\Http\Controllers\Api\V1\Mobile;

use App\Enums\WorkOrderStatus;
use App\Http\Controllers\Controller;
use App\Models\InspectionFinding;
use App\Models\P0Item;
use App\Models\PasilaFinding;
use App\Models\WorkOrder;
use App\Services\ShiftService;
use App\Services\Work\FieldWorkScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * Read-only P0 API. Approval, verification and execution retain their
 * existing workflow. P0 has no production quota.
 */
class P0Controller extends Controller
{
    private const STAGES = [
        P0Item::STAGE_AKTIF,
        P0Item::STAGE_MENUNGGU_VERIFIKASI,
        P0Item::STAGE_SELESAI,
        P0Item::STAGE_SELESAI_DITERUSKAN,
        P0Item::STAGE_TIDAK_DILANJUTKAN,
    ];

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
            ->with(['session:id,code', 'workOrder.escalations.childWorkOrder.fieldTeam', 'penyulang:id,kode_penyulang'])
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

        return response()->json([
            'data' => $this->item($item) + [
                'finding' => $finding
                    ? $this->findingData($item, $finding)
                    : null,
            ],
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

    private function scopedQuery(Request $request): Builder
    {
        $account = $request->user();
        $team = $account->fieldTeam;

        abort_unless(
            $team !== null
                && $team->role === WorkOrder::TEAM_POSKO
                && $team->posko_id !== null,
            403,
            'Hanya akun tim POSKO yang dapat melihat P0.'
        );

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

    private function findScoped(Request $request, string $id): P0Item
    {
        $item = $this->scopedQuery($request)
            ->with(['session:id,code', 'workOrder.escalations.childWorkOrder.fieldTeam', 'penyulang:id,kode_penyulang'])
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
        };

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
        $legacyStage = $monitoringStage === P0Item::STAGE_SELESAI_DITERUSKAN
            ? P0Item::STAGE_TIDAK_DILANJUTKAN
            : $monitoringStage;
        $forwarding = $item->workOrder->escalations
            ->first(fn ($escalation) => $escalation->childWorkOrder !== null);
        $receiver = $forwarding?->childWorkOrder;

        return [
            'id' => $item->getKey(),
            'code' => $item->code,
            'pasila_session' => [
                'id' => $item->pasila_session_id,
                'code' => $item->session->code,
            ],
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
