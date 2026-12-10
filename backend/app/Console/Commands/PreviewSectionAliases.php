<?php

namespace App\Console\Commands;

use App\Services\Apkuk\ApkukSectionService;
use App\Services\Apkuk\Generation\ApkukShiftGenerator;
use App\Services\Apkuk\SectionAliasRegistry;
use App\Services\Apkuk\SectionPoskoMap;
use App\Services\ShiftService;
use App\Services\Vegetation\ReadOnlySnapshot;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Read-only: shows every registered Section alias with its state and the impact it WOULD have on
 * held APKUK candidates if the proposed (USULAN) aliases were verified. Runs both generator dry
 * runs inside one READ ONLY transaction; nothing is written and no alias is activated.
 */
class PreviewSectionAliases extends Command
{
    protected $signature = 'section-aliases:preview
        {--date= : Tanggal operasional (default shift berjalan)}
        {--shift= : Kode shift (default shift berjalan)}';

    protected $description = 'Pratinjau baca-saja alias Section (REC → RECLOSER, dsb.) dan dampaknya pada kandidat APKUK tertahan.';

    public function handle(ApkukShiftGenerator $generator, ShiftService $shifts): int
    {
        $current = $shifts->instanceAt();
        $date = (string) ($this->option('date') ?: $current['operational_date']);
        $shift = (string) ($this->option('shift') ?: $current['code']);

        [$entries, $before, $after] = ReadOnlySnapshot::run(DB::connection(), function () use ($generator, $date, $shift) {
            $before = $generator->dryRun($date, $shift);
            app()->instance(SectionAliasRegistry::class, SectionAliasRegistry::simulating());
            try {
                $entries = SectionPoskoMap::load()->aliasEntries();
                $after = $generator->dryRun($date, $shift);
            } finally {
                app()->forgetInstance(SectionAliasRegistry::class);
            }

            return [$entries, $before, $after];
        });

        $this->line("Shift {$date} {$shift}. Baca-saja; tidak ada alias yang diaktifkan atau data yang ditulis.");
        $this->table(['Penyulang', 'Alias (sumber APKUK)', 'Target (SECTION_PIC_RAW)', 'Status config', 'Keadaan', 'Catatan'], collect($entries)->map(fn (array $e) => [
            $e['penyulang'], $e['alias'], $e['canonical'], $e['status'],
            $e['state'] === SectionAliasRegistry::STATE_SIMULASI ? 'USULAN (disimulasikan)' : $e['state'],
            $e['note'] ?? ($e['approval'] ? 'disetujui: '.$e['approval']['by'].' '.$e['approval']['at'].' ('.$e['approval']['reference'].')' : 'menunggu konfirmasi PLN'),
        ])->all());

        $aliasKeys = collect($entries)->pluck('alias_key')->unique();
        $heldBefore = collect($before['held']);
        $heldAfter = collect($after['held'])->keyBy('apkuk_id');
        $onAlias = $heldBefore->filter(fn (array $h) => $aliasKeys->contains(ApkukSectionService::normalize($h['section_efektif'] ?? $h['section_sumber'])));
        $released = $heldBefore->reject(fn (array $h) => $heldAfter->has($h['apkuk_id']));

        $this->table(['Ukuran', 'Saat ini (alias aktif saja)', 'Bila USULAN disetujui'], [
            ['Kandidat tertahan', $heldBefore->count(), $heldAfter->count()],
            ['Tertahan pada Section ber-alias', $onAlias->count(), $onAlias->filter(fn (array $h) => $heldAfter->has($h['apkuk_id']))->count()],
            ['Kandidat dilepas ke Posko', '-', $released->count()],
        ]);
        $this->table(['Section sumber', 'Tertahan saat ini', 'Dilepas bila disetujui'], $onAlias->groupBy('section_sumber')->map(fn ($rows, $section) => [
            $section, $rows->count(), $rows->reject(fn (array $h) => $heldAfter->has($h['apkuk_id']))->count(),
        ])->values()->all());

        $this->table(['Tetap tertahan (bukan urusan alias)', 'Section sumber', 'Jumlah'], $heldAfter->groupBy(fn (array $h) => $h['reason_label'].'|'.($h['section_sumber'] ?? '-'))->map(function ($rows, $key) {
            [$reason, $section] = explode('|', $key, 2);

            return [$reason, $section, $rows->count()];
        })->values()->all());

        $beforeByPosko = collect($before['summary'])->keyBy('posko');
        $this->table(['Posko', 'Kandidat sah saat ini', 'Bila disetujui', 'Rencana shift saat ini', 'Rencana bila disetujui'], collect($after['summary'])->map(fn (array $row) => [
            $row['posko'],
            $beforeByPosko[$row['posko']]['eligible_candidates'] ?? 0,
            $row['eligible_candidates'],
            count($beforeByPosko[$row['posko']]['planned'] ?? []),
            count($row['planned'] ?? []),
        ])->all());
        $this->line('Alias USULAN tidak dipakai untuk penugasan sampai status VERIFIED dengan approval (by, at, reference) di config/section_aliases.php.');

        return self::SUCCESS;
    }
}
