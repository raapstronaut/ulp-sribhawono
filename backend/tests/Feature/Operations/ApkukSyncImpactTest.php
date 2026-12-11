<?php

namespace Tests\Feature\Operations;

use App\Enums\WorkOrderStatus;
use App\Models\Posko;
use App\Models\WorkOrderApkukTarget;
use App\Services\Apkuk\ApkukSyncImpact;
use App\Services\Apkuk\ApkukSyncPlan;
use Illuminate\Support\Facades\DB;

/**
 * Sprint 08: dampak rencana apkuk:sync terhadap WO aktif dan histori pekerjaan (baca saja).
 */
class ApkukSyncImpactTest extends OperationsTestCase
{
    private function plan(array $updates, array $missing, array $returned = [], array $held = []): ApkukSyncPlan
    {
        return new ApkukSyncPlan(count($updates), count($updates) + count($missing), [], $updates, [], $returned, 0, $missing, $held, [], [], []);
    }

    public function test_updates_and_missing_rows_bound_to_active_work_orders_are_flagged_without_writes(): void
    {
        $bound = $this->apkuk(['no_tiang' => 'T-WO']);
        $wo = $this->createApkukWorkOrder($bound);
        $moved = $this->apkuk(['no_tiang' => 'T-PINDAH']);
        $gone = $this->apkuk(['no_tiang' => 'T-HILANG']);
        $woGone = $this->createApkukWorkOrder($gone);
        $targetBefore = WorkOrderApkukTarget::query()->where('apkuk_id', $bound)->sole()->only(['source_kurang_bh', 'source_status', 'section_source']);
        $queries = [];
        DB::listen(function ($q) use (&$queries): void {
            $queries[] = $q->sql;
        });

        $impact = app(ApkukSyncImpact::class)->analyze($this->plan([
            ['record' => ['source_id' => 'S1', 'no_tiang' => 'T-WO'], 'apkuk_id' => $bound, 'columns' => ['kurang_bh']],
            ['record' => ['source_id' => 'S2', 'no_tiang' => 'T-PINDAH'], 'apkuk_id' => $moved, 'columns' => ['section']],
        ], [
            ['apkuk_id' => $gone, 'legacy_key' => 'x', 'source_id' => 'S3', 'no_tiang' => 'T-HILANG', 'tanggal' => null, 'penyulang' => 'REOG', 'status' => 'BELUM EKSEKUSI', 'kurang_bh' => 3],
        ]));

        $this->assertSame([$wo->code], $impact['update_on_active_wo'][0]['active_wo']);
        $this->assertCount(1, $impact['update_on_active_wo']);
        $this->assertSame([$woGone->code], $impact['missing_on_active_wo'][0]['active_wo']);
        $this->assertSame([$bound], array_column($impact['need_changed'], 'apkuk_id'));
        $this->assertSame([$moved], array_column($impact['ownership_field_changed'], 'apkuk_id'));
        $this->assertSame([$bound], array_column($impact['with_work_history'], 'apkuk_id'));

        $this->assertSame([], preg_grep('/^\s*(insert|update|delete)\b/i', $queries));
        $this->assertSame($targetBefore, WorkOrderApkukTarget::query()->where('apkuk_id', $bound)->sole()->only(['source_kurang_bh', 'source_status', 'section_source']));
    }

    public function test_returned_held_posko_and_cancelled_work_are_classified(): void
    {
        Posko::create(['kode_posko' => 'JABUNG', 'nama_posko' => 'JABUNG']);
        foreach ([['SEC 1', 'PUGUNG'], ['SEC 2', 'PUGUNG'], ['SEC 3', 'JABUNG']] as $i => [$section, $posko]) {
            DB::table('section_pic_source_rows')->insert(['penyulang_raw' => 'REOG', 'pemutus_raw' => $section, 'posko_pic_raw' => $posko,
                'source_row_number' => $i + 2, 'created_at' => now(), 'updated_at' => now()]);
        }
        $sameOwner = $this->apkuk(['no_tiang' => 'T-SAMA', 'section' => 'SEC 1']);
        $newOwner = $this->apkuk(['no_tiang' => 'T-PINDAH', 'section' => 'SEC 1']);
        $lost = $this->apkuk(['no_tiang' => 'T-HILANG-POSKO', 'section' => 'SEC 1']);
        $returned = $this->apkuk(['no_tiang' => 'T-KEMBALI']);
        $this->createApkukWorkOrder($returned)->forceFill(['status' => WorkOrderStatus::Selesai])->save();
        $cancelledOnly = $this->apkuk(['no_tiang' => 'T-BATAL']);
        $this->createApkukWorkOrder($cancelledOnly)->forceFill(['status' => WorkOrderStatus::Dibatalkan])->save();
        $oldIdentity = $this->apkuk(['no_tiang' => 'T-LAMA']);
        $heldWo = $this->createApkukWorkOrder($oldIdentity);

        $update = fn (int $id, string $section) => ['record' => ['source_id' => 'S'.$id, 'no_tiang' => 'x', 'penyulang' => 'REOG', 'section' => $section], 'apkuk_id' => $id, 'columns' => ['section']];
        $impact = app(ApkukSyncImpact::class)->analyze($this->plan(
            [$update($sameOwner, 'SEC 2'), $update($newOwner, 'SEC 3'), $update($lost, 'SEC ASING'),
                ['record' => ['source_id' => 'B', 'no_tiang' => 'T-BATAL'], 'apkuk_id' => $cancelledOnly, 'columns' => ['kurang_bh']]],
            [],
            [['record' => ['source_id' => 'R', 'no_tiang' => 'T-KEMBALI'], 'apkuk_id' => $returned]],
            [['record' => ['source_id' => 'H', 'no_tiang' => 'T-BARU', 'source_row_number' => 9], 'apkuk_id' => null, 'candidate_apkuk_ids' => [$oldIdentity]]],
        ));

        // Kolom Section berubah pada tiga laporan, tetapi POSKO terbukti berubah hanya pada dua.
        $this->assertEqualsCanonicalizing([$sameOwner, $newOwner, $lost], array_column($impact['ownership_field_changed'], 'apkuk_id'));
        $posko = collect($impact['posko_changed'])->keyBy('apkuk_id');
        $this->assertEqualsCanonicalizing([$newOwner, $lost], $posko->keys()->all());
        $this->assertSame(['PUGUNG', 'JABUNG', ApkukSyncImpact::POSKO_CHANGED], [$posko[$newOwner]['posko_before'], $posko[$newOwner]['posko_after'], $posko[$newOwner]['posko_change']]);
        $this->assertSame(ApkukSyncImpact::POSKO_LOST, $posko[$lost]['posko_change']);

        $this->assertSame([$returned], array_column($impact['returned_with_work'], 'apkuk_id'));
        $this->assertSame([$heldWo->code], $impact['held_on_active_wo'][0]['active_wo']);
        // WO dibatalkan bukan histori pekerjaan dan bukan WO aktif.
        $this->assertNotContains($cancelledOnly, array_column($impact['with_work_history'], 'apkuk_id'));
        $this->assertSame([], $impact['update_on_active_wo']);
    }
}
