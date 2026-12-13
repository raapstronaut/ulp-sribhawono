<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ApkukGenerationRun;
use App\Models\ApkukShiftAllocation;
use App\Models\Posko;
use App\Models\ShiftInstance;
use App\Services\Apkuk\Generation\ApkukShiftGenerator;
use App\Services\Apkuk\Generation\ApkukShiftQuota;
use App\Services\Apkuk\SectionPoskoMap;
use App\Services\ApkukCandidateService;
use App\Services\ShiftService;
use App\Services\Vegetation\ReadOnlySnapshot;
use App\Support\DataLoader;
use App\Support\QueryInput;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Monitoring kuota enam WO APKUK per Posko per shift. Membedakan tiga hal:
 * WO nyata yang tersimpan (limpahan, WO lain, buatan generator), hasil pratinjau terakhir
 * (simulasi tanpa WO), dan eksekusi generate (hanya bila pengaman aktivasi mengizinkan).
 * Angka alokasi generate adalah catatan beku saat generate; WO nyata terkini ditampilkan terpisah.
 */
class ShiftQuotaController extends Controller
{
    public function index(Request $request, ShiftService $shifts, ApkukShiftQuota $quota, ApkukShiftGenerator $generator, ApkukCandidateService $candidates, DataLoader $load): View
    {
        $current = $shifts->instanceAt();
        $date = QueryInput::date($request, 'operational_date') ?: $current['operational_date'];
        $code = QueryInput::choice($request, 'shift_code', $shifts->codes(), $current['code']);
        $window = $shifts->window($date, $code);
        $instance = $load->attempt('instance', fn () => ShiftInstance::query()->whereDate('operational_date', $date)->where('shift_code', $code)->first());

        $scheduled = $load->attempt('scheduled', fn () => $quota->scheduled($date, $code), []);
        // Kandidat APKUK saat ini (baca-saja): valid lalu dipetakan wilayah dengan aturan generator.
        $territory = $load->attempt('territory', fn () => ReadOnlySnapshot::run(DB::connection(), fn () => SectionPoskoMap::load()->summarizeCandidates($candidates->evaluate())));
        $allocations = $instance ? $load->attempt('allocations', fn () => ApkukShiftAllocation::query()->where('shift_instance_id', $instance->id)->get()->keyBy('posko_id'), collect()) : collect();
        $rows = $load->attempt('poskos', fn () => Posko::query()->where('is_active', true)->orderBy('nama_posko')->get(), collect())
            ->map(function (Posko $posko) use ($scheduled, $allocations, $territory): array {
                $carry = $scheduled[$posko->id]['carry_over'] ?? collect();
                $existing = $scheduled[$posko->id]['existing'] ?? collect();
                $manual = $scheduled[$posko->id]['manual'] ?? collect();
                $outsideQuota = $scheduled[$posko->id]['outside_quota'] ?? collect();
                $generated = $existing->whereNotNull('generation_run_id');
                $routineTotal = $carry->count() + $existing->count();
                $total = $routineTotal + $manual->count();
                $overload = max(0, $routineTotal - ApkukShiftQuota::TARGET_PER_SHIFT);
                $allocation = $allocations->get($posko->id);
                $open = max(0, ApkukShiftQuota::TARGET_PER_SHIFT - $routineTotal);
                $available = is_array($territory) ? ($territory['mapped_by_posko'][$posko->id] ?? 0) : null;

                return [
                    'posko' => $posko,
                    'carry_over' => $carry,
                    'reschedule' => $carry,
                    'manual' => $manual,
                    'outside_quota' => $outsideQuota,
                    'generated' => $generated,
                    'routine_total' => $routineTotal,
                    'total' => $total,
                    'open_slots' => $open,
                    'available_candidates' => $available,
                    // Alasan patokan belum terpenuhi, dari data nyata; tidak ada pengisian otomatis.
                    'quota_reason' => match (true) {
                        $open === 0 => 'Slot rutin terpenuhi; WO manual tetap di luar kuota.',
                        $available === null => 'Kandidat tidak dapat dihitung saat ini.',
                        $available === 0 => 'Tidak ada kandidat APKUK valid yang terpetakan ke POSKO ini.',
                        $available < $open => "Kandidat terpetakan hanya {$available}, kurang dari sisa slot {$open}. Generator otomatis nonaktif.",
                        default => "{$available} kandidat terpetakan tersedia untuk {$open} slot rutin.",
                    },
                    'overload' => $overload,
                    // WO non-limpahan dibatasi enam, jadi kelebihan yang sah tidak pernah melebihi jumlah limpahan.
                    'overload_from_carry_over' => $overload <= $carry->count(),
                    'allocation' => $allocation,
                    // Selisih slot rutin nyata sekarang terhadap angka beku alokasi.
                    'allocation_drift' => $allocation ? $routineTotal - $allocation->total_count : null,
                    'late_reschedule' => $allocation ? max(0, $carry->count() - (int) $allocation->carry_over_count) : 0,
                ];
            });

        $runs = $instance ? $load->attempt('runs', fn () => ApkukGenerationRun::query()->where('shift_instance_id', $instance->id)->with('triggeredBy:id,name,username')->latest('id')->limit(10)->get(), collect()) : collect();

        // Pratinjau baca-saja atas permintaan Admin: tidak menyimpan run/alokasi/WO; transaksi READ ONLY.
        $dryRun = null;
        if ($request->query('pratinjau') === 'baca') {
            $result = $load->attempt('dry_run', fn () => ReadOnlySnapshot::run(DB::connection(), fn () => $generator->dryRun($date, $code)));
            if (is_array($result)) {
                $dryRun = (new ApkukGenerationRun)->forceFill([
                    'mode' => ApkukGenerationRun::MODE_PREVIEW,
                    'status' => ApkukGenerationRun::STATUS_COMPLETED,
                    'strategy' => $generator->ranking()->name(),
                    'strategy_version' => $generator->ranking()->version(),
                    'is_machine_learning' => $generator->ranking()->isMachineLearning(),
                    'summary' => $result['summary'],
                    'held' => $result['held'],
                    'breakdown' => $result['breakdown'],
                    'started_at' => now(),
                    'finished_at' => now(),
                ]);
            }
        }

        return view('admin.shift-quota.index', [
            'date' => $date,
            'code' => $code,
            'shift' => $shifts->describe($code),
            'window' => $window,
            'generatorSchedule' => $shifts->generatorWindow($date, $code),
            'isCurrent' => $date === $current['operational_date'] && $code === $current['code'],
            'shiftOptions' => collect($shifts->codes())->mapWithKeys(fn ($c) => [$c => 'Shift '.$c.' ('.$shifts->describe($c)['time'].')'])->all(),
            'rows' => $rows,
            'territory' => is_array($territory) ? $territory : null,
            'target' => ApkukShiftQuota::TARGET_PER_SHIFT,
            'latestPreview' => $dryRun ?? $runs->firstWhere('mode', ApkukGenerationRun::MODE_PREVIEW),
            'isDryRun' => $dryRun !== null,
            'latestGenerate' => $runs->firstWhere('mode', ApkukGenerationRun::MODE_GENERATE),
            'runs' => $runs,
            'ranking' => $generator->ranking(),
            'blockedReason' => $generator->blockedReason(),
            'environment' => (string) app()->environment(),
            'load' => $load,
        ]);
    }

    public function run(Request $request, ShiftService $shifts, ApkukShiftGenerator $generator): RedirectResponse
    {
        $data = $request->validate([
            'operational_date' => ['required', 'date_format:Y-m-d'],
            'shift_code' => ['required', Rule::in($shifts->codes())],
            'mode' => ['required', Rule::in([ApkukGenerationRun::MODE_PREVIEW, ApkukGenerationRun::MODE_GENERATE])],
        ]);

        $run = $generator->run($data['operational_date'], $data['shift_code'], $data['mode'], ApkukGenerationRun::TRIGGER_ADMIN_WEB, $request->user());
        $message = match ($run->status) {
            ApkukGenerationRun::STATUS_COMPLETED => $run->isPreview()
                ? 'Pratinjau selesai. Tidak ada WO yang dibuat.'
                : 'Generate selesai: '.collect($run->summary)->sum(fn ($row) => count($row['created'] ?? [])).' WO baru dibuat.',
            ApkukGenerationRun::STATUS_COMPLETED_EMPTY => 'Generator selesai tanpa kandidat valid yang dapat diterbitkan.',
            ApkukGenerationRun::STATUS_ALREADY_DONE => 'Run shift ini sudah selesai; tidak ada batch tambahan.',
            ApkukGenerationRun::STATUS_NOT_YET => 'Belum waktunya penerbitan WO otomatis.',
            ApkukGenerationRun::STATUS_CUTOFF => 'Batas catch-up sudah terlewati; tidak ada WO otomatis diterbitkan.',
            ApkukGenerationRun::STATUS_REFUSED => 'Ditolak pengaman: '.$run->message,
            default => 'Eksekusi gagal: '.$run->message,
        };

        $redirect = redirect()->route('admin.shift-quota.index', ['operational_date' => $data['operational_date'], 'shift_code' => $data['shift_code']]);

        return in_array($run->status, [ApkukGenerationRun::STATUS_COMPLETED, ApkukGenerationRun::STATUS_COMPLETED_EMPTY, ApkukGenerationRun::STATUS_ALREADY_DONE], true)
            ? $redirect->with('flash', $message)
            : $redirect->withErrors(['generator' => $message]);
    }
}
