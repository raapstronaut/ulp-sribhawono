<?php

namespace App\Services\Inspection;

use App\Enums\WorkOrderStatus;
use App\Models\InspectionFinding;
use App\Models\WorkOrder;
use App\Services\ApkukCandidateService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Kolam kandidat internal dari temuan INSPEKSI (WP-05). Status DITURUNKAN dari data yang ada
 * (validasi TL Teknik, rencana ROW Admin, tautan WO tindak lanjut, status WO); tidak ada kolom
 * status kedua yang dapat menyimpang. Tidak membaca SPS dan tidak membuat WO.
 *
 * Status:
 * - MENUNGGU_VALIDASI / PERLU_KOREKSI / DITOLAK: belum (atau tidak) boleh dipakai.
 * - DISETUJUI: ACC, data lengkap, tetapi tidak ada generator untuk timnya (HARSUS: terbit manual).
 * - KANDIDAT_TERSEDIA: ACC, data lengkap, siap dinilai generator POSKO (shift) atau ROW (harian).
 *   Pemetaan Section–Posko, kuota, dan konflik target aktif tetap dinilai generator saat itu.
 * - SUDAH_DITUGASKAN: punya WO tindak lanjut yang belum selesai.
 * - SUDAH_DITANGANI: WO tindak lanjut selesai.
 * - TERTAHAN: data/klasifikasi belum lengkap atau WO tindak lanjut dibatalkan (perlu keputusan TL).
 */
final class InspectionCandidatePool
{
    public const STATE_MENUNGGU_VALIDASI = 'MENUNGGU_VALIDASI';

    public const STATE_PERLU_KOREKSI = 'PERLU_KOREKSI';

    public const STATE_DITOLAK = 'DITOLAK';

    public const STATE_DISETUJUI = 'DISETUJUI';

    public const STATE_KANDIDAT_TERSEDIA = 'KANDIDAT_TERSEDIA';

    public const STATE_SUDAH_DITUGASKAN = 'SUDAH_DITUGASKAN';

    public const STATE_SUDAH_DITANGANI = 'SUDAH_DITANGANI';

    public const STATE_TERTAHAN = 'TERTAHAN';

    public const STATE_LABELS = [
        self::STATE_MENUNGGU_VALIDASI => 'Menunggu validasi',
        self::STATE_PERLU_KOREKSI => 'Perlu koreksi',
        self::STATE_DITOLAK => 'Ditolak',
        self::STATE_DISETUJUI => 'Disetujui (terbit manual)',
        self::STATE_KANDIDAT_TERSEDIA => 'Kandidat tersedia',
        self::STATE_SUDAH_DITUGASKAN => 'Sudah mendapat penugasan',
        self::STATE_SUDAH_DITANGANI => 'Sudah ditangani',
        self::STATE_TERTAHAN => 'Tertahan',
    ];

    public const REASON_LABELS = [
        'TIM_TUJUAN_BELUM_DITETAPKAN' => 'Tim tujuan (POSKO/ROW/HARSUS) belum ditetapkan.',
        'PENYULANG_TIDAK_AKTIF' => 'Penyulang inspeksi tidak aktif atau tanpa kode.',
        'NO_TIANG_TIDAK_VALID' => 'Nomor tiang APKUK kosong/tidak sah.',
        'TARGET_TIDAK_VALID' => 'Kebutuhan APKUK tidak valid.',
        'KLASIFIKASI_ROW_BELUM_DITETAPKAN' => 'Tim ROW dan jenis kerja (RABAS/PANGKAS/TEBANG) belum dipilih Admin.',
        'LOKASI_TIDAK_ADA' => 'Temuan tidak punya aset maupun koordinat.',
        'KEYPOINT_BELUM_TERKAIT' => 'HARSUS memerlukan aset keypoint terverifikasi.',
        'WO_TINDAK_LANJUT_DIBATALKAN' => 'WO tindak lanjut dibatalkan; TL perlu memutuskan ulang.',
        'DITERUSKAN_BELUM_SELESAI' => 'WO diteruskan ke tim lain; belum ada bukti penyelesaian fisik.',
        'DITERUSKAN_DIBATALKAN' => 'WO lanjutan hasil penerusan dibatalkan; TL perlu memutuskan ulang.',
    ];

    /**
     * @return array{state: string, reason: ?string}
     */
    public function classify(InspectionFinding $finding, ?array $rowPlan = null): array
    {
        if ($finding->validation_status === InspectionFinding::VALIDATION_MENUNGGU) {
            return ['state' => self::STATE_MENUNGGU_VALIDASI, 'reason' => null];
        }
        if ($finding->validation_status === InspectionFinding::VALIDATION_PERLU_KOREKSI) {
            return ['state' => self::STATE_PERLU_KOREKSI, 'reason' => null];
        }
        if ($finding->validation_status !== InspectionFinding::VALIDATION_DISETUJUI) {
            return ['state' => self::STATE_DITOLAK, 'reason' => null];
        }

        if ($finding->follow_up_work_order_id !== null) {
            return $this->followUpState($finding->followUpWorkOrder);
        }

        $penyulang = $finding->inspection?->penyulang;
        $hold = fn (string $reason): array => ['state' => self::STATE_TERTAHAN, 'reason' => $reason];

        return match ($finding->suggested_team_type) {
            WorkOrder::TEAM_POSKO => match (true) {
                in_array(ApkukCandidateService::normalizePole($finding->apkuk_no_tiang), ['', '-', 'DUMMY'], true) => $hold('NO_TIANG_TIDAK_VALID'),
                (int) $finding->apkuk_target_quantity <= 0 => $hold('TARGET_TIDAK_VALID'),
                $penyulang === null || ! $penyulang->is_active || ! filled($penyulang->kode_penyulang) => $hold('PENYULANG_TIDAK_AKTIF'),
                default => ['state' => self::STATE_KANDIDAT_TERSEDIA, 'reason' => null],
            },
            WorkOrder::TEAM_ROW => match (true) {
                $penyulang === null || ! $penyulang->is_active => $hold('PENYULANG_TIDAK_AKTIF'),
                $finding->keypoint_id === null && ($finding->latitude === null || $finding->longitude === null) => $hold('LOKASI_TIDAK_ADA'),
                $rowPlan === null || ! in_array($rowPlan['work_type'] ?? null, WorkOrder::ROW_WORK_TYPES, true) => $hold('KLASIFIKASI_ROW_BELUM_DITETAPKAN'),
                default => ['state' => self::STATE_KANDIDAT_TERSEDIA, 'reason' => null],
            },
            WorkOrder::TEAM_HARSUS => $finding->keypoint_id === null
                ? $hold('KEYPOINT_BELUM_TERKAIT')
                : ['state' => self::STATE_DISETUJUI, 'reason' => null],
            default => $hold('TIM_TUJUAN_BELUM_DITETAPKAN'),
        };
    }

    /**
     * Seluruh temuan dengan status kolam, terbaru dulu. Volume temuan internal kecil (input manual),
     * sehingga penurunan status dilakukan di PHP.
     *
     * @return Collection<int, array{finding: InspectionFinding, state: string, reason: ?string, row_plan: ?array}>
     */
    public function all(?string $team = null): Collection
    {
        $plans = self::rowPlans();

        return InspectionFinding::query()
            ->when($team !== null, fn ($q) => $q->where('suggested_team_type', $team))
            ->with(['inspection.penyulang', 'inspection.fieldTeam', 'followUpWorkOrder:id,code,status,team_type,work_type', 'keypoint'])
            ->withCount('media')
            ->orderByDesc('occurred_at')->orderByDesc('id')
            ->get()
            ->map(function (InspectionFinding $finding) use ($plans): array {
                $plan = $plans[$finding->getKey()] ?? null;

                return ['finding' => $finding, 'row_plan' => $plan] + $this->classify($finding, $plan);
            });
    }

    /** @return array<string, int> */
    public static function counts(Collection $items): array
    {
        $counts = array_fill_keys(array_keys(self::STATE_LABELS), 0);
        foreach ($items as $item) {
            $counts[$item['state']]++;
        }

        return $counts;
    }

    /** @return array<string, array{field_team_id: string, work_type: string, team_code: ?string}> */
    public static function rowPlans(): array
    {
        if (! Schema::hasTable('row_inspection_plans')) {
            return [];
        }

        return DB::table('row_inspection_plans as p')
            ->leftJoin('field_teams as t', 't.id', '=', 'p.field_team_id')
            ->get(['p.inspection_finding_id', 'p.field_team_id', 'p.work_type', 't.code as team_code'])
            ->mapWithKeys(fn (object $row) => [(string) $row->inspection_finding_id => [
                'field_team_id' => (string) $row->field_team_id,
                'work_type' => (string) $row->work_type,
                'team_code' => $row->team_code,
            ]])->all();
    }

    public static function label(string $state): string
    {
        return self::STATE_LABELS[$state] ?? $state;
    }

    /**
     * SELESAI_DITERUSKAN bukan penyelesaian fisik: telusuri WO lanjutan (parent_work_order_id)
     * sampai ada yang SELESAI. Rantai dibatasi agar data rusak tidak membuat loop.
     *
     * @return array{state: string, reason: ?string}
     */
    private function followUpState(?WorkOrder $workOrder, int $depth = 0): array
    {
        $value = self::statusOf($workOrder);
        if ($value === WorkOrderStatus::Selesai) {
            return ['state' => self::STATE_SUDAH_DITANGANI, 'reason' => null];
        }
        if ($value === WorkOrderStatus::Dibatalkan) {
            return ['state' => self::STATE_TERTAHAN, 'reason' => $depth === 0 ? 'WO_TINDAK_LANJUT_DIBATALKAN' : 'DITERUSKAN_DIBATALKAN'];
        }
        if ($value !== WorkOrderStatus::SelesaiDiteruskan || $depth >= 5) {
            return ['state' => self::STATE_SUDAH_DITUGASKAN, 'reason' => $depth === 0 && $value !== WorkOrderStatus::SelesaiDiteruskan ? null : 'DITERUSKAN_BELUM_SELESAI'];
        }
        $children = WorkOrder::query()->where('parent_work_order_id', $workOrder->getKey())->get(['id', 'status', 'parent_work_order_id']);
        if ($children->isEmpty()) {
            return ['state' => self::STATE_SUDAH_DITUGASKAN, 'reason' => 'DITERUSKAN_BELUM_SELESAI'];
        }
        $states = $children->map(fn (WorkOrder $child) => $this->followUpState($child, $depth + 1));
        if (($done = $states->firstWhere('state', self::STATE_SUDAH_DITANGANI)) !== null) {
            return $done;
        }
        if ($states->contains('state', self::STATE_SUDAH_DITUGASKAN)) {
            return ['state' => self::STATE_SUDAH_DITUGASKAN, 'reason' => 'DITERUSKAN_BELUM_SELESAI'];
        }

        return $states->first();
    }

    private static function statusOf(?WorkOrder $workOrder): ?WorkOrderStatus
    {
        $status = $workOrder?->status;

        return $status instanceof WorkOrderStatus ? $status : WorkOrderStatus::tryFrom((string) $status);
    }

    public static function reasonLabel(?string $reason): ?string
    {
        return $reason === null ? null : (self::REASON_LABELS[$reason] ?? $reason);
    }
}
