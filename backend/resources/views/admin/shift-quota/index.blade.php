@extends('layouts.admin')

@section('title', 'Kuota Shift APKUK')

@section('content')
@php
    use App\Models\ApkukGenerationRun;
    use App\Services\Apkuk\Generation\ApkukShiftGenerator;
    use App\Services\Apkuk\SectionPoskoMap;
    use App\Services\ApkukCandidateService;
    $tz = \App\Services\ShiftService::TIMEZONE;
    $fmt = fn ($dt) => $dt ? \Illuminate\Support\Carbon::parse($dt)->timezone($tz)->format('d/m/Y H:i').' WIB' : '-';
    $totals = [
        'carry' => $rows->sum(fn ($r) => $r['carry_over']->count()),
        'manual' => $rows->sum(fn ($r) => $r['manual']->count()),
        'generated' => $rows->sum(fn ($r) => $r['generated']->count()),
        'open' => $rows->sum('open_slots'),
        'overload' => $rows->sum('overload'),
    ];
    $statusTone = [ApkukGenerationRun::STATUS_COMPLETED => 'emerald', ApkukGenerationRun::STATUS_COMPLETED_EMPTY => 'amber', ApkukGenerationRun::STATUS_ALREADY_DONE => 'slate', ApkukGenerationRun::STATUS_NOT_YET => 'amber', ApkukGenerationRun::STATUS_CUTOFF => 'amber', ApkukGenerationRun::STATUS_REFUSED => 'amber', ApkukGenerationRun::STATUS_FAILED => 'red'];
    $poskoStatus = [ApkukShiftGenerator::POSKO_PREVIEW => 'Pratinjau', ApkukShiftGenerator::POSKO_GENERATED => 'Digenerate', ApkukShiftGenerator::POSKO_ALREADY_GENERATED => 'Sudah digenerate sebelumnya', ApkukShiftGenerator::POSKO_COMPLETED_EMPTY => 'Selesai tanpa kandidat valid'];
@endphp
<div class="mx-auto max-w-7xl space-y-3 pb-6" data-quota-shift-compact="v3">
    <x-admin.posko-tabs />

    <x-admin.page-header section="Pekerjaan" title="Kuota Shift APKUK" state="partial" :state-note="'Generator INSPEKSI belum tersedia'.(isset($territory['held']) ? '; '.$territory['held'].' kandidat tertahan karena wilayah Section–POSKO belum terbukti' : '').'.'"
        description="Pantau enam slot rutin per POSKO/shift, pekerjaan manual di luar kuota, carry-over reschedule, dan status run generator.">
        <x-slot:actions>
            <x-admin.status-badge tone="slate">Lingkungan: {{ $environment }}</x-admin.status-badge>
        </x-slot:actions>
    </x-admin.page-header>

    {{-- Ringkasan pendek: semua angka operasional tetap berasal dari controller. --}}
    <section class="rounded-xl border border-blue-200 bg-blue-50/70 px-4 py-3 shadow-sm" aria-label="Ringkasan shift APKUK">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="min-w-0">
                <div class="flex flex-wrap items-center gap-2">
                    <span class="rounded-md border border-blue-200 bg-white px-2 py-1 text-[10px] font-bold uppercase text-blue-700">Monitor kuota</span>
                    <span class="rounded-md border border-emerald-200 bg-emerald-50 px-2 py-1 text-[10px] font-semibold text-emerald-700">{{ $isCurrent ? 'Shift berjalan' : 'Shift terpilih' }}</span>
                    <span class="text-xs font-semibold text-slate-700">Shift {{ $code }} · {{ $shift['name'] ?? 'APKUK' }} · {{ \Illuminate\Support\Carbon::parse($date)->format('d/m/Y') }}</span>
                </div>
                <p class="mt-2 text-xs text-slate-600">{{ $fmt($window['start']) }} – {{ $fmt($window['end']) }} · Generator normal {{ $fmt($generatorSchedule['normal_at']) }}, catch-up sampai {{ $fmt($generatorSchedule['cutoff_at']) }}. Setelah cutoff tidak ada penerbitan otomatis.</p>
            </div>
            <div class="rounded-lg border border-blue-100 bg-white px-3 py-2 text-right">
                <div class="text-[10px] font-bold uppercase text-slate-500">Patokan otomatis / POSKO</div>
                <div class="text-lg font-bold text-blue-700">{{ $target }} <span class="text-xs font-normal text-slate-500">WO/shift</span></div>
            </div>
        </div>
        <div class="mt-2 flex flex-wrap items-center justify-between gap-2 border-t border-blue-100 pt-2 text-xs text-slate-600">
            <span><strong>{{ $rows->count() }} POSKO</strong> · Patokan <strong>{{ $rows->count() * $target }} WO otomatis</strong> · Total di atas patokan <strong>{{ $totals['overload'] }} WO</strong> (tambahan manual Admin/WO pindahan reschedule dapat sah)</span>
            <span class="font-semibold {{ $blockedReason ? 'text-amber-800' : 'text-blue-700' }}">Generator otomatis nonaktif di tampilan Web Admin: sumber INSPEKSI belum tersedia · Backend: {{ $blockedReason ?: 'jalur legacy masih ada, jangan digunakan' }}</span>
        </div>
    </section>

    @if ($latestGenerate)
        <section class="rounded-xl border border-slate-200 bg-white px-4 py-3 text-xs shadow-sm" aria-label="Run generator terakhir">
            <div class="flex flex-wrap items-center gap-2">
                <span class="font-bold text-slate-800">Run generator terakhir #{{ $latestGenerate->id }}</span>
                <x-admin.status-badge :tone="$statusTone[$latestGenerate->status] ?? 'slate'">{{ $latestGenerate->statusLabel() }}</x-admin.status-badge>
                <span class="text-slate-500">{{ $latestGenerate->trigger }} · {{ $fmt($latestGenerate->finished_at ?? $latestGenerate->started_at) }}</span>
            </div>
            @if ($latestGenerate->message)<p class="mt-1 text-slate-600">{{ $latestGenerate->message }}</p>@endif
        </section>
    @endif

    {{-- Empat tahap yang berbeda: kandidat tersedia, kandidat tertahan, rencana distribusi (pratinjau), WO diterbitkan. --}}
    <section class="grid grid-cols-2 gap-2 lg:grid-cols-4" aria-label="Tahapan dari kandidat ke WO" data-quota-stages>
        <div class="rounded-xl border border-emerald-200 bg-white px-4 py-3 shadow-sm">
            <div class="text-[10px] font-bold uppercase text-emerald-700">1 · Kandidat tersedia</div>
            <div class="mt-1 text-2xl font-black text-slate-900">{{ $territory['mapped'] ?? '—' }}</div>
            <p class="mt-1 text-[11px] text-slate-500">Data APKUK valid dan wilayah POSKO-nya terbukti. Siap dijadikan WO.</p>
        </div>
        <div class="rounded-xl border border-amber-200 bg-white px-4 py-3 shadow-sm">
            <div class="text-[10px] font-bold uppercase text-amber-700">2 · Kandidat tertahan</div>
            <div class="mt-1 text-2xl font-black text-slate-900">{{ $territory['held'] ?? '—' }}</div>
            <p class="mt-1 text-[11px] text-slate-500">Data valid, tetapi POSKO pemilik Section belum terbukti. Tidak dibagikan otomatis.</p>
        </div>
        <div class="rounded-xl border border-blue-200 bg-white px-4 py-3 shadow-sm">
            <div class="text-[10px] font-bold uppercase text-blue-700">3 · Rencana distribusi</div>
            <div class="mt-1 text-2xl font-black text-slate-900">{{ $latestPreview && $latestPreview->status === ApkukGenerationRun::STATUS_COMPLETED ? collect($latestPreview->summary)->sum('new_this_run') : '—' }}</div>
            <p class="mt-1 text-[11px] text-slate-500">Hasil pratinjau: usulan pembagian ke POSKO. Belum menjadi WO.</p>
        </div>
        <div class="rounded-xl border border-slate-300 bg-white px-4 py-3 shadow-sm">
            <div class="text-[10px] font-bold uppercase text-slate-700">4 · WO diterbitkan</div>
            <div class="mt-1 text-2xl font-black text-slate-900">{{ $rows->sum('total') }}</div>
            <p class="mt-1 text-[11px] text-slate-500">WO nyata pada shift ini (manual Admin, pindahan reschedule, atau generator).</p>
        </div>
    </section>

    {{-- Filter dan simulasi tetap dua aksi berbeda; generate tidak dibuka paksa. --}}
    <x-admin.panel flush title="Periode & pratinjau" description="Pilih hari operasional dan shift. Pratinjau menghitung kandidat tanpa membuat WO.">
        <x-admin.filter-bar :action="route('admin.shift-quota.index')" :reset-url="route('admin.shift-quota.index')" :active="request()->hasAny(['operational_date', 'shift_code'])">
            <x-admin.filter-input type="date" name="operational_date" label="Tanggal operasional" :value="$date" />
            <x-admin.filter-select name="shift_code" label="Shift" :options="$shiftOptions" :value="$code" :allow-empty="false" />
        </x-admin.filter-bar>
        <div class="flex flex-wrap items-center gap-2 px-4 py-2.5">
            <a href="{{ route('admin.shift-quota.index', ['operational_date' => $date, 'shift_code' => $code, 'pratinjau' => 'baca']) }}#pratinjau-apkuk" data-apkuk-dry-run-link class="inline-flex rounded-lg border border-blue-600 bg-blue-600 px-3 py-2 text-xs font-semibold text-white hover:bg-blue-700" title="Baseline historis APKUK SPS, rule-based {{ $ranking->name() }} {{ $ranking->version() }} (bukan ML). Bukan pengganti generator INSPEKSI. Tidak membuat WO dan tidak menyimpan apa pun.">Pratinjau baseline APKUK SPS (historis, baca-saja)</a>
            <a href="{{ route('admin.shift-quota.inspection-full', ['operational_date' => $date, 'shift_code' => $code]) }}" class="inline-flex rounded-lg border border-blue-300 bg-white px-3 py-2 text-xs font-semibold text-blue-700 hover:bg-blue-50">Lihat kandidat INSPEKSI (baca-saja)</a>
            <x-admin.unavailable-action label="Generate WO" variant="secondary" reason="Sumber INSPEKSI belum terintegrasi. WO otomatis tidak boleh dibuat dari generator legacy." />
            <span class="ml-auto text-[11px] text-amber-800">Aksi generator Web Admin ditangguhkan hingga integrasi INSPEKSI selesai</span>
        </div>
    </x-admin.panel>

    <section aria-label="Ringkasan kuota shift" class="space-y-2">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 class="text-sm font-bold text-slate-900">Ringkasan kuota shift</h2>
            <span class="text-xs text-slate-500">{{ $target }} WO otomatis/POSKO (rancangan) · WO manual Admin tidak dibatasi enam</span>
        </div>
        <div class="grid grid-cols-2 gap-2 md:grid-cols-3 xl:grid-cols-6">
            <x-admin.stat-card label="Patokan otomatis" :value="$rows->count() * $target" hint="Semua POSKO aktif pada shift ini" />
            <x-admin.stat-card label="WO terjadwal" :value="$rows->sum('total')" hint="WO nyata, tidak termasuk simulasi" tone="blue" />
            <x-admin.stat-card label="Sisa slot ke patokan" :value="$totals['open']" hint="Patokan dikurangi WO nyata; tidak diisi otomatis" tone="amber" />
            <x-admin.stat-card label="WO pindahan reschedule" :value="$totals['carry']" hint="Reschedule berlaku langsung ke shift ini; bukan limpahan antar-tim" />
            <x-admin.stat-card label="WO manual Admin" :value="$totals['manual']" hint="Diterbitkan Admin, bukan generator" />
            <x-admin.stat-card label="WO dari generator" :value="$totals['generated']" hint="Sudah tersimpan, bukan pratinjau" tone="blue" />
        </div>
    </section>

    <x-admin.panel flush title="Pencapaian kuota per POSKO" description="WO nyata, bukan simulasi. Enam adalah patokan otomatis, bukan batas total. Tambahan manual Admin maupun WO pindahan reschedule dapat membuat total di atas enam. Limpahan antar-tim (ROW/HARSUS) dan P0 tidak dihitung di sini. Alokasi generator lama masih historis.">
        @if ($load->failed('scheduled') || $load->failed('poskos'))
            <x-admin.error-state />
        @else
            <x-admin.table>
                <x-slot:head>
                    <th class="px-4 py-3">Posko</th><th class="px-4 py-3 text-right">Target</th><th class="px-4 py-3 text-right">Pindahan reschedule</th><th class="px-4 py-3 text-right">Manual Admin</th><th class="px-4 py-3 text-right">Generator</th><th class="px-4 py-3">Terisi / target</th><th class="px-4 py-3 text-right">Sisa slot</th><th class="px-4 py-3 text-right">Di atas patokan</th><th class="px-4 py-3">Mengapa belum {{ $target }}?</th><th class="px-4 py-3">Alokasi generate</th>
                </x-slot:head>
                @foreach ($rows as $row)
                    <tr class="hover:bg-slate-50" data-posko="{{ $row['posko']->nama_posko }}">
                        <td class="px-4 py-3 text-xs font-semibold">{{ $row['posko']->nama_posko }}</td>
                        <td class="px-4 py-3 text-right text-xs">{{ $target }}</td>
                        <td class="px-4 py-3 text-right text-xs" title="{{ $row['carry_over']->pluck('code')->implode(', ') }}">{{ $row['carry_over']->count() }}</td>
                        <td class="px-4 py-3 text-right text-xs">{{ $row['manual']->count() }}</td>
                        <td class="px-4 py-3 text-right text-xs">{{ $row['generated']->count() }}</td>
                        <td class="px-4 py-3 text-xs">
                            <div class="flex min-w-[135px] items-center gap-2">
                                <span class="w-12 shrink-0 font-bold text-slate-900">{{ $row['routine_total'] }}/{{ $target }}</span>
                                <div class="h-2 flex-1 overflow-hidden rounded-full bg-slate-100" role="progressbar" aria-label="Kuota {{ $row['posko']->nama_posko }}" aria-valuemin="0" aria-valuenow="{{ min($row['total'], $target) }}" aria-valuemax="{{ $target }}">
                                    <div class="h-full rounded-full bg-blue-600" style="width: {{ $target > 0 ? min(100, round(100 * $row['routine_total'] / $target)) : 0 }}%"></div>
                                </div>
                            </div>
                        </td>
                        <td class="px-4 py-3 text-right text-xs">{{ $row['open_slots'] }}</td>
                        <td class="px-4 py-3 text-right text-xs">
                            @if ($row['overload'])
                                <span class="font-semibold">{{ $row['overload'] }}</span>
                                <div class="text-slate-500" data-overload-source="allowed">Di atas patokan; WO manual dan pindahan reschedule dapat sah</div>
                            @else
                                —
                            @endif
                        </td>
                        <td class="px-4 py-3 text-xs {{ $row['open_slots'] ? 'text-amber-800' : 'text-emerald-700' }}" data-quota-reason>{{ $row['quota_reason'] }}</td>
                        <td class="px-4 py-3 text-xs">
                            @if ($row['allocation'])
                                Eksekusi #{{ $row['allocation']->generation_run_id }} · {{ $fmt($row['allocation']->generated_at) }}
                                <div class="text-slate-500" data-allocation-frozen>Saat generate: pindahan reschedule {{ $row['allocation']->carry_over_count }} + lain {{ $row['allocation']->existing_count }} + dibuat {{ $row['allocation']->generated_count }} = {{ $row['allocation']->total_count }}</div>
                                @if ($row['allocation']->shortfall_count > 0)<div class="text-amber-700">Kekurangan kandidat {{ $row['allocation']->shortfall_count }} (tidak diisi ulang otomatis)</div>@endif
                                @if ($row['allocation_drift'])
                                    <div class="text-blue-700" data-allocation-drift="{{ $row['allocation_drift'] }}">Berubah setelah generate: slot rutin kini {{ $row['routine_total'] }} ({{ $row['allocation_drift'] > 0 ? '+' : '' }}{{ $row['allocation_drift'] }})</div>
                                @endif
                                @if (($row['late_reschedule'] ?? 0) > 0)
                                    <div class="font-semibold text-amber-700">Reschedule masuk terlambat: {{ $row['late_reschedule'] }}; cek kelebihan alokasi.</div>
                                @endif
                            @else
                                <span class="text-slate-400">Belum digenerate</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </x-admin.table>
        @endif
    </x-admin.panel>

    <details class="group rounded-xl border border-amber-200 bg-amber-50/60 shadow-sm" data-quota-limitations>
        <summary class="flex cursor-pointer items-center justify-between gap-3 px-4 py-3 text-xs font-semibold text-amber-900">
            <span>Kesiapan generator INSPEKSI dan histori legacy APKUK</span>
            <span class="group-open:hidden">Lihat aturan +</span><span class="hidden group-open:inline">Tutup −</span>
        </summary>
        <div class="space-y-2 border-t border-amber-200 px-4 py-3 text-xs leading-relaxed text-amber-900">
            <p>Generator otomatis {{ $blockedReason ? 'nonaktif' : 'diizinkan di lingkungan ini' }}. Strategi yang tersedia adalah {{ $ranking->name() }} {{ $ranking->version() }}: baseline rule-based, bukan machine learning.</p>
            <p>Alur generator lama masih memakai kandidat APKUK SPS, bukan hasil INSPEKSI. Jangan aktifkan atau jalankan generate/pratinjau lama untuk keputusan operasional. Production dan Neon tetap ditolak oleh pengaman; integrasi sumber INSPEKSI, validasi dan ML belum selesai.</p>
            <p>Pratinjau legacy tidak membuat WO, tetapi mencatat run/shift pada database. Kandidat yang belum terpetakan Section–POSKO ditahan. Target 6 WO otomatis dan tambahan manual Admin kini kebijakan yang terpisah; generator lama belum menerapkan pemisahan ini.</p>
        </div>
    </details>

    @php $isDryRun = $isDryRun ?? false; @endphp
    <details id="pratinjau-apkuk" class="rounded-xl border border-slate-200 bg-white shadow-sm" data-quota-preview @if($isDryRun) data-quota-dry-run @endif @if($latestPreview) open @endif>
        <summary class="flex cursor-pointer items-center justify-between gap-3 px-4 py-3 text-sm font-semibold text-slate-800">
            <span>{{ $isDryRun ? 'Pratinjau baseline APKUK SPS — historis, baca-saja, tidak disimpan' : 'Hasil pratinjau '.($latestPreview ? 'terakhir (#'.$latestPreview->id.')' : '- belum dijalankan') }}</span>
            <span class="text-xs text-blue-600">Lihat rincian +</span>
        </summary>
        <div class="px-3 pb-3">
            @if ($isDryRun)
                <x-admin.notice tone="warning" title="Baseline historis APKUK SPS — bukan generator INSPEKSI:">Sumber WO otomatis yang disetujui adalah INSPEKSI; pratinjau ini hanya pembanding baseline dari data APKUK SPS aktual. Dihitung dengan baseline rule-based {{ $latestPreview->strategy }} {{ $latestPreview->strategy_version }} (bukan ML): kebutuhan kurang bh terbesar, lalu laporan tertua. Posko ditentukan dari Section–Posko (SECTION_PIC_RAW); maksimal {{ $target }} WO SYSTEM per Posko per shift dikurangi WO yang sudah terjadwal. Tidak ada WO, alokasi, atau log eksekusi yang disimpan dan generator tetap nonaktif — terbitkan WO lewat <a class="font-semibold underline" href="{{ route('admin.work-orders.create') }}">Buat WO APKUK Manual</a>.</x-admin.notice>
            @endif
            <x-admin.panel :title="$isDryRun ? 'Rencana baseline per POSKO (APKUK SPS historis, baca-saja)' : 'Hasil pratinjau terakhir'.($latestPreview ? ' (#'.$latestPreview->id.')' : '')" :description="$latestPreview ? ($isDryRun ? 'BACA-SAJA · ' : 'SIMULASI · ').$fmt($latestPreview->finished_at ?? $latestPreview->started_at).' · '.$latestPreview->strategy.' '.$latestPreview->strategy_version.' · tidak ada WO yang dibuat' : 'Belum ada pratinjau untuk shift ini.'">
                @if ($latestPreview && $latestPreview->status === ApkukGenerationRun::STATUS_COMPLETED)
                    <div class="space-y-4">
                        <x-admin.table min-width="min-w-[900px]">
                            <x-slot:head>
                                <th class="px-4 py-3">Posko</th><th class="px-4 py-3 text-right">Limpahan</th><th class="px-4 py-3 text-right">Lain</th><th class="px-4 py-3 text-right">Akan dibuat</th><th class="px-4 py-3 text-right">Total</th><th class="px-4 py-3 text-right">Kekurangan</th><th class="px-4 py-3 text-right">Kelebihan</th><th class="px-4 py-3">Kandidat terpilih (peringkat · tiang · kurang bh)</th>
                            </x-slot:head>
                            @foreach ($latestPreview->summary ?? [] as $item)
                                <tr data-preview-posko="{{ $item['posko'] }}">
                                    <td class="px-4 py-3 text-xs font-semibold">{{ $item['posko'] }}<div class="font-normal text-slate-500">{{ $poskoStatus[$item['status']] ?? $item['status'] }}</div></td>
                                    <td class="px-4 py-3 text-right text-xs">{{ $item['carry_over'] }}</td>
                                    <td class="px-4 py-3 text-right text-xs">{{ $item['existing'] }}</td>
                                    <td class="px-4 py-3 text-right text-xs">{{ $item['new_this_run'] }}</td>
                                    <td class="px-4 py-3 text-right text-xs font-semibold">{{ $item['total'] }}</td>
                                    <td class="px-4 py-3 text-right text-xs {{ $item['shortfall'] ? 'text-amber-700 font-semibold' : '' }}">{{ $item['shortfall'] }}</td>
                                    <td class="px-4 py-3 text-right text-xs">{{ $item['overload'] ?: '—' }}</td>
                                    <td class="px-4 py-3 text-xs">
                                        @forelse ($item['planned'] as $planned)
                                            @if (($planned['source'] ?? null) === 'INSPEKSI')
                                                <div>#{{ $planned['rank'] }} · <a class="text-blue-700" href="{{ route('admin.inspeksi.show', $planned['inspection_id']) }}">{{ $planned['no_tiang'] }}</a> · {{ $planned['kurang_bh'] }} bh <span class="rounded bg-emerald-50 px-1 text-[10px] font-semibold text-emerald-700">Temuan INSPEKSI</span></div>
                                            @else
                                                <div>#{{ $planned['rank'] }} · <a class="text-blue-700" href="{{ route('admin.apkuk.show', $planned['apkuk_id']) }}">{{ $planned['no_tiang'] }}</a> · {{ $planned['kurang_bh'] }} bh</div>
                                            @endif
                                        @empty
                                            @if ($item['status'] === ApkukShiftGenerator::POSKO_ALREADY_GENERATED)
                                                <span class="text-amber-700" data-frozen-allocation>Alokasi sudah dibekukan oleh eksekusi #{{ $item['generated_by_run_id'] }}: {{ $item['new'] }} WO dibuat{{ $item['shortfall'] ? ', kekurangan '.$item['shortfall'].' tidak diisi ulang otomatis' : '' }}. Kandidat sah saat ini: {{ $item['eligible_candidates'] }}.@isset($item['current_total']) WO nyata saat pratinjau: {{ $item['current_total'] }}.@endisset</span>
                                            @else
                                                <span class="text-slate-400">{{ $item['eligible_candidates'] === 0 ? 'Tidak ada kandidat sah untuk Posko ini' : 'Tidak ada slot kosong' }}</span>
                                            @endif
                                        @endforelse
                                    </td>
                                </tr>
                            @endforeach
                        </x-admin.table>
                    </div>
                @elseif ($latestPreview)
                    <x-admin.notice tone="warning" :title="$latestPreview->statusLabel().':'">{{ $latestPreview->message }}</x-admin.notice>
                @else
                    <x-admin.empty-state title="Belum ada pratinjau." description="Jalankan pratinjau untuk melihat rencana tanpa membuat WO." />
                @endif
            </x-admin.panel>
        </div>
    </details>

    @php $heldRun = $latestPreview ?? $latestGenerate; $breakdown = $heldRun?->breakdown; @endphp
    <details class="rounded-xl border border-slate-200 bg-white shadow-sm" data-quota-breakdown @if($breakdown) open @endif>
        <summary class="flex cursor-pointer items-center justify-between gap-3 px-4 py-3 text-sm font-semibold text-slate-800">
            <span>Histori kandidat legacy APKUK SPS (bukan INSPEKSI)</span>
            <span class="text-xs text-blue-600">Lihat rincian +</span>
        </summary>
        <div class="px-3 pb-3">
            <x-admin.panel :title="'Rincian laporan APKUK'.($breakdown ? ' ('.($heldRun->exists ? 'eksekusi #'.$heldRun->id : 'pratinjau baca-saja').')' : '')" description="Mengapa laporan APKUK menjadi atau tidak menjadi kandidat WO pada eksekusi terakhir. Laporan tidak sah dihitung sekali menurut alasan utamanya.">
                @if (! $breakdown)
                    <x-admin.empty-state title="Belum ada rincian." description="Jalankan pratinjau untuk menghitung rincian laporan." />
                @else
                    <div class="grid gap-6 lg:grid-cols-3">
                        <div data-breakdown="eligible-mapped">
                            <h3 class="text-xs font-semibold text-slate-800">Sah dan terpetakan ke Posko: {{ $breakdown['eligible_mapped'] }}</h3>
                            <ul class="mt-2 space-y-1 text-xs text-slate-600">
                                @foreach ($breakdown['eligible_mapped_by_posko'] as $posko => $count)
                                    <li class="flex justify-between gap-3"><span>{{ $posko }}</span><span class="font-semibold">{{ $count }}</span></li>
                                @endforeach
                            </ul>
                        </div>
                        <div data-breakdown="eligible-held">
                            <h3 class="text-xs font-semibold text-slate-800">Sah, Section–Posko tidak terbukti (ditahan): {{ $breakdown['eligible_held'] }}</h3>
                            <ul class="mt-2 space-y-1 text-xs text-slate-600">
                                @forelse ($breakdown['eligible_held_by_reason'] as $reason => $count)
                                    <li class="flex justify-between gap-3" data-breakdown-reason="{{ $reason }}"><span>{{ SectionPoskoMap::LABELS[$reason] ?? $reason }}</span><span class="font-semibold">{{ $count }}</span></li>
                                @empty
                                    <li class="text-slate-400">Tidak ada.</li>
                                @endforelse
                            </ul>
                        </div>
                        <div data-breakdown="not-eligible">
                            <h3 class="text-xs font-semibold text-slate-800">Tidak sah: {{ $breakdown['not_eligible'] }}</h3>
                            <ul class="mt-2 space-y-1 text-xs text-slate-600">
                                @forelse ($breakdown['not_eligible_by_primary'] as $issue => $count)
                                    <li class="flex justify-between gap-3" data-breakdown-reason="{{ $issue }}"><span>{{ ApkukCandidateService::LABELS[$issue] ?? $issue }}</span><span class="font-semibold">{{ $count }}</span></li>
                                @empty
                                    <li class="text-slate-400">Tidak ada.</li>
                                @endforelse
                            </ul>
                        </div>
                    </div>
                    <p class="mt-4 text-xs text-slate-500">
                        Laporan aktif {{ $breakdown['reports_active'] }} = sah {{ $breakdown['eligible'] }} + tidak sah {{ $breakdown['not_eligible'] }}.
                        Histori/diarsipkan (tidak dinilai): {{ $breakdown['reports_archived'] }}.
                    </p>
                @endif
            </x-admin.panel>
        </div>
    </details>

    <details class="rounded-xl border border-slate-200 bg-white shadow-sm" data-quota-held @if(count($heldRun?->held ?? []) > 0) open @endif>
        <summary class="flex cursor-pointer items-center justify-between gap-3 px-4 py-3 text-sm font-semibold text-slate-800">
            <span>Kandidat ditahan ({{ count($heldRun?->held ?? []) }})</span>
            <span class="text-xs text-blue-600">Lihat rincian +</span>
        </summary>
        <div class="px-3 pb-3">
            <x-admin.panel flush :title="'Kandidat ditahan ('.count($heldRun?->held ?? []).')'" description="Kandidat APKUK yang sah tetapi Posko penanggung jawabnya tidak dapat dibuktikan dari SECTION_PIC_RAW. Tidak diberikan ke Posko mana pun; perbaiki Section (koreksi internal ber-audit) atau data sumber.">
                @if (empty($heldRun?->held))
                    <x-admin.empty-state title="Tidak ada kandidat ditahan pada eksekusi terakhir." />
                @else
                    <x-admin.table>
                        <x-slot:head><th class="px-4 py-3">Tiang</th><th class="px-4 py-3">Penyulang</th><th class="px-4 py-3">Section sumber / efektif</th><th class="px-4 py-3">Alasan</th></x-slot:head>
                        @foreach (array_slice($heldRun->held, 0, 100) as $held)
                            <tr data-held-reason="{{ $held['reason'] }}">
                                <td class="px-4 py-3 text-xs"><a class="font-semibold text-blue-700" href="{{ route('admin.apkuk.show', $held['apkuk_id']) }}">{{ $held['no_tiang'] }}</a><div class="font-mono text-[10px] text-slate-400">{{ $held['source_id'] }}</div></td>
                                <td class="px-4 py-3 text-xs">{{ $held['penyulang'] ?? '-' }}</td>
                                <td class="px-4 py-3 text-xs">{{ $held['section_sumber'] ?? '(kosong)' }}@if ($held['section_efektif'] && $held['section_efektif'] !== $held['section_sumber'])<div class="text-blue-700">Efektif: {{ $held['section_efektif'] }}</div>@endif</td>
                                <td class="px-4 py-3 text-xs">{{ $held['reason_label'] }}</td>
                            </tr>
                        @endforeach
                    </x-admin.table>
                    @if (count($heldRun->held) > 100)
                        <p class="px-4 py-3 text-xs text-slate-500">Menampilkan 100 dari {{ count($heldRun->held) }} kandidat ditahan.</p>
                    @endif
                @endif
            </x-admin.panel>
        </div>
    </details>

    <details class="rounded-xl border border-slate-200 bg-white shadow-sm" data-quota-history @if($runs->isNotEmpty()) open @endif>
        <summary class="flex cursor-pointer items-center justify-between gap-3 px-4 py-3 text-sm font-semibold text-slate-800">
            <span>Riwayat pratinjau dan generate ({{ $runs->count() }})</span>
            <span class="text-xs text-blue-600">Lihat riwayat +</span>
        </summary>
        <div class="px-3 pb-3">
            <x-admin.panel flush title="Riwayat eksekusi shift ini" description="Pratinjau (simulasi) dan generate tercatat terpisah, lengkap dengan strategi, lingkungan, dan pelaksana.">
                <x-admin.table>
                    <x-slot:head><th class="px-4 py-3">#</th><th class="px-4 py-3">Mode</th><th class="px-4 py-3">Status</th><th class="px-4 py-3">Strategi</th><th class="px-4 py-3">Lingkungan</th><th class="px-4 py-3">Oleh</th><th class="px-4 py-3">Waktu</th></x-slot:head>
                    @forelse ($runs as $run)
                        <tr>
                            <td class="px-4 py-3 text-xs">{{ $run->id }}</td>
                            <td class="px-4 py-3 text-xs">{{ $run->modeLabel() }}</td>
                            <td class="px-4 py-3 text-xs"><x-admin.status-badge :tone="$statusTone[$run->status] ?? 'slate'">{{ $run->statusLabel() }}</x-admin.status-badge>@if ($run->message)<div class="mt-1 text-slate-500">{{ $run->message }}</div>@endif</td>
                            <td class="px-4 py-3 text-xs">{{ $run->strategy }} {{ $run->strategy_version }}<div class="text-slate-500">{{ $run->is_machine_learning ? 'Model ML' : 'Rule-based (bukan ML)' }}</div></td>
                            <td class="px-4 py-3 text-xs">{{ $run->app_environment }}</td>
                            <td class="px-4 py-3 text-xs">{{ $run->triggeredBy?->name ?? $run->triggeredBy?->username ?? $run->trigger }}</td>
                            <td class="px-4 py-3 text-xs">{{ $fmt($run->started_at) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="7"><x-admin.empty-state title="Belum ada eksekusi untuk shift ini." /></td></tr>
                    @endforelse
                </x-admin.table>
            </x-admin.panel>
        </div>
    </details>
</div>
@endsection
