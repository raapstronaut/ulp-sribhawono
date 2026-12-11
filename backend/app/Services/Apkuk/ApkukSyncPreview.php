<?php

namespace App\Services\Apkuk;

use App\Services\Sync\SourceSnapshotFingerprint;
use Illuminate\Support\Facades\DB;

/**
 * Sidik preview apkuk:sync, memakai infrastruktur sync yang sudah ada (tidak ada jalur sync kedua):
 * - sumber: source_digest + identity_digest ApkukSourceSnapshot;
 * - selisih: identitas yang disisipkan/diperbarui (dengan kolom)/dipindah/dipulihkan/hilang/ditahan,
 *   kunci antrean yang terbuka dan diinginkan, serta dampak ke WO (ApkukSyncImpact);
 * - keadaan tujuan: seluruh apkuks sumber APPSHEET_LAMA dan antrean OPEN (tanpa kolom waktu proses);
 * - kebijakan: batas pengaman efektif (termasuk opsi manual), ambang jumlah sumber, identitas sumber.
 * Baris sumber dan cap waktu proses tidak ikut, sehingga isi yang sama menghasilkan sidik yang sama.
 */
final class ApkukSyncPreview
{
    public const CONTRACT = 'apkuk.preview.v1';

    public function __construct(private readonly ApkukSyncImpact $impact) {}

    /** @param  array<string, mixed>  $limits */
    public function fingerprint(ApkukSourceSnapshot $source, ApkukSyncPlan $plan, array $limits): string
    {
        $diff = [
            'counts' => $plan->counts(),
            'inserts' => array_column($plan->inserts, 'legacy_key'),
            'updates' => array_map(fn (array $u) => [$u['apkuk_id'], $u['columns']], $plan->updates),
            'moved' => array_column($plan->moved, 'apkuk_id'),
            'returned' => array_column($plan->returned, 'apkuk_id'),
            'missing' => array_column($plan->missing, 'apkuk_id'),
            'held' => array_map(fn (array $h) => [$h['record']['legacy_key'] ?? null, $h['apkuk_id'], $h['candidate_apkuk_ids']], $plan->held),
            'desired_items' => array_keys($plan->desiredItems),
            'open_items' => array_keys($plan->openItems),
            'newly_missing' => $plan->newlyMissingIds,
            'work_impact' => $this->impact->analyze($plan),
        ];
        $target = SourceSnapshotFingerprint::tableState(DB::table('apkuks')->where('sumber_input', ApkukSourceReader::SOURCE), 'id')
            .'|'.SourceSnapshotFingerprint::tableState(DB::table('apkuk_reconciliation_items')->where('status', 'OPEN'), 'id',
                ['last_detected_at', 'detection_count', 'last_seen_run_id']);
        $policy = [
            'contract' => self::CONTRACT,
            'source' => SourceSnapshotFingerprint::sourceIdentity(config('services.google_sheets.spreadsheet_id'), ApkukSourceReader::RANGE),
            'min_expected_rows' => ApkukSourceReader::MIN_EXPECTED_ROWS,
            'limits' => $limits,
        ];

        return SourceSnapshotFingerprint::preview($source->digest().'|'.$source->identityDigest(), $diff, $target, $policy);
    }
}
