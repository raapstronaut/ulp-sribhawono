@extends('layouts.admin')

@section('title', 'Kualitas Data')

@section('content')
@php
    $tz = \App\Services\ShiftService::TIMEZONE;
    $fmt = fn ($dt) => $dt ? \Illuminate\Support\Carbon::parse($dt)->timezone($tz)->format('d/m/Y H:i').' WIB' : '-';
    $n = fn ($v) => number_format((int) $v, 0, ',', '.');
    $classTone = [
        'ELIGIBLE' => 'emerald', 'TERTAHAN_MAPPING' => 'amber', 'TERTAHAN_KONFLIK' => 'red', 'ANOMALI_KEBUTUHAN' => 'violet',
        'TERIKAT_WO' => 'blue', 'BUKAN_LAPORAN_TERBARU' => 'slate', 'TIDAK_ELIGIBLE' => 'slate',
        'SECTION_DAN_POSKO_PIC_TERBUKTI' => 'emerald', 'SECTION_TIDAK_ADA_DI_SECTION_PIC' => 'amber', 'SECTION_TIANG_KOSONG' => 'amber',
        'SECTION_TIANG_AMBIGU' => 'red', 'TIANG_TIDAK_DITEMUKAN' => 'red', 'PENYULANG_POHON_BERBEDA_DENGAN_TIANG' => 'red', 'POSKO_PIC_TIDAK_TERBUKTI' => 'amber', 'ID_POHON_GANDA' => 'red', 'ID_POHON_KOSONG' => 'red',
    ];
    $url = fn (array $q) => route('admin.data-quality.index', array_filter($q, fn ($v) => $v !== '' && $v !== null));
@endphp
<div class="mx-auto max-w-7xl space-y-6" data-data-quality-tab="{{ $tab }}">
    <x-admin.page-header
        section="Data"
        title="Kualitas Data Operasional"
        state="live"
        description="Pemeriksaan baca saja atas data APKUK, mapping Section–POSKO, dan vegetasi dari database aplikasi. Halaman ini tidak mengubah data, tidak mengesahkan alias, dan tidak menerbitkan WO."
    />

    <div class="flex flex-wrap items-center justify-between gap-3">
        <nav aria-label="Tab kualitas data" class="flex flex-wrap gap-2">
            @foreach ($tabs as $key => $label)
                <a href="{{ $url(['tab' => $key]) }}" @if ($tab === $key) aria-current="page" @endif
                   class="rounded-lg px-3 py-2 text-sm font-semibold {{ $tab === $key ? 'bg-blue-600 text-white shadow-sm' : 'bg-white text-slate-600 border border-slate-200 hover:bg-blue-50' }}">{{ $label }}</a>
            @endforeach
        </nav>
        <div class="text-[11px] text-slate-500">
            Diamati: <strong>{{ $fmt($observed_at) }}</strong>
            · Sinkron APKUK terakhir: <strong>{{ $apkuk_last_sync ? $fmt($apkuk_last_sync->finished_at).' ('.$apkuk_last_sync->status.')' : 'belum ada catatan' }}</strong>
            · Impor vegetasi: <strong>{{ $fmt($vegetation_imported_at) }}</strong>
        </div>
    </div>

    @if ($tab !== 'vegetasi')
        <div class="grid grid-cols-2 gap-3 md:grid-cols-4">
            <x-admin.stat-card label="Laporan APKUK aktif" :value="$n($summary['reports_active'])" />
            <x-admin.stat-card label="Kandidat sah (eligible)" :value="$n($summary['eligible_total'])" hint="terpetakan + tertahan mapping" />
            <x-admin.stat-card label="Eligible terpetakan POSKO" tone="emerald" :value="$n($summary['by_class']['ELIGIBLE'])"
                :hint="collect($summary['eligible_by_posko'])->map(fn ($v, $k) => $k.' '.$v)->implode(', ') ?: 'tidak ada'" />
            <x-admin.stat-card label="Eligible tertahan mapping" tone="amber" :value="$n($summary['by_class']['TERTAHAN_MAPPING'])" />
        </div>
    @endif

    @if ($tab === 'apkuk')
        <x-admin.notice tone="info" title="Cara membaca klasifikasi.">
            Satu baris per laporan APKUK aktif, diklasifikasi dengan aturan kandidat yang sama dengan generator. Anomali kebutuhan adalah data yang
            <strong>perlu klarifikasi</strong> ke pemilik data SPS, bukan kesalahan pasti. Status mapping "ALIAS_USULAN" berarti laporan akan terpetakan
            <strong>bila</strong> alias usulan disahkan; alias itu tidak aktif.
        </x-admin.notice>

        <div class="grid grid-cols-1 gap-4 lg:grid-cols-3">
            <x-admin.panel title="Distribusi klasifikasi">
                <ul class="space-y-1 text-sm">
                    @foreach (\App\Services\DataQuality\ApkukDataQuality::CLASSES as $key => $label)
                        <li class="flex justify-between gap-2"><a class="text-blue-700 hover:underline" href="{{ $url(['tab' => 'apkuk', 'class' => $key]) }}">{{ $label }}</a><strong>{{ $n($summary['by_class'][$key]) }}</strong></li>
                    @endforeach
                </ul>
            </x-admin.panel>
            <x-admin.panel title="Anomali kebutuhan" description="Laporan terbaru per tiang (di luar kurung: termasuk laporan lama).">
                <ul class="space-y-1 text-sm">
                    @forelse ($summary['anomalies_on_latest'] as $key => $count)
                        <li class="flex justify-between gap-2"><a class="text-blue-700 hover:underline" href="{{ $url(['tab' => 'apkuk', 'class' => 'ANOMALI_KEBUTUHAN', 'issue' => $key]) }}">{{ \App\Services\DataQuality\ApkukDataQuality::ANOMALY_LABELS[$key] ?? $key }}</a>
                            <strong>{{ $n($count) }} <span class="text-xs font-normal text-slate-500">({{ $n($summary['anomalies_including_superseded'][$key] ?? $count) }})</span></strong></li>
                    @empty
                        <li class="text-slate-500">Tidak ada anomali.</li>
                    @endforelse
                </ul>
            </x-admin.panel>
            <x-admin.panel title="Alasan tertahan">
                <ul class="space-y-1 text-sm">
                    @forelse ($summary['held_by_reason'] as $key => $count)
                        <li class="flex justify-between gap-2"><span>{{ $issueOptions[$key] ?? $key }}</span><strong>{{ $n($count) }}</strong></li>
                    @empty
                        <li class="text-slate-500">Tidak ada yang tertahan.</li>
                    @endforelse
                </ul>
            </x-admin.panel>
        </div>
    @endif

    @if ($tab === 'mapping')
        <x-admin.notice tone="warning" title="Simulasi baca saja.">
            {{ $simulation['note'] }} Halaman ini tidak menyediakan aksi persetujuan. Distribusi memakai slot kosong shift {{ $simulation['date'] }} / {{ $simulation['shift'] }};
            kuota adalah batas maksimum, bukan kewajiban.
        </x-admin.notice>

        <x-admin.panel flush title="Alias Section usulan" description="Bukti, POSKO usulan, dan jumlah laporan yang terdampak.">
            <x-admin.table min-width="min-w-[1100px]">
                <x-slot:head>
                    <th class="px-4 py-3">Penyulang</th><th class="px-4 py-3">Nama sumber → canonical</th><th class="px-4 py-3">Status</th>
                    <th class="px-4 py-3">POSKO usulan</th><th class="px-4 py-3 text-right">Laporan aktif</th><th class="px-4 py-3 text-right">Tertahan kini</th>
                    <th class="px-4 py-3 text-right">Terlepas bila disahkan</th><th class="px-4 py-3">Bukti</th>
                </x-slot:head>
                @foreach ($simulation['aliases'] as $alias)
                    <tr class="align-top">
                        <td class="px-4 py-3 font-semibold">{{ $alias['penyulang'] }}</td>
                        <td class="px-4 py-3"><span class="font-mono text-xs">{{ $alias['alias'] }}</span> → <span class="font-mono text-xs">{{ $alias['canonical'] }}</span></td>
                        <td class="px-4 py-3"><x-admin.status-badge tone="amber">{{ $alias['config_status'] }}</x-admin.status-badge></td>
                        <td class="px-4 py-3">{{ $alias['proposed_posko'] ?? '—' }}@if ($alias['target_reason'])<div class="text-xs text-red-600">{{ $alias['target_reason'] }}</div>@endif</td>
                        <td class="px-4 py-3 text-right">{{ $n($alias['active_reports']) }}</td>
                        <td class="px-4 py-3 text-right">{{ $n($alias['held_now']) }}</td>
                        <td class="px-4 py-3 text-right font-semibold">{{ $n($alias['released_if_approved']) }}</td>
                        <td class="px-4 py-3 text-xs text-slate-600"><ul class="list-disc pl-4">@foreach ($alias['evidence'] as $line)<li>{{ $line }}</li>@endforeach</ul></td>
                    </tr>
                @endforeach
            </x-admin.table>
        </x-admin.panel>

        @if ($simulation['uncovered_held'] !== [])
            <x-admin.panel flush title="Kandidat tertahan tanpa alias usulan">
                <x-admin.table>
                    <x-slot:head><th class="px-4 py-3">Penyulang</th><th class="px-4 py-3">Section sumber</th><th class="px-4 py-3">Alasan</th><th class="px-4 py-3 text-right">Kandidat</th></x-slot:head>
                    @foreach ($simulation['uncovered_held'] as $row)
                        <tr><td class="px-4 py-3">{{ $row['penyulang'] }}</td><td class="px-4 py-3 font-mono text-xs">{{ $row['section_sumber'] }}</td><td class="px-4 py-3">{{ $row['reason'] }}</td><td class="px-4 py-3 text-right">{{ $n($row['candidates']) }}</td></tr>
                    @endforeach
                </x-admin.table>
            </x-admin.panel>
        @endif

        <x-admin.panel flush title="Perubahan distribusi WO bila alias disahkan (simulasi)" description="Rencana = min(slot kosong, kandidat eligible). Tidak ada WO yang dibuat.">
            <x-admin.table>
                <x-slot:head>
                    <th class="px-4 py-3">POSKO</th><th class="px-4 py-3 text-right">Eligible kini</th><th class="px-4 py-3 text-right">Eligible bila disahkan</th>
                    <th class="px-4 py-3 text-right">Slot terisi</th><th class="px-4 py-3 text-right">Slot kosong</th><th class="px-4 py-3 text-right">Rencana kini</th><th class="px-4 py-3 text-right">Rencana bila disahkan</th>
                </x-slot:head>
                @foreach ($simulation['distribution'] as $row)
                    <tr>
                        <td class="px-4 py-3 font-semibold">{{ $row['posko'] }}@if ($row['allocation_frozen']) <x-admin.status-badge>alokasi shift sudah dibuat</x-admin.status-badge>@endif</td>
                        <td class="px-4 py-3 text-right">{{ $n($row['eligible_now']) }}</td><td class="px-4 py-3 text-right">{{ $n($row['eligible_if_approved']) }}</td>
                        <td class="px-4 py-3 text-right">{{ $n($row['occupied']) }}</td><td class="px-4 py-3 text-right">{{ $n($row['free_slots']) }}</td>
                        <td class="px-4 py-3 text-right">{{ $n($row['planned_now']) }}</td><td class="px-4 py-3 text-right font-semibold">{{ $n($row['planned_if_approved']) }}</td>
                    </tr>
                @endforeach
            </x-admin.table>
        </x-admin.panel>
    @endif

    @if ($tab === 'vegetasi')
        @php($v = $vegetation)
        <x-admin.notice tone="warning" title="Risiko vegetasi tetap UNKNOWN.">
            Semantik jarak kabel: <strong>{{ $v['risk']['cable_distance_semantics'] }}</strong>; referensi jarak terverifikasi: {{ $n($v['references']['verified_distance']) }};
            referensi pertumbuhan terverifikasi: {{ $n($v['references']['verified_growth']) }}. Tanpa konfirmasi DT-8, risiko tidak dihitung dan tidak ada yang dianggap rendah.
            Kondisi SPS di bawah adalah klasifikasi mentah sumber, bukan risiko yang tervalidasi.
        </x-admin.notice>

        <div class="grid grid-cols-2 gap-3 md:grid-cols-4">
            <x-admin.stat-card label="Pohon (VEGETASI_RAW)" :value="$n($v['trees'])" />
            <x-admin.stat-card label="ID POHON unik" :value="$n($v['unique_ids'])" />
            <x-admin.stat-card label="Risiko UNKNOWN" tone="amber" :value="$v['risk']['unknown'] === null ? null : $n($v['risk']['unknown'])" unavailable-label="Belum dihitung" />
            <x-admin.stat-card label="Kandidat ROW sah" :value="$v['risk']['row_candidates_valid'] === null ? null : $n($v['risk']['row_candidates_valid'])" :hint="$v['risk']['held_reason']" unavailable-label="Belum dihitung" />
        </div>

        <div class="grid grid-cols-1 gap-4 lg:grid-cols-3">
            <x-admin.panel title="Lokasi & kepemilikan" description="Section diambil dari tiang (ASSET_RAW); POSKO dari SECTION_PIC_RAW.">
                <ul class="space-y-1 text-sm">
                    @foreach (\App\Services\DataQuality\VegetationDataQuality::LOCATION_CLASSES as $key => $label)
                        <li class="flex justify-between gap-2"><a class="text-blue-700 hover:underline" href="{{ $url(['tab' => 'vegetasi', 'class' => $key]) }}">{{ $label }}</a><strong>{{ $n($v['location'][$key]) }}</strong></li>
                    @endforeach
                </ul>
            </x-admin.panel>
            <x-admin.panel title="Kelengkapan & nilai mentah (DT-8)" :description="$v['dt8_observed']['note']">
                <ul class="space-y-1 text-sm">
                    <li class="flex justify-between"><span>Jarak pohon saat ini numerik</span><strong>{{ $n($v['distance']['jarak_pohon_saat_ini_numeric']) }}</strong></li>
                    <li class="flex justify-between"><span>Jarak pohon numerik</span><strong>{{ $n($v['distance']['jarak_pohon_numeric']) }}</strong></li>
                    <li class="flex justify-between"><span>jarak_aman terisi</span><strong>{{ $n($v['distance']['jarak_aman_present']) }}</strong></li>
                    <li class="flex justify-between"><span>jarak_bahaya terisi</span><strong>{{ $n($v['distance']['jarak_bahaya_present']) }}</strong></li>
                    <li class="flex justify-between"><span>Tanggal periksa terisi</span><strong>{{ $n($v['distance']['tanggal_periksa_present']) }}</strong></li>
                </ul>
                <div class="mt-3 text-xs text-slate-600">
                    jarak_aman (mentah): @foreach ($v['dt8_observed']['jarak_aman_raw'] as $val => $c)<span class="mr-2 font-mono">{{ $val }}={{ $n($c) }}</span>@endforeach<br>
                    pertumbuhan (kode mentah): @foreach ($v['dt8_observed']['pertumbuhan_pohon_raw'] as $val => $c)<span class="mr-2 font-mono">{{ $val }}={{ $n($c) }}</span>@endforeach
                </div>
            </x-admin.panel>
            <x-admin.panel title="Kondisi SPS & riwayat" description="Klasifikasi mentah sumber; bukan risiko.">
                <ul class="space-y-1 text-sm">
                    @foreach ($v['sps_kondisi_raw'] as $label => $c)
                        <li class="flex justify-between"><span>{{ $label }}</span><strong>{{ $n($c) }}</strong></li>
                    @endforeach
                </ul>
                <p class="mt-3 text-xs text-slate-600">
                    Pohon dengan WO ROW aktif: <strong>{{ $n($v['row_work']['trees_with_active_row_work_order']) }}</strong>;
                    dengan WO ROW selesai: <strong>{{ $n($v['row_work']['trees_with_completed_row_work_order']) }}</strong>.
                    WO aktif {{ $n($v['row_work']['work_orders_active']) }}, selesai {{ $n($v['row_work']['work_orders_completed']) }}, dibatalkan {{ $n($v['row_work']['work_orders_cancelled']) }} (tidak dihitung sebagai pekerjaan).
                    {{ $v['row_work']['note'] }}
                </p>
                <p class="mt-2 text-xs text-slate-600">
                    Identitas tiang ASSET_RAW: {{ $n($v['identity']['asset_ids']) }} ID; ID dengan &gt;1 baris: {{ $n($v['identity']['asset_ids_with_multiple_rows']) }};
                    ID di &gt;1 penyulang: {{ $n($v['identity']['asset_ids_with_multiple_penyulang']) }} (diperiksa, bukan diasumsikan unik).
                </p>
            </x-admin.panel>
        </div>
    @endif

    @if ($tab !== 'mapping')
        <x-admin.panel flush title="Drill-down" :description="'Total sesuai filter: '.$n($paginator->total()).' baris; '.\App\Http\Controllers\Admin\DataQualityController::PER_PAGE.' per halaman.'">
            <x-admin.filter-bar :action="route('admin.data-quality.index')" :reset-url="$url(['tab' => $tab])"
                :active="collect($filters)->filter(fn ($v) => $v !== '')->isNotEmpty()">
                <input type="hidden" name="tab" value="{{ $tab }}">
                <x-admin.filter-select name="class" label="Klasifikasi" :options="$classOptions" :value="$filters['class']" />
                <x-admin.filter-select name="penyulang" label="Penyulang" :options="$penyulangOptions" :value="$filters['penyulang']" />
                <x-admin.filter-select name="posko" label="POSKO" :options="$poskoOptions" :value="$filters['posko']" />
                @if ($tab === 'apkuk')
                    <x-admin.filter-select name="issue" label="Jenis masalah" :options="$issueOptions" :value="$filters['issue']" />
                @endif
                <x-admin.filter-input name="q" :label="$tab === 'apkuk' ? 'No. tiang / ID sumber' : 'ID pohon / ID tiang'" :value="$filters['q']" />
            </x-admin.filter-bar>

            @if ($paginator->total() === 0)
                <x-admin.empty-state title="Tidak ada baris yang cocok dengan filter." />
            @elseif ($tab === 'apkuk')
                <x-admin.table min-width="min-w-[1400px]">
                    <x-slot:head>
                        <th class="px-3 py-3">ID sumber</th><th class="px-3 py-3">Aset (no. tiang)</th><th class="px-3 py-3">Penyulang</th><th class="px-3 py-3">Section sumber / canonical</th>
                        <th class="px-3 py-3">POSKO</th><th class="px-3 py-3">Status eksekusi</th><th class="px-3 py-3 text-right">Kebutuhan (BH)</th><th class="px-3 py-3">WO aktif</th>
                        <th class="px-3 py-3">Klasifikasi / alasan</th><th class="px-3 py-3">Verifikasi mapping</th><th class="px-3 py-3">Provenance</th>
                    </x-slot:head>
                    @foreach ($paginator->items() as $row)
                        <tr class="align-top" data-apkuk-id="{{ $row['apkuk_id'] }}">
                            <td class="px-3 py-2 font-mono text-xs"><a class="text-blue-700 hover:underline" href="{{ route('admin.apkuk.show', $row['apkuk_id']) }}">{{ $row['source_id'] ?? '#'.$row['apkuk_id'] }}</a></td>
                            <td class="px-3 py-2 font-mono text-xs">{{ $row['no_tiang'] }}</td>
                            <td class="px-3 py-2">{{ $row['penyulang_canonical'] ?? $row['penyulang_raw'] }}</td>
                            <td class="px-3 py-2 text-xs">{{ $row['section_sumber'] ?? '—' }}@if ($row['section_canonical'] && $row['section_canonical'] !== $row['section_sumber'])<div class="text-slate-500">→ {{ $row['section_canonical'] }}</div>@endif</td>
                            <td class="px-3 py-2">{{ $row['posko'] ?? '—' }}@if ($row['posko_if_alias_approved'])<div class="text-xs text-amber-700">bila alias disahkan: {{ $row['posko_if_alias_approved'] }}</div>@endif</td>
                            <td class="px-3 py-2 text-xs">{{ $row['status'] ?? '(kosong)' }}</td>
                            <td class="px-3 py-2 text-right">{{ $row['kurang_bh'] ?? '—' }}</td>
                            <td class="px-3 py-2 font-mono text-xs">{{ $row['active_work_order'] ?? '—' }}</td>
                            <td class="px-3 py-2"><x-admin.status-badge :tone="$classTone[$row['class']] ?? 'slate'">{{ $row['class'] }}</x-admin.status-badge>
                                <div class="text-xs text-slate-500">{{ $row['anomaly'] ? (\App\Services\DataQuality\ApkukDataQuality::ANOMALY_LABELS[$row['anomaly']] ?? $row['anomaly']) : ($row['reason'] ? ($issueOptions[$row['reason']] ?? $row['reason']) : '') }}</div></td>
                            <td class="px-3 py-2 text-xs">{{ $row['mapping_status'] }}@if ($row['mapping_reason'])<div class="text-slate-500">{{ $row['mapping_reason'] }}</div>@endif</td>
                            <td class="px-3 py-2 text-xs text-slate-500">{{ $row['sumber_input'] ?? '—' }}@if ($row['source_row_number']) · baris {{ $row['source_row_number'] }}@endif<div>{{ $row['section_origin'] }}</div></td>
                        </tr>
                    @endforeach
                </x-admin.table>
            @else
                <x-admin.table min-width="min-w-[1200px]">
                    <x-slot:head>
                        <th class="px-3 py-3">ID pohon</th><th class="px-3 py-3">Penyulang</th><th class="px-3 py-3">ID tiang</th><th class="px-3 py-3">Section via tiang</th><th class="px-3 py-3">POSKO PIC</th>
                        <th class="px-3 py-3">Kualitas lokasi</th><th class="px-3 py-3">Kondisi SPS (mentah)</th><th class="px-3 py-3 text-right">Jarak saat ini</th><th class="px-3 py-3">jarak_aman / pertumbuhan (mentah)</th>
                        <th class="px-3 py-3">Periksa</th><th class="px-3 py-3">WO ROW</th><th class="px-3 py-3">Risiko</th>
                    </x-slot:head>
                    @foreach ($paginator->items() as $row)
                        <tr class="align-top">
                            <td class="px-3 py-2 font-mono text-xs">{{ $row['id_pohon'] }}</td><td class="px-3 py-2">{{ $row['penyulang'] ?? '—' }}</td>
                            <td class="px-3 py-2 font-mono text-xs">{{ $row['id_tiang'] }}</td><td class="px-3 py-2 text-xs">{{ $row['section_via_tiang'] ?? '—' }}</td><td class="px-3 py-2">{{ $row['posko_pic'] ?? '—' }}</td>
                            <td class="px-3 py-2"><x-admin.status-badge :tone="$classTone[$row['class']] ?? 'slate'">{{ $row['class'] }}</x-admin.status-badge></td>
                            <td class="px-3 py-2">{{ $row['kondisi_raw'] ?? '—' }}</td><td class="px-3 py-2 text-right">{{ $row['jarak_pohon_saat_ini_raw'] ?? '—' }}</td>
                            <td class="px-3 py-2 font-mono text-xs">{{ $row['jarak_aman_raw'] ?? '—' }} / {{ $row['pertumbuhan_raw'] ?? '—' }}</td>
                            <td class="px-3 py-2 text-xs">{{ $row['tanggal_periksa_raw'] ?? '—' }}</td><td class="px-3 py-2 text-xs">{{ $row['row_work'] ?? '—' }}</td>
                            <td class="px-3 py-2"><x-admin.status-badge tone="amber">{{ $row['risk'] }}</x-admin.status-badge></td>
                        </tr>
                    @endforeach
                </x-admin.table>
            @endif
            <x-admin.pagination :paginator="$paginator" label="baris" />
        </x-admin.panel>
    @endif
</div>
@endsection
