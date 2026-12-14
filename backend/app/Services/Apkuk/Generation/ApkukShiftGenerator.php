<?php

namespace App\Services\Apkuk\Generation;

use App\Models\Apkuk;
use App\Models\ApkukGenerationRun;
use App\Models\ApkukShiftAllocation;
use App\Models\Posko;
use App\Models\ShiftInstance;
use App\Models\User;
use App\Services\Apkuk\ApkukSyncLock;
use App\Services\Apkuk\SectionPoskoMap;
use App\Services\ApkukCandidate;
use App\Services\ApkukCandidateService;
use App\Services\ApkukWorkOrderService;
use App\Services\Inspection\InspectionApkukWorkOrderService;
use App\Services\Apkuk\ApkukNeedPool;
use App\Services\Apkuk\ApkukNeedService;
use App\Services\Inspection\InspectionFullCandidatePool;
use App\Services\Work\WorkflowConflictException;
use App\Services\ShiftService;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Generator enam WO PEMASANGAN_APKUK per Posko per shift (Batch B2).
 *
 * Alur: identitas shift → kandidat sah (ApkukCandidateService: snapshot aktif, bukan pending/
 * histori, tanpa WO aktif) → Posko dari pemetaan Section terverifikasi (SectionPoskoMap; gagal →
 * ditahan dengan alasan) → kuota (limpahan sah + WO terjadwal lain) → urutan CandidateRanking →
 * WO SYSTEM lewat ApkukWorkOrderService.
 *
 * Mode PREVIEW tidak menulis WO maupun alokasi (hanya log eksekusi). Mode GENERATE:
 * - diblokir ApkukGeneratorGuard (fail-closed: hanya local/testing dengan aktivasi eksplisit);
 * - satu transaksi: kunci generator (advisory PostgreSQL) → kunci kuota shift (ApkukShiftQuota::lock,
 *   juga dipegang WO manual Admin) → ApkukSyncLock::shared; kandidat dan slot dinilai ulang di dalam
 *   kunci, baris alokasi unik per shift + Posko diklaim sebelum WO dibuat. Eksekusi
 *   ulang/terlambat/paralel tidak menambah WO di atas kuota; Posko yang sudah digenerate dilewati.
 *
 * Alokasi dibekukan sekali per shift + Posko. Kekurangan kandidat tidak diisi ulang otomatis
 * walau kandidat baru muncul kemudian; pratinjau membaca alokasi yang sama sehingga tidak
 * menjanjikan WO yang akan ditolak generate.
 */
final class ApkukShiftGenerator
{
    /** Kunci advisory generator (berbeda dari ApkukSyncLock::KEY). */
    public const LOCK_KEY = 7_202_610_290_002;

    public const POSKO_PREVIEW = 'PRATINJAU';

    public const POSKO_GENERATED = 'DIGENERATE';

    public const POSKO_ALREADY_GENERATED = 'SUDAH_DIGENERATE';

    public const POSKO_COMPLETED_EMPTY = 'SELESAI_TANPA_KANDIDAT';

    public function __construct(
        private readonly ShiftService $shifts,
        private readonly ApkukCandidateService $candidates,
        private readonly ApkukShiftQuota $quota,
        private readonly CandidateRanking $ranking,
        private readonly ApkukGeneratorGuard $guard,
        private readonly ApkukWorkOrderService $workOrders,
        private readonly InspectionFullCandidatePool $inspectionPool,
        private readonly InspectionApkukWorkOrderService $inspectionWorkOrders,
        private readonly ApkukNeedPool $needPool,
        private readonly ApkukNeedService $needWorkOrders,
    ) {}

    /**
     * WP-05: temuan INSPEKSI POSKO yang sudah di-ACC TL Teknik ikut seleksi kandidat (tanpa SPS).
     * Mati bila skema target INSPEKSI belum ada atau config apkuk.generator.inspection_candidates false.
     */
    public static function includesInspectionFindings(): bool
    {
        return (bool) config('apkuk.generator.inspection_candidates', true)
            && Schema::hasColumn('work_order_apkuk_targets', 'inspection_finding_id');
    }

    public function ranking(): CandidateRanking
    {
        return $this->ranking;
    }

    public function blockedReason(): ?string
    {
        return $this->guard->blockedReason();
    }

    public function run(string $operationalDate, string $shiftCode, string $mode, string $trigger, ?User $actor = null, ?CarbonImmutable $now = null): ApkukGenerationRun
    {
        $now ??= CarbonImmutable::now();
        if (! in_array($shiftCode, $this->shifts->codes(), true)) {
            throw ValidationException::withMessages(['shift_code' => 'Shift tidak dikenal.']);
        }
        if (! in_array($mode, [ApkukGenerationRun::MODE_PREVIEW, ApkukGenerationRun::MODE_GENERATE], true)) {
            throw ValidationException::withMessages(['mode' => 'Mode generator tidak dikenal.']);
        }

        $shift = ShiftInstance::ensure($this->shifts, $operationalDate, $shiftCode);
        $run = ApkukGenerationRun::create([
            'shift_instance_id' => $shift->getKey(),
            'mode' => $mode,
            'status' => ApkukGenerationRun::STATUS_FAILED,
            'trigger' => $trigger,
            'strategy' => $this->ranking->name(),
            'strategy_version' => $this->ranking->version(),
            'is_machine_learning' => $this->ranking->isMachineLearning(),
            'app_environment' => (string) app()->environment(),
            'triggered_by_user_id' => $actor?->getKey(),
            'started_at' => $now,
        ]);

        if ($mode === ApkukGenerationRun::MODE_GENERATE) {
            if ($blocked = $this->blockedReason()) {
                return $this->finish($run, ApkukGenerationRun::STATUS_REFUSED, [], [], null, $blocked);
            }

            $readiness = $this->shifts->generatorReadiness($operationalDate, $shiftCode, $now);
            if ($readiness['status'] === 'NOT_YET') {
                return $this->finish($run, ApkukGenerationRun::STATUS_NOT_YET, [], [], null, $readiness['reason']);
            }
            if ($readiness['status'] === 'CUTOFF') {
                return $this->finish($run, ApkukGenerationRun::STATUS_CUTOFF, [], [], null, $readiness['reason']);
            }
        }

        try {
            [$summary, $held, $breakdown] = $mode === ApkukGenerationRun::MODE_PREVIEW
                ? $this->evaluate($shift, $run, $now, false)
                : DB::transaction(fn () => $this->evaluate($shift, $run, $now, true));

            $status = ApkukGenerationRun::STATUS_COMPLETED;
            $message = null;
            if ($mode === ApkukGenerationRun::MODE_GENERATE) {
                $allAlready = $summary !== [] && collect($summary)->every(fn (array $row) => ($row['status'] ?? null) === self::POSKO_ALREADY_GENERATED);
                $newCount = collect($summary)->sum(fn (array $row) => count($row['created'] ?? []));
                if ($allAlready) {
                    $status = ApkukGenerationRun::STATUS_ALREADY_DONE;
                    $message = 'Run generator untuk seluruh Posko pada shift ini sudah selesai; tidak ada batch tambahan.';
                } elseif ($newCount === 0) {
                    $status = ApkukGenerationRun::STATUS_COMPLETED_EMPTY;
                    $message = 'Generator selesai tanpa WO baru; kandidat valid memang tidak mencukupi atau tidak tersedia.';
                }
            }

            return $this->finish($run, $status, $summary, $held, $breakdown, $message);
        } catch (UniqueConstraintViolationException) {
            // Eksekusi lain mengklaim alokasi shift + Posko yang sama lebih dulu; transaksi ini dibatalkan utuh.
            return $this->finish($run, ApkukGenerationRun::STATUS_REFUSED, [], [], null, 'Alokasi shift ini baru saja dibuat eksekusi lain; tidak ada WO ganda yang dibuat.');
        } catch (Throwable $e) {
            report($e);

            return $this->finish($run, ApkukGenerationRun::STATUS_FAILED, [], [], null, mb_substr($e->getMessage(), 0, 1000));
        }
    }

    /**
     * Pratinjau BACA-SAJA untuk Admin: perhitungan sama persis dengan mode PREVIEW (kandidat sah,
     * Posko dari SECTION_PIC_RAW, kuota enam, urutan baseline), tetapi tidak membuat ShiftInstance,
     * log eksekusi, alokasi, maupun WO. Pemanggil web membungkusnya dalam transaksi READ ONLY.
     *
     * @return array{summary: array<int, array<string, mixed>>, held: array<int, array<string, mixed>>, breakdown: array<string, mixed>}
     */
    public function dryRun(string $operationalDate, string $shiftCode, ?CarbonImmutable $now = null): array
    {
        if (! in_array($shiftCode, $this->shifts->codes(), true)) {
            throw ValidationException::withMessages(['shift_code' => 'Shift tidak dikenal.']);
        }
        $shift = ShiftInstance::query()->whereDate('operational_date', $operationalDate)->where('shift_code', $shiftCode)->first();
        if ($shift === null) {
            $window = $this->shifts->window($operationalDate, $shiftCode);
            $shift = (new ShiftInstance)->forceFill([
                'operational_date' => $operationalDate,
                'shift_code' => $shiftCode,
                'starts_at' => $window['start']->utc(),
                'ends_at' => $window['end']->utc(),
                'timezone' => ShiftService::TIMEZONE,
            ]);
        }
        [$summary, $held, $breakdown] = $this->evaluate($shift, null, $now ?? CarbonImmutable::now(), false);

        return ['summary' => $summary, 'held' => $held, 'breakdown' => $breakdown];
    }

    /**
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, array<string, mixed>>, 2: array<string, mixed>}
     */
    private function evaluate(ShiftInstance $shift, ?ApkukGenerationRun $run, CarbonImmutable $now, bool $write): array
    {
        $date = $shift->operational_date->toDateString();
        if ($write) {
            self::lock();
            // WO manual/pindah jadwal Admin untuk shift ini menunggu sampai generator commit, dan
            // sebaliknya; slot di bawah dibaca setelah penulis lain shift ini selesai.
            ApkukShiftQuota::lock($date, $shift->shift_code);
            // Menunggu apkuk:sync yang sedang menulis; antrean rekonsiliasi dibaca setelah commit.
            ApkukSyncLock::shared();
        }

        $candidates = $this->candidates->evaluate();
        [$byPosko, $held] = $this->assign($candidates, SectionPoskoMap::load());
        // Kandidat internal: identitas target (penyulang + tiang) dan Posko pemilik wilayah dari
        // SectionPoskoMap yang sama; temuan ganda/tertahan dicatat dengan sumber INSPEKSI.
        $internal = self::includesInspectionFindings() ? $this->inspectionPool->evaluate() : ['by_posko' => [], 'held' => []];
        // Kebutuhan APKUK yang dicatat TL tanpa SPS (skema WP-07 lanjutan); kosong bila skema belum ada.
        $needs = $this->needPool->evaluate();
        foreach ($needs['by_posko'] as $poskoId => $items) {
            foreach ($items as $item) {
                $internal['by_posko'][$poskoId][] = $item;
            }
        }
        foreach ($needs['held'] as $item) {
            $held[] = ['source' => 'TL'] + $item;
        }
        $internalKeys = [];
        foreach ($internal['by_posko'] as $items) {
            foreach ($items as $item) {
                $internalKeys[$item['target_key']] = true;
            }
        }
        foreach ($internal['held'] as $item) {
            $held[] = ['source' => 'INSPEKSI'] + $item;
        }
        $scheduled = $this->quota->scheduled($date, $shift->shift_code);
        // Dibaca juga saat pratinjau agar rencana sama dengan yang akan diterima generate.
        $allocated = $shift->exists
            ? ApkukShiftAllocation::query()->where('shift_instance_id', $shift->getKey())->get()->keyBy('posko_id')
            : collect();

        $summary = [];
        $mappedByPosko = [];
        foreach (Posko::query()->where('is_active', true)->orderBy('nama_posko')->get() as $posko) {
            $carry = $scheduled[$posko->id]['carry_over'] ?? collect();
            $existing = $scheduled[$posko->id]['existing'] ?? collect();
            $internalItems = array_values($internal['by_posko'][$posko->id] ?? []);
            // Satu tiang tidak boleh menjadi dua WO: temuan INSPEKSI tervalidasi menggantikan laporan SPS tiang yang sama.
            $sps = collect($byPosko[$posko->id] ?? [])->pluck('candidate')
                ->reject(fn (ApkukCandidate $candidate) => isset($internalKeys[$candidate->targetKey]));
            $ranked = $this->ranking->rank($sps, $shift);
            $mappedByPosko[$posko->nama_posko] = count($ranked);
            $internalPlanned = array_map(fn (array $item, int $i) => self::internalCandidate($item, $i + 1), $internalItems, array_keys($internalItems));
            $base = [
                'posko_id' => $posko->id,
                'posko' => $posko->nama_posko,
                'carry_over_codes' => $carry->pluck('code')->all(),
                'existing_codes' => $existing->pluck('code')->all(),
                'eligible_candidates' => count($ranked) + count($internalPlanned),
                'eligible_inspection' => count($internalPlanned),
            ];

            if ($allocation = $allocated->get($posko->id)) {
                // Angka beku dari alokasi; kekurangannya tidak diisi ulang walau kandidat baru tersedia.
                $summary[] = $base + ApkukShiftQuota::compute($allocation->carry_over_count, $allocation->existing_count, $allocation->generated_count) + [
                    'status' => self::POSKO_ALREADY_GENERATED,
                    'generated_by_run_id' => $allocation->generation_run_id,
                    // WO nyata saat ini (dapat berbeda dari angka beku: WO manual, limpahan, pembatalan).
                    'current_total' => $carry->count() + $existing->count() + ($scheduled[$posko->id]['manual'] ?? collect())->count(),
                    'new_this_run' => 0,
                    'planned' => [],
                    'created' => [],
                    'skipped' => [],
                ];

                continue;
            }

            $slots = ApkukShiftQuota::newCount($carry->count(), $existing->count(), PHP_INT_MAX);
            if (! $write) {
                // Urutan: temuan INSPEKSI tervalidasi TL dulu, lalu kandidat SPS menurut ranking baseline.
                $planned = array_slice(array_merge(
                    $internalPlanned,
                    array_map(fn (RankedCandidate $item) => $item->toArray(), $ranked),
                ), 0, $slots);
                $summary[] = $base + ApkukShiftQuota::compute($carry->count(), $existing->count(), count($planned)) + [
                    'status' => self::POSKO_PREVIEW,
                    'new_this_run' => count($planned),
                    'planned' => $planned,
                    'created' => [],
                    'skipped' => [],
                ];

                continue;
            }

            $summary[] = $base + $this->generateFor($shift, $run, $posko, $carry->count(), $existing->count(), $slots, $ranked, $byPosko[$posko->id] ?? [], $now, $internalItems);
        }

        $archived = Apkuk::query()->whereNotNull('source_missing_at')->count();

        return [$summary, $held, CandidateBreakdown::build($candidates, $mappedByPosko, $held, $archived)];
    }

    /**
     * @param  array<int, RankedCandidate>  $ranked
     * @param  array<int, array{candidate: ApkukCandidate, section: ?string}>  $mapped
     * @return array<string, mixed>
     */
    private function generateFor(ShiftInstance $shift, ApkukGenerationRun $run, Posko $posko, int $carry, int $existing, int $slots, array $ranked, array $mapped, CarbonImmutable $now, array $internalItems = []): array
    {
        // Klaim alokasi lebih dulu: generator lain (atau eksekusi ulang) pada shift + Posko yang sama gagal di sini.
        $allocation = ApkukShiftAllocation::create([
            'shift_instance_id' => $shift->getKey(),
            'posko_id' => $posko->getKey(),
            'generation_run_id' => $run->getKey(),
            'target_count' => ApkukShiftQuota::TARGET_PER_SHIFT,
            'carry_over_count' => $carry,
            'existing_count' => $existing,
            'generated_count' => 0,
            'total_count' => $carry + $existing,
            'shortfall_count' => 0,
            'overload_count' => 0,
            'generated_at' => $now,
        ]);

        $sections = collect($mapped)->mapWithKeys(fn (array $item) => [$item['candidate']->apkuk->id => $item['section']]);
        $created = [];
        $skipped = [];
        foreach ($internalItems as $index => $item) {
            if (count($created) >= $slots) {
                break;
            }
            $info = self::internalCandidate($item, $index + 1);
            try {
                $workOrder = ($item['source'] ?? 'INSPEKSI') === 'TL'
                    ? $this->needWorkOrders->createSystem($item['need_id'], $posko, $shift, $run, $item['target_key'], $item['section'], $index + 1, $now)
                    : $this->inspectionWorkOrders->createSystem($item['finding_id'], $posko, $shift, $run, $item['target_key'], $item['section'], $index + 1, $now);
                $this->quota->record(
                    $workOrder,
                    \App\Models\ApkukQuotaLedgerEntry::GENERATOR,
                    $shift->operational_date->toDateString(),
                    $shift->shift_code,
                    'GENERATOR|'.$run->getKey().'|'.$posko->getKey().'|'.$workOrder->getKey(),
                    null,
                    ['generation_run_id' => $run->getKey(), 'inspection_finding_id' => $item['finding_id'], 'apkuk_internal_need_id' => $item['need_id'] ?? null],
                );
                $created[] = ['code' => $workOrder->code] + $info;
            } catch (ValidationException|WorkflowConflictException $e) {
                $skipped[] = ['reason' => $e instanceof ValidationException ? collect($e->errors())->flatten()->first() : $e->getMessage()] + $info;
            }
        }
        foreach ($ranked as $item) {
            if (count($created) >= $slots) {
                break;
            }
            try {
                $workOrder = $this->workOrders->createSystem($item->candidate, $posko, $shift, $run, [
                    'strategy' => $this->ranking->name(),
                    'strategy_version' => $this->ranking->version(),
                    'is_machine_learning' => $this->ranking->isMachineLearning(),
                    'rank' => $item->rank,
                    'score' => $item->score,
                    'reasons' => $item->reasons,
                    'posko_mapping' => ['dasar' => 'SECTION_PIC_RAW', 'section' => $sections[$item->candidate->apkuk->id] ?? null],
                ], $now);
                $this->quota->record(
                    $workOrder,
                    \App\Models\ApkukQuotaLedgerEntry::GENERATOR,
                    $shift->operational_date->toDateString(),
                    $shift->shift_code,
                    'GENERATOR|'.$run->getKey().'|'.$posko->getKey().'|'.$workOrder->getKey(),
                    null,
                    ['generation_run_id' => $run->getKey()],
                );
                $created[] = ['code' => $workOrder->code] + $item->toArray();
            } catch (ValidationException $e) {
                $skipped[] = ['reason' => collect($e->errors())->flatten()->first()] + $item->toArray();
            }
        }

        $numbers = ApkukShiftQuota::compute($carry, $existing, count($created));
        $allocation->update([
            'generated_count' => $numbers['new'],
            'total_count' => $numbers['total'],
            'shortfall_count' => $numbers['shortfall'],
            'overload_count' => $numbers['overload'],
        ]);

        return $numbers + [
            'status' => self::POSKO_GENERATED,
            'new_this_run' => count($created),
            'planned' => [],
            'created' => $created,
            'skipped' => $skipped,
        ];
    }

    /**
     * Bentuk ringkas kandidat INSPEKSI untuk ringkasan run (tanpa model Eloquent).
     *
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private static function internalCandidate(array $item, int $rank): array
    {
        if (($item['source'] ?? 'INSPEKSI') === 'TL') {
            return [
                'source' => 'TL',
                'apkuk_id' => null,
                'apkuk_internal_need_id' => $item['need_id'],
                'inspection_id' => null,
                'inspection_finding_id' => null,
                'no_tiang' => $item['no_tiang'],
                'penyulang' => $item['penyulang'],
                'section' => $item['section'],
                'kurang_bh' => $item['quantity'],
                'tanggal_laporan' => $item['observed_at']?->setTimezone(ShiftService::TIMEZONE)->toDateString(),
                'rank' => $rank,
                'score' => null,
                'reasons' => ['KEBUTUHAN_DICATAT_TL'],
            ];
        }

        return [
            'source' => 'INSPEKSI',
            'apkuk_id' => null,
            'inspection_id' => $item['inspection_id'],
            'inspection_finding_id' => $item['finding_id'],
            'no_tiang' => $item['no_tiang'],
            'penyulang' => $item['penyulang'],
            'section' => $item['section'],
            'kurang_bh' => $item['quantity'],
            'tanggal_laporan' => $item['finding']->occurred_at?->setTimezone(ShiftService::TIMEZONE)->toDateString(),
            'rank' => $rank,
            'score' => null,
            'reasons' => ['TEMUAN_INSPEKSI_TERVALIDASI_TL'],
        ];
    }

    /**
     * Kandidat sah per Posko PIC; yang tidak dapat dipetakan ditahan dengan alasan.
     *
     * @param  Collection<int, ApkukCandidate>  $candidates
     * @return array{0: array<string, array<int, array{candidate: ApkukCandidate, section: ?string}>>, 1: array<int, array<string, mixed>>}
     */
    private function assign(Collection $candidates, SectionPoskoMap $map): array
    {
        $byPosko = [];
        $held = [];
        foreach ($candidates->filter(fn (ApkukCandidate $candidate) => $candidate->isEligible()) as $candidate) {
            // Section efektif (sumber atau koreksi Admin B1); bila kosong/DUMMY nilai sumber dipakai untuk alasan.
            $resolved = $map->resolveCandidate($candidate);
            if ($resolved['posko'] === null) {
                $held[] = [
                    'apkuk_id' => $candidate->apkuk->id,
                    'source_id' => $candidate->apkuk->source_id,
                    'no_tiang' => $candidate->apkuk->no_tiang,
                    'penyulang' => $candidate->penyulang?->nama_penyulang,
                    'section_sumber' => $candidate->apkuk->section,
                    'section_efektif' => $candidate->sectionName,
                    'section_origin' => $candidate->sectionOrigin,
                    'reason' => $resolved['reason'],
                    'reason_label' => SectionPoskoMap::LABELS[$resolved['reason']] ?? $resolved['reason'],
                ];

                continue;
            }
            $byPosko[$resolved['posko']->id][] = ['candidate' => $candidate, 'section' => $resolved['section']];
        }

        return [$byPosko, $held];
    }

    /**
     * @param  array<int, array<string, mixed>>  $summary
     * @param  array<int, array<string, mixed>>  $held
     * @param  array<string, mixed>|null  $breakdown
     */
    private function finish(ApkukGenerationRun $run, string $status, array $summary, array $held, ?array $breakdown, ?string $message): ApkukGenerationRun
    {
        $run->forceFill([
            'status' => $status,
            'summary' => $summary,
            'held' => $held,
            'breakdown' => $breakdown,
            'message' => $message,
            'finished_at' => now(),
        ])->save();

        return $run;
    }

    private static function lock(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement("SET LOCAL lock_timeout = '".ApkukSyncLock::LOCK_TIMEOUT."'");
        DB::select('select pg_advisory_xact_lock(?)', [self::LOCK_KEY]);
    }
}
