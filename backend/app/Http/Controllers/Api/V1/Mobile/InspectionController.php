<?php

namespace App\Http\Controllers\Api\V1\Mobile;

use App\Http\Controllers\Controller;
use App\Models\Inspection;
use App\Models\InspectionFinding;
use App\Models\InspectionFindingMedia;
use App\Services\Inspection\InspectionService;
use App\Services\Work\MediaStore;
use App\Support\ClientRequestId;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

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

        // WP-09A (aditif): status validasi TL per kunjungan dari satu query teragregasi (tanpa N+1).
        $counts = [];
        $ids = $page->getCollection()->modelKeys();
        if ($ids !== []) {
            InspectionFinding::query()->whereIn('inspection_id', $ids)
                ->selectRaw('inspection_id, validation_status, count(*) as total, sum(case when follow_up_work_order_id is null then 0 else 1 end) as followed')
                ->groupBy('inspection_id', 'validation_status')
                ->get()
                ->each(function ($row) use (&$counts) {
                    $counts[$row->inspection_id]['status'][$row->validation_status] = (int) $row->total;
                    $counts[$row->inspection_id]['followed'] = ($counts[$row->inspection_id]['followed'] ?? 0) + (int) $row->followed;
                });
        }

        return response()->json([
            'data' => $page->getCollection()->map(fn (Inspection $i) => [
                'id' => $i->getKey(),
                'code' => $i->code,
                'visited_at' => $i->visited_at?->toIso8601String(),
                'has_finding' => $i->has_finding,
                'finding_count' => $i->findings_count,
                'client_request_id' => $i->client_request_id,
                'submission_status' => 'DITERIMA',
                'findings_by_validation_status' => self::byStatus($counts[$i->getKey()]['status'] ?? []),
                'validation_summary' => self::validationSummary((int) $i->findings_count, $counts[$i->getKey()]['status'] ?? []),
                'findings_with_follow_up' => (int) ($counts[$i->getKey()]['followed'] ?? 0),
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

    /**
     * WP-09A: detail kunjungan read-only untuk riwayat dan status validasi TL per temuan.
     * Cakupan sama dengan daftar (tim sendiri); di luar cakupan 404. Status pengiriman, validasi,
     * dan tindak lanjut dipisah. ID WO tindak lanjut tidak diekspos (WO milik tim lain).
     */
    public function show(Request $request, string $inspection): JsonResponse
    {
        $this->ensureInspector($request);
        $visit = preg_match('/^[0-9a-f-]{36}$/i', $inspection) === 1
            ? Inspection::query()->whereKey($inspection)->where('field_team_id', $request->user()->field_team_id)
                ->with(['findings' => fn ($query) => $query->withCount('media')->orderBy('created_at')->orderBy('id'), 'findings.media'])
                ->first()
            : null;
        abort_if($visit === null, 404, 'Kunjungan tidak ditemukan untuk tim Anda.');

        $findings = $visit->findings;
        $counts = $findings->countBy('validation_status')->all();

        return response()->json([
            'data' => [
                'id' => $visit->getKey(),
                'code' => $visit->code,
                'client_request_id' => $visit->client_request_id,
                'submission_status' => 'DITERIMA',
                'visited_at' => $visit->visited_at?->toIso8601String(),
                'received_at' => $visit->created_at?->toIso8601String(),
                'penyulang_id' => $visit->penyulang_id,
                'section_name' => $visit->section_name,
                'has_finding' => $visit->has_finding,
                'finding_count' => $findings->count(),
                'findings_by_validation_status' => self::byStatus($counts),
                'validation_summary' => self::validationSummary($findings->count(), $counts),
                'findings' => $findings->map(fn (InspectionFinding $f) => [
                    'id' => $f->getKey(),
                    'finding_code' => $f->finding_code,
                    'description' => $f->description,
                    'asset_label' => $f->asset_label,
                    'suggested_team_type' => $f->suggested_team_type,
                    'photo_count' => (int) $f->media_count,
                    'validation_status' => $f->validation_status,
                    'validation_label' => $f->validationLabel(),
                    // Catatan TL: alasan minta koreksi atau tolak.
                    'validation_note' => $f->validation_note,
                    'validated_at' => $f->validated_at?->toIso8601String(),
                    'has_follow_up_work_order' => $f->follow_up_work_order_id !== null,
                    // WP-09B (aditif): referensi foto bukti; berkas dibaca lewat endpoint media ber-Bearer.
                    'photos' => $f->media->sortBy('id')->values()->map(fn (InspectionFindingMedia $m) => [
                        'id' => $m->getKey(),
                        'mime_type' => $m->mime_type,
                        'size_bytes' => $m->size_bytes,
                        'captured_at' => $m->captured_at?->toIso8601String(),
                        'uploaded_at' => $m->uploaded_at?->toIso8601String(),
                        'url' => route('api.mobile.inspections.media', ['inspection' => $visit->getKey(), 'finding' => $f->getKey(), 'media' => $m->getKey()], false),
                    ])->all(),
                ])->all(),
            ],
            'meta' => ['server_time' => now()->toIso8601String()],
        ]);
    }

    /**
     * WP-09B: foto bukti temuan INSPEKSI, read-only untuk tim pemilik kunjungan.
     * Media harus milik temuan tersebut dan temuan milik kunjungan tersebut; selain itu 404.
     * Berkas privat (disk lokal), tidak dipindah ke storage publik; path tidak diekspos.
     */
    public function media(Request $request, string $inspection, string $finding, string $media): Response
    {
        $this->ensureInspector($request);
        $photo = InspectionFindingMedia::query()
            ->whereKey($media)
            ->where('inspection_finding_id', $finding)
            ->whereHas('finding', fn ($q) => $q->where('inspection_id', $inspection)
                ->whereHas('inspection', fn ($q) => $q->where('field_team_id', $request->user()->field_team_id)))
            ->first();
        abort_if($photo === null, 404, 'Foto temuan tidak ditemukan.');

        $disk = Storage::disk($photo->disk);
        abort_unless($disk->exists($photo->storage_path), 404, 'Foto temuan tidak ditemukan.');
        $mime = in_array($photo->mime_type, ['image/jpeg', 'image/png', 'image/webp', 'image/heic', 'image/heif'], true)
            ? $photo->mime_type
            : 'application/octet-stream';

        return $disk->response($photo->storage_path, basename($photo->storage_path), [
            'Content-Type' => $mime,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ], 'inline');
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

    /**
     * Empat status validasi TL selalu hadir (0 bila tidak ada); nilai lain dari DB tetap diteruskan.
     *
     * @param  array<string, int>  $counts
     * @return array<string, int>
     */
    private static function byStatus(array $counts): array
    {
        $base = array_fill_keys(array_keys(InspectionFinding::VALIDATION_LABELS), 0);
        foreach ($counts as $status => $total) {
            $base[$status] = ($base[$status] ?? 0) + (int) $total;
        }

        return $base;
    }

    /**
     * Ringkasan validasi kunjungan (bukan status pengiriman, bukan tindak lanjut):
     * TANPA_TEMUAN, PERLU_KOREKSI (ada temuan diminta koreksi), MENUNGGU_VALIDASI (ada yang belum
     * diputus), SELESAI_DIVALIDASI (semua temuan disetujui/ditolak).
     *
     * @param  array<string, int>  $counts
     */
    private static function validationSummary(int $findingCount, array $counts): string
    {
        return match (true) {
            $findingCount === 0 => 'TANPA_TEMUAN',
            ($counts[InspectionFinding::VALIDATION_PERLU_KOREKSI] ?? 0) > 0 => 'PERLU_KOREKSI',
            ($counts[InspectionFinding::VALIDATION_MENUNGGU] ?? 0) > 0 => 'MENUNGGU_VALIDASI',
            default => 'SELESAI_DIVALIDASI',
        };
    }

    private function ensureInspector(Request $request): void
    {
        abort_unless($request->user()->role === InspectionService::TEAM_ROLE, 403, 'Hanya akun tim INSPEKSI yang dapat mencatat inspeksi.');
    }
}
