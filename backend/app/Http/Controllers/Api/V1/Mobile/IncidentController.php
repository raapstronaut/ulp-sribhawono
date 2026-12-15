<?php

namespace App\Http\Controllers\Api\V1\Mobile;

use App\Http\Controllers\Controller;
use App\Models\IncidentReport;
use App\Models\IncidentReportEvent;
use App\Models\IncidentReportMedia;
use App\Services\Incident\IncidentReportService;
use App\Services\Work\MediaStore;
use App\Support\ClientRequestId;
use App\Support\IncidentReportSchema;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * WP-06 — laporan gangguan internal untuk akun POSKO. Cakupan: POSKO tim akun (laporan POSKO lain
 * = 404). Akun non-POSKO = 403 INCIDENT_POSKO_ONLY. Pembuatan/pembaruan memerlukan flag
 * INCIDENT_REPORTING_ENABLED (403 INCIDENT_REPORTING_DISABLED); baca dan rekonsiliasi selalu aktif.
 * "Diterima" (201) ≠ "tervalidasi": lihat validation_status.
 */
class IncidentController extends Controller
{
    public function __construct(private readonly IncidentReportService $incidents) {}

    public function index(Request $request): JsonResponse
    {
        $team = IncidentReportService::poskoTeam($request->user());
        if (! IncidentReportSchema::ready()) {
            return response()->json(['data' => [], 'meta' => ['available' => false, 'server_time' => now()->toIso8601String()]]);
        }
        $status = $request->query('recovery_status');
        $page = IncidentReport::query()->where('posko_id', $team->posko_id)
            ->when(in_array($status, [IncidentReport::RECOVERY_BELUM, IncidentReport::RECOVERY_PULIH], true), fn ($q) => $q->where('recovery_status', $status))
            ->with('penyulang:id,kode_penyulang,nama_penyulang')
            ->orderByDesc('occurred_at')->paginate(30);

        return response()->json([
            'data' => $page->getCollection()->map(fn (IncidentReport $r) => $this->summary($r))->all(),
            'meta' => ['available' => true, 'page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(), 'server_time' => now()->toIso8601String()],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->incidents->assertEnabled();
        IncidentReportService::poskoTeam($request->user());
        IncidentReportSchema::assertAvailable();
        $data = $request->validate($this->rules() + [
            'client_request_id' => ['required', 'string', 'max:64'],
            'photos' => ['nullable', 'array', 'max:10'],
            'photos.*' => $this->image(),
        ]);
        $report = $this->incidents->createFromMobile($request->user(), $data, $request->file('photos', []));

        return $this->respond($this->detail($report->fresh()), 201, $report->wasRecentlyCreated);
    }

    public function show(Request $request, string $incident): JsonResponse
    {
        return $this->respond($this->detail($this->scoped($request, $incident)));
    }

    public function recovery(Request $request, string $incident): JsonResponse
    {
        $this->incidents->assertEnabled();
        $report = $this->scoped($request, $incident);
        $data = $request->validate([
            'client_request_id' => ['required', 'string', 'max:64'],
            'recovered_at' => ['required', 'date'],
            'actions_taken' => ['nullable', 'string', 'max:4000'],
            'photos' => ['nullable', 'array', 'max:10'],
            'photos.*' => $this->image(),
        ]);
        $report = $this->incidents->updateRecovery($report, $request->user(), $data, $request->file('photos', []));

        return $this->respond($this->detail($report->fresh()));
    }

    public function correction(Request $request, string $incident): JsonResponse
    {
        $this->incidents->assertEnabled();
        $report = $this->scoped($request, $incident);
        $data = $request->validate(array_map(fn (array $rule) => array_values(array_diff($rule, ['required'])) ?: ['nullable'], $this->rules()) + [
            'client_request_id' => ['required', 'string', 'max:64'],
            'note' => ['nullable', 'string', 'max:2000'],
            'photos' => ['nullable', 'array', 'max:10'],
            'photos.*' => $this->image(),
        ]);
        $input = array_intersect_key($data, array_flip(IncidentReportService::CORRECTABLE));
        $report = $this->incidents->correct($report, $request->user(), $input, $data['note'] ?? null, $request->file('photos', []), $data['client_request_id']);

        return $this->respond($this->detail($report->fresh()));
    }

    /** Rekonsiliasi setelah timeout: read-only, cakupan POSKO tim. */
    public function showByClientRequestId(Request $request, string $clientRequestId): JsonResponse
    {
        $team = IncidentReportService::poskoTeam($request->user());
        $key = ClientRequestId::fromPath($clientRequestId);
        abort_unless(IncidentReportSchema::ready(), 404, 'Laporan dengan client_request_id ini tidak ditemukan.');
        $report = IncidentReport::query()->where('posko_id', $team->posko_id)->where('client_request_id', $key)->first();
        if ($report === null) {
            // Kunci pembaruan pemulihan/koreksi juga dapat direkonsiliasi.
            $event = IncidentReportEvent::query()->where('client_request_id', $key)->first();
            $report = $event?->report;
            abort_if($report === null || $report->posko_id !== $team->posko_id, 404, 'Laporan dengan client_request_id ini tidak ditemukan.');

            return $this->respond($this->detail($report) + ['matched_event' => ['id' => $event->getKey(), 'event_type' => $event->event_type, 'created_at' => $event->created_at?->toIso8601String()]] + self::reconciliation($key, $event->event_type));
        }

        return $this->respond($this->detail($report) + self::reconciliation($key, IncidentReportEvent::TYPE_CREATED));
    }

    /**
     * WP-09A (aditif): seragam dengan rekonsiliasi lain. DITERIMA = kiriman dengan kunci ini sudah
     * ter-commit; bukan berarti disetujui TL (lihat validation_status) atau sudah pulih (recovery_status).
     * matched_event_type: CREATED untuk laporan baru, atau jenis event pemulihan/koreksi.
     * reconciled_client_request_id = kunci yang ditanyakan; client_request_id tetap kunci laporan asal.
     *
     * @return array{reconciled_client_request_id: string, submission_status: string, matched_event_type: string}
     */
    private static function reconciliation(string $key, string $eventType): array
    {
        return ['reconciled_client_request_id' => $key, 'submission_status' => 'DITERIMA', 'matched_event_type' => $eventType];
    }

    public function media(Request $request, string $incident, string $media): Response
    {
        $report = $this->scoped($request, $incident);
        $file = IncidentReportMedia::query()->where('incident_report_id', $report->getKey())->whereKey($media)->firstOrFail();
        abort_unless(Storage::disk($file->disk)->exists($file->storage_path), 404);

        return Storage::disk($file->disk)->response($file->storage_path, basename($file->storage_path), [
            'Content-Type' => $file->mime_type ?: 'application/octet-stream',
            'Cache-Control' => 'private, max-age=600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** @return array<string, array<int, mixed>> */
    private function rules(): array
    {
        return [
            'penyulang_id' => ['required', 'uuid'],
            'occurred_at' => ['required', 'date'],
            'recovered_at' => ['nullable', 'date'],
            'description' => ['required', 'string', 'max:4000'],
            'actions_taken' => ['nullable', 'string', 'max:4000'],
            'cause_code' => ['nullable', 'string', 'max:64'],
            'cause_note' => ['nullable', 'string', 'max:2000'],
            'no_tiang' => ['nullable', 'string', 'max:64'],
            'keypoint_id' => ['nullable', 'integer', 'min:1'],
            'asset_label' => ['nullable', 'string', 'max:255'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'gps_accuracy_m' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'apkt_number' => ['nullable', 'string', 'max:64'],
        ];
    }

    /** @return array<int, string> */
    private function image(): array
    {
        return ['file', 'mimes:'.implode(',', MediaStore::MIMES), 'max:'.MediaStore::MAX_KILOBYTES];
    }

    private function scoped(Request $request, string $id): IncidentReport
    {
        $team = IncidentReportService::poskoTeam($request->user());
        abort_unless(IncidentReportSchema::ready() && preg_match('/^[0-9a-f-]{36}$/i', $id), 404);

        return IncidentReport::query()->where('posko_id', $team->posko_id)->whereKey($id)->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function summary(IncidentReport $r): array
    {
        return [
            'id' => $r->getKey(),
            'code' => $r->code,
            'source' => $r->source,
            'penyulang' => $r->penyulang?->nama_penyulang,
            'occurred_at' => $r->occurred_at?->toIso8601String(),
            'recovered_at' => $r->recovered_at?->toIso8601String(),
            'duration_minutes' => $r->durationMinutes(),
            'recovery_status' => $r->recovery_status,
            'validation_status' => $r->validation_status,
            'validation_label' => $r->validationLabel(),
            'received_at' => $r->received_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function detail(IncidentReport $r): array
    {
        $r->loadMissing(['penyulang:id,kode_penyulang,nama_penyulang', 'media', 'events']);

        return $this->summary($r) + [
            'penyulang_id' => $r->penyulang_id,
            'no_tiang' => $r->no_tiang,
            'keypoint_id' => $r->keypoint_id,
            'asset_label' => $r->asset_label,
            'section_name' => $r->section_name,
            'latitude' => $r->latitude,
            'longitude' => $r->longitude,
            'description' => $r->description,
            'actions_taken' => $r->actions_taken,
            'cause_code' => $r->cause_code,
            'cause_note' => $r->cause_note,
            'apkt_number' => $r->apkt_number,
            'validation_note' => $r->validation_note,
            'client_request_id' => $r->client_request_id,
            'media' => $r->media->map(fn (IncidentReportMedia $m) => ['id' => $m->getKey(), 'photo_type' => $m->photo_type, 'sha256' => $m->sha256])->all(),
            'history' => $r->events->map(fn (IncidentReportEvent $e) => ['event_type' => $e->event_type, 'label' => $e->label(), 'note' => $e->note, 'created_at' => $e->created_at?->toIso8601String()])->all(),
        ];
    }

    /** @param array<string, mixed> $data */
    private function respond(array $data, int $status = 200, ?bool $created = null): JsonResponse
    {
        $meta = ['server_time' => now()->toIso8601String(), 'note' => 'Diterima server ≠ tervalidasi TL; lihat validation_status.'];
        if ($created !== null) {
            $meta['idempotent_replay'] = ! $created;
        }

        return response()->json(['data' => $data, 'meta' => $meta], $status);
    }
}
