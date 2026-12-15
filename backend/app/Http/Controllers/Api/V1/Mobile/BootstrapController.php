<?php

namespace App\Http\Controllers\Api\V1\Mobile;

use App\Http\Controllers\Controller;
use App\Models\Penyulang;
use App\Models\ReferenceCode;
use App\Models\WorkOrder;
use App\Models\WorkOrderIssue;
use App\Services\Incident\IncidentReportService;
use App\Services\Inspection\InspectionFullGeneratorPilot;
use App\Services\Inspection\InspectionService;
use App\Services\PoskoCrewRotationService;
use App\Services\ShiftService;
use App\Support\FieldWorkflowSchema;
use App\Support\IncidentReportSchema;
use App\Support\InspectionRowSchema;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Data awal aplikasi lapangan: tim, petugas aktif, kode dropdown sesuai role, shift, penyulang.
 */
class BootstrapController extends Controller
{
    public function show(Request $request, ShiftService $shifts, PoskoCrewRotationService $crews): JsonResponse
    {
        $user = $request->user();
        $team = $user->fieldTeam()->with(['personnel' => fn ($q) => $q->where('is_active', true)->orderBy('name'), 'posko'])->first();
        $role = $user->role;

        $codes = [];
        foreach (array_keys(ReferenceCode::CATEGORIES) as $category) {
            $codes[$category] = ReferenceCode::query()->activeFor($category, $role)
                ->get(['code', 'label', 'sort_order'])
                ->map(fn (ReferenceCode $code) => ['code' => $code->code, 'label' => $code->label])
                ->all();
        }

        return response()->json([
            'data' => [
                'team' => [
                    'id' => $team->getKey(),
                    'code' => $team->code,
                    'name' => $team->name,
                    'role' => $team->role,
                    'posko' => $team->posko ? ['id' => $team->posko->getKey(), 'name' => $team->posko->nama_posko] : null,
                ],
                'personnel' => $team->personnel->map(fn ($p) => ['id' => $p->getKey(), 'code' => $p->personnel_code, 'name' => $p->name])->all(),
                'reference_codes' => $codes,
                'issue_types' => collect(WorkOrderIssue::TYPE_LABELS)->map(fn ($label, $code) => ['code' => $code, 'label' => $label])->values()->all(),
                'shifts' => array_map(fn (string $code) => $shifts->describe($code), $shifts->codes()),
                'current_shift' => $shifts->current() + [
                    'operational_date' => $shifts->operationalDate(),
                    // Target produksi SYSTEM shift asal, bukan jumlah WO terjadwal/selesai.
                    'apkuk_target_per_shift' => $role === 'POSKO' && $team->posko !== null
                        ? InspectionFullGeneratorPilot::TARGET : null,
                ],
                // Field POSKO memakai satu akun induk; empat pasangan dibaca dari roster tim.
                // Rotasi belum dianggap aktif jika tanggal acuan atau pasangan belum lengkap.
                'posko_crews' => $role === 'POSKO' ? $crews->roster($team) : null,
                // Untuk akun INSPEKSI/HARSUS individual, petugas yang login bisa dikenali.
                'account_personnel' => $user->fieldPersonnel
                    ? ['id' => $user->fieldPersonnel->getKey(), 'name' => $user->fieldPersonnel->name, 'nickname' => $user->fieldPersonnel->nickname]
                    : null,
                'penyulangs' => Penyulang::query()->where('is_active', true)->orderBy('kode_penyulang')
                    ->get(['id', 'kode_penyulang', 'nama_penyulang'])
                    ->map(fn ($p) => ['id' => $p->getKey(), 'code' => $p->kode_penyulang, 'name' => $p->nama_penyulang])->all(),
                'features' => self::features((string) $role),
            ],
            'meta' => ['server_time' => now()->toIso8601String()],
        ]);
    }

    /**
     * WP-09A (aditif): kemampuan server untuk role ini, dihitung dari config runtime dan kesiapan skema.
     * Hanya informasi tampilan: setiap mutasi tetap diperiksa server (otorisasi, flag, workflow).
     * Tidak mengekspos isi .env; hanya status boolean per kemampuan.
     *
     * Tiap kemampuan: role_allowed (role boleh memakai), schema_ready (migration tersedia),
     * flag_enabled (rollout guard; null bila kemampuan tanpa flag), available (ketiganya terpenuhi).
     *
     * @return array<string, array<string, bool|null>>
     */
    private static function features(string $role): array
    {
        $feature = function (bool $roleAllowed, bool $schemaReady, ?bool $flagEnabled): array {
            return [
                'available' => $roleAllowed && $schemaReady && $flagEnabled !== false,
                'role_allowed' => $roleAllowed,
                'schema_ready' => $schemaReady,
                'flag_enabled' => $flagEnabled,
            ];
        };
        $fieldWorkflow = FieldWorkflowSchema::ready();
        $p0Flag = (bool) config('pasila.p0.field_workflow_enabled', false);
        $rowSchema = InspectionRowSchema::ready();
        $isRow = $role === WorkOrder::TEAM_ROW;

        return [
            // Laporan gangguan internal: tulis butuh flag; baca daftar tetap tanpa flag.
            'incident_reporting' => $feature($role === WorkOrder::TEAM_POSKO, IncidentReportSchema::ready(), IncidentReportService::enabled()),
            // P0 lapangan dari WO harian/PASILA dan P0 tidak tuntas menjadi temuan.
            'field_p0' => $feature($role === WorkOrder::TEAM_POSKO, $fieldWorkflow, $p0Flag),
            // Pilihan UTAMA/INDEPENDEN saat mengajukan limpahan (tanpa nilai: perilaku legacy).
            'escalation_kind' => $feature(in_array($role, [WorkOrder::TEAM_POSKO, WorkOrder::TEAM_HARSUS, WorkOrder::TEAM_ROW], true), $fieldWorkflow, $p0Flag),
            // Observasi vegetasi (laporan ROW dan temuan INSPEKSI) serta riwayat per ID POHON.
            'vegetation_observation' => $feature(in_array($role, [WorkOrder::TEAM_ROW, InspectionService::TEAM_ROLE], true), $rowSchema, null),
            // true = server mewajibkan kondisi + jarak pada SEMUA laporan pekerjaan ROW, termasuk build lama.
            'row_report_vegetation_required' => $feature($isRow, $rowSchema, (bool) config('row.report.require_vegetation', false)),
        ];
    }
}
