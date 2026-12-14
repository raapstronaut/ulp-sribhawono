<?php

namespace App\Http\Controllers\Api\V1\Mobile;

use App\Http\Controllers\Controller;
use App\Models\Inspection;
use App\Models\InspectionFinding;
use App\Services\Inspection\InspectionService;
use App\Services\Work\MediaStore;
use App\Support\ClientRequestId;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Kunjungan inspeksi dari akun tim INSPEKSI: dengan temuan atau "Tidak Ada Temuan".
 */
class InspectionController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->ensureInspector($request);
        $page = Inspection::query()->where('field_team_id', $request->user()->field_team_id)
            ->withCount('findings')
            ->orderByDesc('visited_at')
            ->paginate(30);

        return response()->json([
            'data' => $page->getCollection()->map(fn (Inspection $i) => [
                'id' => $i->getKey(),
                'code' => $i->code,
                'visited_at' => $i->visited_at?->toIso8601String(),
                'has_finding' => $i->has_finding,
                'finding_count' => $i->findings_count,
            ])->all(),
            'meta' => ['page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'server_time' => now()->toIso8601String()],
        ]);
    }

    /** @deprecated Gunakan ClientRequestId::RECOMMENDED_PATTERN (format saran, bukan validasi). */
    public const CLIENT_REQUEST_ID_PATTERN = ClientRequestId::RECOMMENDED_PATTERN;

    /**
     * Rekonsiliasi kiriman INSPEKSI setelah timeout/jaringan putus. Hanya membaca: tidak membuat,
     * mengubah, atau menjalankan ulang submit. 200 = kunjungan sudah ter-commit di server
     * (DITERIMA, belum tentu divalidasi Admin). 404 = tidak ada dalam cakupan tim ini, termasuk
     * kunci milik tim lain (tidak membocorkan keberadaannya) dan kiriman yang masih berjalan.
     */
    public function showByClientRequestId(Request $request, string $clientRequestId): JsonResponse
    {
        $this->ensureInspector($request);
        $clientRequestId = ClientRequestId::fromPath($clientRequestId);

        $inspection = Inspection::query()
            ->where('client_request_id', $clientRequestId)
            ->where('field_team_id', $request->user()->field_team_id)
            ->with(['findings' => fn ($query) => $query->withCount('media')])
            ->first();
        abort_if($inspection === null, 404, 'Kiriman dengan client_request_id ini tidak ditemukan untuk tim Anda.');

        $findings = $inspection->findings;
        $byStatus = array_fill_keys([InspectionFinding::VALIDATION_MENUNGGU, InspectionFinding::VALIDATION_DISETUJUI, InspectionFinding::VALIDATION_DITOLAK], 0);
        foreach ($findings as $finding) {
            $byStatus[$finding->validation_status] = ($byStatus[$finding->validation_status] ?? 0) + 1;
        }

        return response()->json([
            'data' => [
                'client_request_id' => $inspection->client_request_id,
                'submission_status' => 'DITERIMA',
                'id' => $inspection->getKey(),
                'code' => $inspection->code,
                'visited_at' => $inspection->visited_at?->toIso8601String(),
                'received_at' => $inspection->created_at?->toIso8601String(),
                'has_finding' => $inspection->has_finding,
                'finding_count' => $findings->count(),
                'findings_by_validation_status' => $byStatus,
                'findings' => $findings->map(fn (InspectionFinding $f) => [
                    'id' => $f->getKey(),
                    'finding_code' => $f->finding_code,
                    'validation_status' => $f->validation_status,
                    'photo_count' => (int) $f->media_count,
                ])->all(),
            ],
            'meta' => ['server_time' => now()->toIso8601String()],
        ]);
    }

    public function store(Request $request, InspectionService $service): JsonResponse
    {
        $this->ensureInspector($request);
        $data = $request->validate([
            'client_request_id' => ['required', 'string', 'max:64'],
            'penyulang_id' => ['required', 'uuid'],
            'section_name' => ['nullable', 'string', 'max:255'],
            'visited_at' => ['required', 'date'],
            'summary' => ['nullable', 'string', 'max:2000'],
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'gps_accuracy_m' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'personnel_ids' => ['nullable', 'array', 'max:20'],
            'personnel_ids.*' => ['uuid'],
            'personnel_names' => ['nullable', 'array', 'max:20'],
            'personnel_names.*' => ['string', 'max:255'],
            'findings' => ['nullable', 'array', 'max:30'],
            'findings.*.finding_code' => ['required', 'string', 'max:80'],
            'findings.*.description' => ['required', 'string', 'max:2000'],
            'findings.*.keypoint_id' => ['nullable', 'integer'],
            'findings.*.asset_label' => ['nullable', 'string', 'max:255'],
            'findings.*.latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'findings.*.longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'findings.*.suggested_team_type' => ['nullable', 'string', 'max:24'],
            'findings.*.apkuk_no_tiang' => ['nullable', 'string', 'max:191'],
            'findings.*.apkuk_target_quantity' => ['nullable', 'integer', 'min:1', 'max:1000'],
            // WP-05 (opsional): observasi pohon; jarak mentah + satuan eksplisit (M/CM).
            'findings.*.vegetation_id_pohon' => ['nullable', 'string', 'max:64'],
            'findings.*.vegetation_condition_note' => ['nullable', 'string', 'max:2000'],
            'findings.*.vegetation_distance_value' => ['nullable', 'string', 'max:32'],
            'findings.*.vegetation_distance_unit' => ['nullable', 'string', 'in:M,CM,m,cm'],
            'findings.*.photos' => ['nullable', 'array', 'max:10'],
            'findings.*.photos.*' => ['file', 'mimes:'.implode(',', MediaStore::MIMES), 'max:'.MediaStore::MAX_KILOBYTES],
        ]);

        $findings = [];
        foreach ($data['findings'] ?? [] as $index => $finding) {
            $finding['photos'] = $request->file("findings.{$index}.photos", []);
            $findings[] = $finding;
        }

        $user = $request->user();
        $inspection = $service->record(
            ['field_team_id' => $user->field_team_id, 'findings' => $findings] + $data,
            $user,
            $user->fieldTeam,
            Inspection::SOURCE_MOBILE,
            requirePhotos: true,
        );

        return response()->json([
            'data' => [
                'id' => $inspection->getKey(),
                'code' => $inspection->code,
                'has_finding' => $inspection->has_finding,
                'findings' => $inspection->findings()->get()->map(fn (InspectionFinding $f) => [
                    'id' => $f->getKey(),
                    'finding_code' => $f->finding_code,
                    'validation_status' => $f->validation_status,
                ])->all(),
            ],
            // Pengiriman ulang dengan client_request_id sama mengembalikan kunjungan yang sudah ada.
            'meta' => ['server_time' => now()->toIso8601String(), 'idempotent_replay' => ! $inspection->wasRecentlyCreated],
        ], 201);
    }

    private function ensureInspector(Request $request): void
    {
        abort_unless($request->user()->role === InspectionService::TEAM_ROLE, 403, 'Hanya akun tim INSPEKSI yang dapat mencatat inspeksi.');
    }
}
