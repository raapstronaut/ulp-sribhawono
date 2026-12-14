<?php

namespace App\Services\Intelligence;

use App\Models\IncidentReport;
use App\Services\Ml\Shadow\ShadowModelArtifact;
use App\Services\Ml\Validation\MlValidationGate;
use App\Support\IncidentReportSchema;
use App\Support\OperationalArea;
use App\Support\PenyulangName;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * WP-08 D1 — ringkasan kesiapan data dalam bahasa TL Teknik.
 *
 * Membungkus MlValidationGate (tidak melemahkan atau menggantikannya) dan menambah fakta yang
 * hanya dihitung dari database: cakupan riwayat, penyebab kosong, koordinat, laporan internal
 * tervalidasi, kualitas vegetasi mentah. Tidak ada nilai yang dikarang; kosong ditampilkan kosong.
 */
final class DataReadinessSummary
{
    /** Kriteria gerbang → kalimat sederhana untuk TL. */
    private const PLAIN = [
        'data_availability' => 'Ada kejadian gangguan di setiap bulan rentang data',
        'observation_completeness' => 'Kelengkapan pencatatan gangguan dikonfirmasi pemilik data (PLN)',
        'label_coverage' => 'Setiap gangguan punya penyebab',
        'label_maturity' => 'Jendela label setiap bulan sudah lewat',
        'field_completeness' => 'Kolom inti gangguan (tanggal, penyulang, jam lepas) lengkap',
        'first_availability' => 'Diketahui kapan setiap kejadian pertama kali tercatat (bukan backfill)',
        'event_section_mapping' => 'Section lokasi gangguan tervalidasi',
        'feature_availability_contract' => 'Ada stempel kapan penyebab/Section diketahui',
        'pit_capture_history' => 'Riwayat snapshot point-in-time cukup panjang',
        'classification_change_observation' => 'Perubahan klasifikasi penyebab dapat diamati',
        'minimum_dataset' => 'Jumlah bulan data matang mencukupi',
        'maintenance_history' => 'Ada riwayat WO yang benar-benar selesai',
        'grain_alignment' => 'Satuan prediksi (Section-minggu) cocok dengan satuan kerja (tiang per shift)',
        'temporal_evaluation_contract' => 'Kontrak evaluasi berbasis waktu ada',
        'baseline_comparison' => 'Pembanding baseline retrospektif tersimpan',
        'acceptance_checklist' => 'Kriteria lulus model disahkan (ML-0)',
    ];

    public function __construct(private readonly MlValidationGate $gate) {}

    /** @return array<string, mixed> */
    public function summarize(): array
    {
        $gate = $this->gate->evaluate(storage_path());
        $criteria = [];
        foreach ($gate['criteria'] as $key => $c) {
            $criteria[] = ['key' => $key, 'label' => self::PLAIN[$key] ?? $key, 'status' => $c['status'], 'note' => $c['note'] ?? null];
        }

        return [
            'gate' => [
                'version' => $gate['version'],
                'training_ready' => $gate['training_ready'],
                'point_in_time_valid' => $gate['point_in_time_valid'],
                'operational_approved' => $gate['operational_approved'],
                'purposes' => $gate['purposes'],
            ],
            'criteria' => $criteria,
            'history' => $this->history(),
            'internal' => $this->internalIncidents(),
            'mapping' => $gate['criteria']['event_section_mapping']['evidence'] ?? [],
            'vegetation' => $this->vegetation(),
            'pit' => $gate['criteria']['pit_capture_history']['evidence'] ?? [],
            'work' => $gate['criteria']['maintenance_history']['evidence'] ?? [],
            'shadow_models' => count(glob(storage_path(ShadowModelArtifact::DIR.'/*'), GLOB_ONLYDIR) ?: []),
            'blockers' => $this->blockers($gate),
        ];
    }

    /** @return array<string, mixed> */
    private function history(): array
    {
        $row = DB::table('gangguans')->selectRaw('count(*) as n, min(tanggal_kejadian) as first, max(tanggal_kejadian) as last')->first();
        $causeEmpty = DB::table('gangguans')->where(fn ($q) => $q->whereNull('penyebab')->orWhereRaw("trim(penyebab) = ''"))->count();
        $feeders = DB::table('gangguans')->whereNotNull('penyulang')->distinct()->pluck('penyulang')
            ->map(fn ($p) => PenyulangName::canonical($p))->filter()->unique()->count();
        $months = $row->first === null ? 0 : DB::table('gangguans')->get(['tanggal_kejadian'])
            ->map(fn ($g) => substr((string) $g->tanggal_kejadian, 0, 7))->unique()->count();

        return [
            'events' => (int) $row->n,
            'first' => $row->first === null ? null : substr((string) $row->first, 0, 10),
            'last' => $row->last === null ? null : substr((string) $row->last, 0, 10),
            'months' => $months,
            'feeders' => $feeders,
            'cause_known' => (int) $row->n - $causeEmpty,
            'cause_unknown' => $causeEmpty,
            'coordinates' => 'TIDAK_ADA',
            'coordinates_note' => 'Riwayat gangguan SPS tidak memuat koordinat kejadian; lokasi hanya sampai penyulang/keypoint.',
        ];
    }

    /** @return array<string, mixed> */
    private function internalIncidents(): array
    {
        if (! IncidentReportSchema::ready()) {
            return ['schema_ready' => false];
        }
        $byStatus = IncidentReport::query()->selectRaw('validation_status, count(*) as n')->groupBy('validation_status')->pluck('n', 'validation_status')->map(fn ($n) => (int) $n)->all();
        $withCoord = 0;
        foreach (IncidentReport::query()->whereNotNull('latitude')->whereNotNull('longitude')->get(['latitude', 'longitude']) as $r) {
            $withCoord += OperationalArea::issue((float) $r->latitude, (float) $r->longitude) === null ? 1 : 0;
        }

        return [
            'schema_ready' => true,
            'total' => array_sum($byStatus),
            'by_status' => $byStatus,
            'validated' => $byStatus[IncidentReport::VALIDATION_DISETUJUI] ?? 0,
            'valid_coordinates' => $withCoord,
        ];
    }

    /** @return array<string, mixed> */
    private function vegetation(): array
    {
        $rows = Schema::hasTable('vegetasi_source_rows') ? DB::table('vegetasi_source_rows')->count() : 0;
        $byCondition = $rows === 0 ? [] : DB::table('vegetasi_source_rows')
            ->selectRaw("coalesce(nullif(upper(trim(kondisi_raw)), ''), '(KOSONG)') as k, count(*) as n")
            ->groupBy('k')->orderByDesc('n')->limit(8)->pluck('n', 'k')->map(fn ($n) => (int) $n)->all();
        $unknown = ($byCondition['UNKNOWN'] ?? 0) + ($byCondition['(KOSONG)'] ?? 0);

        return [
            'source_rows' => $rows,
            'by_condition_raw' => $byCondition,
            'unknown_or_empty' => $unknown,
            'observations' => Schema::hasTable('vegetation_observations') ? DB::table('vegetation_observations')->count() : 0,
            'note' => 'Kondisi ditampilkan mentah. UNKNOWN tidak dianggap berisiko tinggi; referensi kondisi/jarak aman belum disahkan PLN, sehingga tidak ada klasifikasi otomatis.',
        ];
    }

    /** @return array{training: array<int, string>, operational: array<int, string>} */
    private function blockers(array $gate): array
    {
        $training = [];
        foreach ($gate['criteria'] as $key => $c) {
            if ($c['status'] !== MlValidationGate::MET) {
                $training[] = (self::PLAIN[$key] ?? $key).': '.($c['status'] === MlValidationGate::UNDEFINED ? 'belum didefinisikan' : 'belum terpenuhi').'.';
            }
        }
        $operational = [
            'Gerbang validasi ML belum menyetujui pemakaian operasional (operational_approved = false).',
            'Kriteria lulus model dan aturan prioritas bisnis belum disahkan TL/PLN.',
            'Model eksperimen (shadow) hanya untuk riset; tidak menerbitkan WO dan tidak mengubah ranking operasional.',
        ];

        return ['training' => $training, 'operational' => $operational];
    }
}
