<?php

namespace Tests\Feature\Sync;

use App\Enums\WorkOrderStatus;
use App\Services\Sync\KeypointSyncDiff;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Operations\OperationsTestCase;

/**
 * Dampak perubahan koordinat keypoint dipisah: pernah dirujuk temuan, temuan terbuka, WO aktif, dan
 * histori pekerjaan. Rujukan temuan saja tidak pernah disebut dampak pekerjaan aktif. Data sintetis.
 */
class KeypointSyncImpactTest extends OperationsTestCase
{
    public function test_location_change_impact_is_split_by_evidence(): void
    {
        $keys = [];
        foreach (['DIRUJUK', 'TERBUKA', 'WO_AKTIF', 'HISTORI', 'BEBAS'] as $i => $name) {
            $keys[$name] = hash('sha256', 'kp|'.$name);
            $ids[$name] = $this->keypoint(['nama' => 'FCO '.$name, 'legacy_key' => $keys[$name], 'koordinat_raw' => '-5.2,105.7', 'latitude' => -5.2, 'longitude' => 105.7]);
        }
        $inspection = (string) Str::uuid();
        DB::table('inspections')->insert(['id' => $inspection, 'code' => 'INS-KP-1', 'visited_at' => now(), 'has_finding' => true, 'source' => 'ADMIN', 'created_at' => now(), 'updated_at' => now()]);
        $finding = fn (string $name, string $status) => DB::table('inspection_findings')->insert([
            'id' => (string) Str::uuid(), 'inspection_id' => $inspection, 'finding_code' => 'T', 'description' => 'sintetis',
            'keypoint_id' => $ids[$name], 'validation_status' => $status, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $finding('DIRUJUK', 'DITOLAK');
        $finding('TERBUKA', 'MENUNGGU_VALIDASI');
        $active = $this->createApkukWorkOrder($this->apkuk());
        $done = $this->createApkukWorkOrder($this->apkuk());
        DB::table('work_orders')->where('id', $done->id)->update(['status' => WorkOrderStatus::Selesai->value]);
        foreach ([[$active, 'WO_AKTIF'], [$done, 'HISTORI']] as [$wo, $name]) {
            DB::table('work_order_location_targets')->insert([
                'id' => (string) Str::uuid(), 'work_order_id' => $wo->id, 'target_type' => 'KEYPOINT', 'source_ref' => (string) $ids[$name],
                'target_key' => 'KEYPOINT:'.$ids[$name], 'label' => 'FCO '.$name, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $records = [];
        foreach ($keys as $name => $key) {
            $records[] = ['legacy_key' => $key, 'penyulang' => 'REOG', 'jenis' => 'FCO', 'nama' => 'FCO '.$name,
                'koordinat_raw' => '-5.3,105.8', 'latitude' => '-5.3000000', 'longitude' => '105.8000000', 'note' => null, 'source_row_number' => null];
        }
        $diff = KeypointSyncDiff::compare($records, 'SPS_BOS');

        $this->assertCount(5, $diff['location_changed']);
        $this->assertEqualsCanonicalizing([$keys['DIRUJUK'], $keys['TERBUKA']], $diff['location_impact']['referenced_by_findings']);
        $this->assertSame([$keys['TERBUKA']], $diff['location_impact']['open_findings']);
        $this->assertSame([$keys['WO_AKTIF']], $diff['location_impact']['active_work_orders']);
        $this->assertSame([$keys['HISTORI']], $diff['location_impact']['work_history']);
        foreach ($diff['location_impact'] as $category => $list) {
            $this->assertNotContains($keys['BEBAS'], $list, $category);
        }
    }
}
