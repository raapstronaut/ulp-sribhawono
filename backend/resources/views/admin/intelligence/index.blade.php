@extends('layouts.admin')

@section('title', 'Intelligence Engine')

@php
    $badge = fn (string $s) => match ($s) {
        'MET', 'DESKRIPTIF', 'PREVIEW' => 'border-blue-200 bg-blue-50 text-blue-800',
        'NOT_MET', 'DATA_TIDAK_MEMADAI', 'TIDAK_TERSEDIA' => 'border-amber-200 bg-amber-50 text-amber-900',
        default => 'border-slate-200 bg-slate-50 text-slate-700',
    };
    $bandLabel = ['DI_ATAS_RATA_RATA' => 'Di atas rata-rata', 'SEKITAR_RATA_RATA' => 'Sekitar rata-rata', 'DI_BAWAH_RATA_RATA' => 'Di bawah rata-rata'];
    $statusLabel = ['MET' => 'Terpenuhi', 'NOT_MET' => 'Belum terpenuhi', 'UNDEFINED' => 'Belum didefinisikan', 'PREVIEW' => 'Pratinjau', 'DESKRIPTIF' => 'Deskriptif', 'DATA_TIDAK_MEMADAI' => 'Data tidak memadai', 'TIDAK_TERSEDIA' => 'Tidak tersedia', 'MANUAL' => 'Manual'];
@endphp

@section('content')
<div class="mx-auto max-w-7xl space-y-4 pb-10" data-intelligence>
    <div class="pln-workspace-panel">
        <div class="pln-panel-title">MONITORING / INTELLIGENCE ENGINE</div>
        <div class="pln-panel-body">
            <div class="flex flex-wrap items-center gap-2">
                <h1 class="text-xl font-bold text-slate-900">Intelligence Engine</h1>
                <span class="rounded border border-blue-200 bg-blue-50 px-2 py-0.5 text-xs font-semibold text-blue-800" data-intelligence-status="PREVIEW">PRATINJAU</span>
                <span class="rounded border border-amber-200 bg-amber-50 px-2 py-0.5 text-xs font-semibold text-amber-900" data-intelligence-operational="false">Belum operasional</span>
            </div>
            <p class="mt-1 text-sm text-slate-600">Ringkasan risiko gangguan per penyulang, rekomendasi prioritas, dan evaluasi pemeliharaan berbasis statistik sederhana yang dapat dijelaskan. Halaman ini hanya membaca data: tidak menerbitkan WO, tidak mengubah urutan generator, dan tidak melatih model. Prioritas akhir tetap ditentukan TL.</p>
            <div class="mt-3 flex flex-wrap gap-2 text-xs font-semibold">
                @foreach ($tabs as $key => $label)
                    <a href="{{ route('admin.intelligence.index', array_filter(['tab' => $key, 'from' => $from->toDateString(), 'to' => $to->toDateString(), 'penyulang_id' => $penyulang?->id])) }}" class="rounded-md border px-3 py-1.5 {{ $tab === $key ? 'border-blue-600 bg-blue-600 text-white' : 'border-slate-300 bg-white text-slate-700' }}">{{ $label }}</a>
                @endforeach
            </div>
            @if (in_array($tab, ['risiko', 'histori', 'prioritas', 'efektivitas'], true))
                <form method="GET" class="mt-3 flex flex-wrap items-end gap-2 text-xs" data-intelligence-filter>
                    <input type="hidden" name="tab" value="{{ $tab }}">
                    @if ($tab === 'risiko')
                        <label>Per tanggal<input type="date" name="to" value="{{ $to->toDateString() }}" class="mt-1 block rounded border-slate-300 text-xs"></label>
                    @elseif ($tab !== 'prioritas')
                        <label>Dari<input type="date" name="from" value="{{ $from->toDateString() }}" class="mt-1 block rounded border-slate-300 text-xs"></label>
                        <label>Sampai<input type="date" name="to" value="{{ $to->toDateString() }}" class="mt-1 block rounded border-slate-300 text-xs"></label>
                    @endif
                    <label>Penyulang
                        <select name="penyulang_id" class="mt-1 block rounded border-slate-300 text-xs">
                            <option value="">Semua penyulang</option>
                            @foreach ($penyulangs as $p)<option value="{{ $p->id }}" @selected($penyulang?->id === $p->id)>{{ $p->nama_penyulang }}</option>@endforeach
                        </select>
                    </label>
                    <button class="pln-btn pln-btn-primary">Terapkan</button>
                </form>
                <p class="mt-1 text-xs text-slate-500" data-filter-scope="{{ $tab }}">
                    @if ($tab === 'risiko') Jendela pengamatan tetap 365 hari sampai tanggal acuan; filter penyulang menampilkan satu baris, rata-rata tetap dihitung atas seluruh penyulang.
                    @elseif ($tab === 'prioritas') Pratinjau selalu untuk hari ini (generator memakai tanggal kerja); filter penyulang menyaring daftar per jalur.
                    @else Periode dan penyulang dipakai untuk seluruh angka di tab ini.
                    @endif
                </p>
            @endif
        </div>
    </div>

    @if ($tab === 'risiko')
        <div class="pln-workspace-panel" data-intelligence-tab="risiko">
            <div class="pln-panel-title">RISIKO RELATIF PER PENYULANG — per {{ $risk['as_of'] }}</div>
            <div class="pln-panel-body space-y-2 text-sm text-slate-700">
                <p>Jendela pengamatan {{ $risk['observation']['from'] }} s.d. {{ $risk['observation']['to'] }} ({{ $risk['observation']['events'] }} kejadian tervalidasi; data pertama {{ $risk['observation']['first_event'] ?? '—' }}). Rata-rata per penyulang: {{ $risk['mean_events'] }} kejadian.</p>
                <p class="rounded border border-amber-200 bg-amber-50 p-2 text-xs text-amber-900" data-probability-status="{{ $risk['probability']['status'] }}"><strong>Bukan probabilitas.</strong> {{ $risk['probability']['reason'] }}</p>
            </div>
            <table class="min-w-full divide-y divide-slate-200 text-sm">
                <thead class="bg-slate-50 text-left text-xs font-semibold uppercase text-slate-500"><tr><th class="px-3 py-2">#</th><th class="px-3 py-2">Penyulang</th><th class="px-3 py-2">Kejadian (frekuensi historis)</th><th class="px-3 py-2">90 hari</th><th class="px-3 py-2">Rata-rata per {{ $risk['horizon_days'] }} hari</th><th class="px-3 py-2">Indeks relatif</th><th class="px-3 py-2">Kategori</th><th class="px-3 py-2">Faktor</th></tr></thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse ($risk['rows'] as $r)
                        <tr data-risk-row="{{ $r['key'] }}">
                            <td class="px-3 py-2">{{ $r['rank'] }}</td><td class="px-3 py-2 font-semibold">{{ $r['name'] }}</td>
                            <td class="px-3 py-2">{{ $r['events'] }}</td><td class="px-3 py-2">{{ $r['recent'] }}</td>
                            <td class="px-3 py-2">{{ number_format($r['per_horizon'], 2, ',', '.') }}</td>
                            <td class="px-3 py-2 font-mono" data-relative-index>{{ number_format($r['relative_index'], 2, ',', '.') }}×</td>
                            <td class="px-3 py-2 text-xs">{{ $bandLabel[$r['band']] }}</td>
                            <td class="px-3 py-2 text-xs"><ul class="list-disc pl-4">@foreach ($r['factors'] as $f)<li>{{ $f }}</li>@endforeach</ul></td>
                        </tr>
                    @empty
                        <tr><td colspan="8" class="px-3 py-4 text-center text-slate-500">Tidak ada data penyulang.</td></tr>
                    @endforelse
                </tbody>
            </table>
            <details class="pln-panel-body text-xs text-slate-600" data-backtest="{{ $risk['backtest']['status'] }}">
                <summary class="cursor-pointer font-semibold">Detail teknis: uji mundur (backtest) — {{ $statusLabel[$risk['backtest']['status']] ?? $risk['backtest']['status'] }}</summary>
                <p class="mt-2">Peringkat dihitung dari data {{ $risk['backtest']['train']['from'] }} s.d. {{ $risk['backtest']['train']['to'] }} ({{ $risk['backtest']['train']['events'] }} kejadian), lalu dibandingkan dengan kejadian {{ $risk['backtest']['evaluation']['from'] }} s.d. {{ $risk['backtest']['evaluation']['to'] }} ({{ $risk['backtest']['evaluation']['events'] }} kejadian). Kejadian bertanggal sesudah cutoff di data peringkat: {{ $risk['backtest']['date_split_violation'] ? 'ADA (hasil tidak sah)' : 'tidak ada' }}.</p>
                <p data-backtest-retrospective>{{ $risk['backtest']['retrospective_note'] }}</p>
                @if ($risk['backtest']['status'] === 'DESKRIPTIF')
                    <p>Korelasi peringkat Spearman: {{ $risk['backtest']['spearman'] ?? '—' }}; irisan 5 teratas: {{ $risk['backtest']['top5_overlap'] }}/5. {{ $risk['backtest']['note'] }}</p>
                @else
                    <p>Kejadian pada periode evaluasi kurang dari {{ $risk['backtest']['min_eval_events'] }}; uji mundur tidak dilaporkan.</p>
                @endif
                <p>Versi: {{ $risk['version'] }}. Indeks relatif = (kejadian + 1) ÷ (rata-rata penyulang + 1). Model eksperimen (shadow) tidak dijalankan di halaman ini.</p>
            </details>
        </div>
    @elseif ($tab === 'histori')
        <div class="pln-workspace-panel" data-intelligence-tab="histori">
            <div class="pln-panel-title">HISTORI GANGGUAN {{ $from->toDateString() }} s.d. {{ $to->toDateString() }}{{ $penyulang ? ' — '.$penyulang->nama_penyulang : '' }}</div>
            <div class="pln-panel-body grid gap-2 text-sm sm:grid-cols-4" data-history-summary>
                <div class="rounded border border-slate-200 p-2"><div class="text-xs text-slate-500">Riwayat SPS</div><div class="text-lg font-bold">{{ $summary['legacy'] ?? '—' }}</div></div>
                <div class="rounded border border-slate-200 p-2"><div class="text-xs text-slate-500">Internal tervalidasi</div><div class="text-lg font-bold">{{ $summary['internal_validated'] }}</div><div class="text-xs text-slate-500">{{ $summary['validated_overlap_legacy'] }} sama dengan SPS</div></div>
                <div class="rounded border border-slate-200 p-2"><div class="text-xs text-slate-500">Internal belum tervalidasi</div><div class="text-lg font-bold">{{ $summary['internal_unvalidated'] }}</div><div class="text-xs text-slate-500">tidak dihitung</div></div>
                <div class="rounded border border-slate-200 p-2"><div class="text-xs text-slate-500">Gabungan tanpa hitung ganda</div><div class="text-lg font-bold">{{ $summary['combined_validated'] ?? '—' }}</div></div>
            </div>
            @foreach (['Per bulan' => $perMonth, 'Per penyebab' => $perCause, 'Per penyulang' => $perPenyulang] as $title => $rows)
                @continue($rows === [])
                <div class="pln-panel-body pb-0 text-xs font-semibold uppercase text-slate-500">{{ $title }}</div>
                <table class="min-w-full divide-y divide-slate-200 text-sm">
                    <thead class="bg-slate-50 text-left text-xs font-semibold uppercase text-slate-500"><tr><th class="px-3 py-2">Kelompok</th><th class="px-3 py-2">SPS</th><th class="px-3 py-2">Internal baru</th><th class="px-3 py-2">Internal = SPS</th><th class="px-3 py-2">Belum tervalidasi</th><th class="px-3 py-2">Gabungan</th></tr></thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach ($rows as $r)
                            <tr data-history-row><td class="px-3 py-2">{{ $r['key'] }}</td><td class="px-3 py-2">{{ $r['legacy'] }}</td><td class="px-3 py-2">{{ $r['internal_validated_new'] }}</td><td class="px-3 py-2">{{ $r['internal_validated_overlap'] }}</td><td class="px-3 py-2">{{ $r['internal_unvalidated'] }}</td><td class="px-3 py-2 font-semibold">{{ $r['combined'] }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            @endforeach
        </div>
    @elseif ($tab === 'prioritas')
        <div class="pln-workspace-panel" data-intelligence-tab="prioritas">
            <div class="pln-panel-title">REKOMENDASI PRIORITAS (PRATINJAU, SEBELUM PENUGASAN)</div>
            <div class="pln-panel-body text-sm text-slate-700">
                <p data-priority-issues-wo="false">Peringkat kandidat <strong>sebelum</strong> penugasan untuk shift {{ $priority['shift']['code'] }} hari operasional {{ $priority['shift']['operational_date'] }}. Halaman ini <strong>tidak menerbitkan WO</strong>; generator tetap mengikuti jadwal dan flag yang berlaku, dan TL tetap dapat menentukan prioritas manual.</p>
                @if ($priority['issued_priority_url'])<p class="mt-1">Prioritas WO yang <strong>sudah diterbitkan</strong>: <a class="text-blue-700 hover:underline" href="{{ $priority['issued_priority_url'] }}">Prioritas &amp; Distribusi WO</a>.</p>@else<p class="mt-1 text-xs text-slate-500">Prioritas WO yang sudah diterbitkan dipantau di menu Work Order (halaman Prioritas &amp; Distribusi WO belum diaktifkan).</p>@endif
            </div>
        </div>
        <div class="pln-workspace-panel" data-priority-lane="POSKO">
            <div class="pln-panel-title">POSKO — APKUK <span class="ml-2 rounded border px-1.5 text-xs {{ $badge($priority['posko']['status']) }}">{{ $statusLabel[$priority['posko']['status']] ?? $priority['posko']['status'] }}</span></div>
            @if ($priority['posko']['status'] === 'PREVIEW')
                <div class="pln-panel-body text-xs text-slate-600">{{ $priority['posko']['note'] }}
                    @if ($priority['posko']['held_by_reason'] !== [])<div class="mt-1">Tertahan: @foreach ($priority['posko']['held_by_reason'] as $reason => $n)<span class="mr-2 font-mono">{{ $reason }} {{ $n }}</span>@endforeach</div>@endif
                </div>
                <table class="min-w-full divide-y divide-slate-200 text-sm">
                    <thead class="bg-slate-50 text-left text-xs font-semibold uppercase text-slate-500"><tr><th class="px-3 py-2">POSKO</th><th class="px-3 py-2">#</th><th class="px-3 py-2">Sumber</th><th class="px-3 py-2">Tiang</th><th class="px-3 py-2">Penyulang / Section</th><th class="px-3 py-2">Kebutuhan</th><th class="px-3 py-2">Alasan</th><th class="px-3 py-2">Konteks risiko penyulang</th></tr></thead>
                    <tbody class="divide-y divide-slate-100">
                        @forelse ($priority['posko']['items'] as $i)
                            <tr data-priority-item><td class="px-3 py-2">{{ $i['posko'] }}</td><td class="px-3 py-2">{{ $i['rank'] }}</td><td class="px-3 py-2 text-xs">{{ $i['source'] }}</td><td class="px-3 py-2 font-mono text-xs">{{ $i['no_tiang'] }}</td><td class="px-3 py-2 text-xs">{{ $i['penyulang'] }} / {{ $i['section'] ?? '—' }}</td><td class="px-3 py-2">{{ $i['quantity'] ?? '—' }}</td><td class="px-3 py-2 text-xs">{{ implode(', ', $i['reasons']) }}</td><td class="px-3 py-2 text-xs">{{ $i['feeder_context'] ? number_format($i['feeder_context']['relative_index'], 2, ',', '.').'× ('.$bandLabel[$i['feeder_context']['band']].')' : '—' }}</td></tr>
                        @empty
                            <tr><td colspan="8" class="px-3 py-4 text-center text-slate-500">Tidak ada kandidat yang layak untuk shift ini.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            @else
                <div class="pln-panel-body text-xs text-amber-900">{{ $priority['posko']['reason'] }}</div>
            @endif
        </div>
        <div class="pln-workspace-panel" data-priority-lane="INSPEKSI">
            <div class="pln-panel-title">INSPEKSI — AREA YANG DISARANKAN</div>
            <div class="pln-panel-body text-xs text-slate-600">{{ $priority['inspeksi']['note'] }}</div>
            <table class="min-w-full divide-y divide-slate-200 text-sm">
                <thead class="bg-slate-50 text-left text-xs font-semibold uppercase text-slate-500"><tr><th class="px-3 py-2">#</th><th class="px-3 py-2">Penyulang</th><th class="px-3 py-2">Indeks relatif</th><th class="px-3 py-2">Inspeksi 90 hari</th><th class="px-3 py-2">Terakhir</th><th class="px-3 py-2">Alasan</th></tr></thead>
                <tbody class="divide-y divide-slate-100">
                    @foreach (array_slice($priority['inspeksi']['items'], 0, 10) as $i)
                        <tr data-inspection-suggestion><td class="px-3 py-2">{{ $i['rank'] }}</td><td class="px-3 py-2 font-semibold">{{ $i['penyulang'] }}</td><td class="px-3 py-2 font-mono">{{ number_format($i['relative_index'], 2, ',', '.') }}×</td><td class="px-3 py-2">{{ $i['inspections_90d'] }}</td><td class="px-3 py-2">{{ $i['last_inspection'] ?? '—' }}</td><td class="px-3 py-2 text-xs">{{ implode(' ', $i['reasons']) }}</td></tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <div class="pln-workspace-panel" data-priority-lane="ROW">
            <div class="pln-panel-title">ROW — TEMUAN INSPEKSI TERVALIDASI <span class="ml-2 rounded border px-1.5 text-xs {{ $badge($priority['row']['status']) }}">{{ $statusLabel[$priority['row']['status']] ?? $priority['row']['status'] }}</span></div>
            <div class="pln-panel-body text-xs text-slate-600">
                @if ($priority['row']['status'] === 'PREVIEW')
                    @if ($penyulang)<div class="mb-1 text-amber-900" data-row-filter-not-applied>Ringkasan per tim ROW; filter penyulang tidak berlaku untuk jalur ini.</div>@endif
                    {{ $priority['row']['approved_findings'] }} temuan ROW tervalidasi.
                    @foreach ($priority['row']['teams'] as $t)<div>{{ $t['team'] }}: {{ $t['new'] }} direncanakan, kekurangan {{ $t['shortfall'] }}.</div>@endforeach
                    @if ($priority['row']['vegetation_source'])<div class="mt-1 text-amber-900" data-row-vegetation-source="{{ $priority['row']['vegetation_source']['status'] }}">Data vegetasi SPS: {{ $priority['row']['vegetation_source']['reason'] }}</div>@endif
                @else
                    {{ $priority['row']['reason'] }}
                @endif
            </div>
        </div>
        <div class="pln-workspace-panel" data-priority-lane="HARSUS">
            <div class="pln-panel-title">HARSUS</div>
            <div class="pln-panel-body text-xs text-slate-600">{{ $priority['harsus']['note'] }}</div>
        </div>
    @elseif ($tab === 'efektivitas')
        <div class="pln-workspace-panel" data-intelligence-tab="efektivitas" data-effectiveness-status="{{ $effectiveness['status'] }}">
            <div class="pln-panel-title">EVALUASI PEMELIHARAAN {{ $effectiveness['period']['from'] }} s.d. {{ $effectiveness['period']['to'] }} <span class="ml-2 rounded border px-1.5 text-xs {{ $badge($effectiveness['status']) }}">{{ $statusLabel[$effectiveness['status']] }}</span></div>
            <div class="pln-panel-body space-y-2 text-sm text-slate-700">
                @if ($effectiveness['reason'])<p class="rounded border border-amber-200 bg-amber-50 p-2 text-amber-900" data-effectiveness-insufficient>{{ $effectiveness['reason'] }}</p>@endif
                <div class="grid gap-2 sm:grid-cols-4">
                    <div class="rounded border border-slate-200 p-2"><div class="text-xs text-slate-500">WO selesai fisik</div><div class="text-lg font-bold" data-effectiveness-completed>{{ $effectiveness['completed'] }}</div></div>
                    <div class="rounded border border-slate-200 p-2"><div class="text-xs text-slate-500">Selesai-diteruskan (tidak dihitung)</div><div class="text-lg font-bold">{{ $effectiveness['exclusions']['selesai_diteruskan'] }}</div></div>
                    <div class="rounded border border-slate-200 p-2"><div class="text-xs text-slate-500">Dibatalkan (tidak dihitung)</div><div class="text-lg font-bold">{{ $effectiveness['exclusions']['dibatalkan'] }}</div></div>
                    <div class="rounded border border-slate-200 p-2"><div class="text-xs text-slate-500">WO uji dikeluarkan</div><div class="text-lg font-bold">{{ $effectiveness['exclusions']['uji_integrasi'] }}</div></div>
                </div>
                @if ($effectiveness['by_type'] !== [])<p class="text-xs">Per jenis: @foreach ($effectiveness['by_type'] as $type => $n)<span class="mr-2">{{ $type }} {{ $n }}</span>@endforeach</p>@endif
            </div>
            @if ($effectiveness['groups'] !== [])
                <table class="min-w-full divide-y divide-slate-200 text-sm">
                    <thead class="bg-slate-50 text-left text-xs font-semibold uppercase text-slate-500"><tr><th class="px-3 py-2">Penyulang</th><th class="px-3 py-2">WO selesai</th><th class="px-3 py-2">Section</th><th class="px-3 py-2">Selesai pertama</th><th class="px-3 py-2">Gangguan {{ $effectiveness['window_days'] }} hari sebelum</th><th class="px-3 py-2">Gangguan {{ $effectiveness['window_days'] }} hari sesudah</th></tr></thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach ($effectiveness['groups'] as $g)
                            <tr data-effectiveness-group><td class="px-3 py-2 font-semibold">{{ $g['penyulang'] }}</td><td class="px-3 py-2">{{ $g['completed'] }}</td><td class="px-3 py-2 text-xs">{{ implode(', ', $g['sections']) ?: '—' }}</td><td class="px-3 py-2">{{ $g['first_completed'] }}</td><td class="px-3 py-2">{{ $g['before'] }}</td><td class="px-3 py-2">{{ $g['mature'] ? $g['after'] : 'Belum matang' }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
            <div class="pln-panel-body text-xs text-slate-500">{{ $effectiveness['caveat'] }} Ambang minimum ({{ $effectiveness['thresholds']['min_completed'] }} WO, {{ $effectiveness['thresholds']['min_mature_groups'] }} penyulang matang) adalah usulan development, bukan standar PLN.</div>
        </div>
    @elseif ($tab === 'kesiapan')
        <div class="pln-workspace-panel" data-intelligence-tab="kesiapan">
            <div class="pln-panel-title">KESIAPAN &amp; KUALITAS DATA</div>
            <div class="pln-panel-body grid gap-3 text-sm text-slate-700 md:grid-cols-2">
                <div data-readiness-history>
                    <div class="font-semibold">Riwayat gangguan (SPS)</div>
                    <ul class="mt-1 list-disc pl-5 text-xs">
                        <li>{{ $readiness['history']['events'] }} kejadian, {{ $readiness['history']['first'] ?? '—' }} s.d. {{ $readiness['history']['last'] ?? '—' }} ({{ $readiness['history']['months'] }} bulan).</li>
                        <li>{{ $readiness['history']['feeders'] }} penyulang tercatat.</li>
                        <li>Penyebab diketahui {{ $readiness['history']['cause_known'] }}, tanpa penyebab <span data-cause-unknown>{{ $readiness['history']['cause_unknown'] }}</span> (tidak ditebak).</li>
                        <li>Koordinat: {{ $readiness['history']['coordinates_note'] }}</li>
                    </ul>
                </div>
                <div data-readiness-internal>
                    <div class="font-semibold">Laporan gangguan internal</div>
                    @if ($readiness['internal']['schema_ready'])
                        <ul class="mt-1 list-disc pl-5 text-xs">
                            <li>{{ $readiness['internal']['total'] }} laporan; {{ $readiness['internal']['validated'] }} tervalidasi TL (hanya ini yang dipakai sebagai data).</li>
                            <li>{{ $readiness['internal']['valid_coordinates'] }} dengan koordinat sah.</li>
                        </ul>
                    @else
                        <p class="text-xs">Skema laporan internal belum dipasang.</p>
                    @endif
                </div>
                <div data-readiness-vegetation>
                    <div class="font-semibold">Vegetasi</div>
                    <ul class="mt-1 list-disc pl-5 text-xs">
                        <li>{{ $readiness['vegetation']['source_rows'] }} baris SPS; UNKNOWN/kosong {{ $readiness['vegetation']['unknown_or_empty'] }}; {{ $readiness['vegetation']['observations'] }} observasi internal.</li>
                        <li>{{ $readiness['vegetation']['note'] }}</li>
                    </ul>
                </div>
                <div data-readiness-ml>
                    <div class="font-semibold">Gerbang validasi ML ({{ $readiness['gate']['version'] }})</div>
                    <ul class="mt-1 list-disc pl-5 text-xs">
                        <li>Siap training: <strong>{{ $readiness['gate']['training_ready'] ? 'Ya' : 'Tidak' }}</strong>; point-in-time sah: <strong>{{ $readiness['gate']['point_in_time_valid'] ? 'Ya' : 'Tidak' }}</strong>; disetujui operasional: <strong data-gate-operational="{{ $readiness['gate']['operational_approved'] ? 'true' : 'false' }}">{{ $readiness['gate']['operational_approved'] ? 'Ya' : 'Tidak' }}</strong>.</li>
                        <li data-pit-captures="{{ $readiness['pit']['captures'] ?? 0 }}">Snapshot point-in-time terverifikasi: {{ $readiness['pit']['captures'] ?? 0 }} @if (! empty($readiness['pit']['first'])) ({{ $readiness['pit']['first'] }} s.d. {{ $readiness['pit']['last'] }}) @endif @if (($readiness['pit']['unverified_folders'] ?? 0) > 0) ; {{ $readiness['pit']['unverified_folders'] }} folder gagal verifikasi tidak dihitung @endif . Jumlah capture belum membuktikan riwayat point-in-time yang cukup.</li>
                        <li>Model eksperimen tersimpan: {{ $readiness['shadow_models'] }} (riset saja).</li>
                        <li data-gate-completed="{{ $readiness['work']['completed_total'] ?? 0 }}">WO selesai fisik (status SELESAI, bukan WO uji): {{ $readiness['work']['completed_total'] ?? 0 }}. Tidak dihitung: selesai-diteruskan {{ $readiness['work']['forwarded_excluded'] ?? 0 }}, WO uji selesai {{ $readiness['work']['test_excluded'] ?? 0 }}, dibatalkan {{ $readiness['work']['cancelled_excluded'] ?? 0 }}.</li>
                    </ul>
                </div>
            </div>
            <div class="pln-panel-body grid gap-3 text-xs md:grid-cols-2">
                <div data-blockers="training"><div class="font-semibold text-slate-800">Penghambat training model</div><ul class="mt-1 list-disc pl-5">@foreach ($readiness['blockers']['training'] as $b)<li>{{ $b }}</li>@endforeach</ul></div>
                <div data-blockers="operational"><div class="font-semibold text-slate-800">Penghambat pemakaian operasional</div><ul class="mt-1 list-disc pl-5">@foreach ($readiness['blockers']['operational'] as $b)<li>{{ $b }}</li>@endforeach</ul></div>
            </div>
            <details class="pln-panel-body text-xs text-slate-600">
                <summary class="cursor-pointer font-semibold">Detail teknis kriteria gerbang</summary>
                <table class="mt-2 min-w-full text-xs">
                    @foreach ($readiness['criteria'] as $c)
                        <tr data-gate-criterion="{{ $c['key'] }}"><td class="py-1 pr-2">{{ $c['label'] }}</td><td class="py-1 pr-2"><span class="rounded border px-1 {{ $badge($c['status']) }}">{{ $statusLabel[$c['status']] ?? $c['status'] }}</span></td><td class="py-1 text-slate-500">{{ $c['note'] }}</td></tr>
                    @endforeach
                </table>
            </details>
        </div>
    @else
        <div class="pln-workspace-panel" data-intelligence-tab="penjelasan">
            <div class="pln-panel-title">PENJELASAN METODE</div>
            <div class="pln-panel-body space-y-2 text-sm text-slate-700">
                <p><strong>Frekuensi historis</strong>: jumlah gangguan tervalidasi per penyulang dalam 365 hari terakhir (riwayat SPS + laporan internal yang disetujui TL, tanpa hitung ganda). Laporan yang belum divalidasi tidak dipakai.</p>
                <p><strong>Indeks risiko relatif</strong>: (kejadian + 1) ÷ (rata-rata penyulang + 1). Nilai 1,0 berarti setara rata-rata ULP; 2,0 berarti sekitar dua kali rata-rata. Ini peringkat, <strong>bukan peluang</strong>.</p>
                <p><strong>Rata-rata per {{ $method['horizon'] }} hari</strong>: laju historis dikali horizon. Ini ekspektasi bila pola lalu berlanjut, bukan ramalan.</p>
                <p><strong>Probabilitas terkalibrasi</strong>: belum tersedia. Membutuhkan kriteria lulus (ML-0), riwayat point-in-time, dan validasi yang belum disahkan.</p>
                <p><strong>Model eksperimen</strong>: hanya riset (shadow). Tidak dipakai untuk menerbitkan WO atau mengubah urutan generator.</p>
                <p><strong>Rekomendasi prioritas</strong>: memakai pratinjau generator yang berlaku (kuota, pemetaan Section, WO aktif, reschedule, kewenangan POSKO). Indeks penyulang hanya konteks. TL tetap dapat menentukan prioritas manual.</p>
                <p><strong>Evaluasi pemeliharaan</strong>: membandingkan jumlah gangguan sebelum dan sesudah WO selesai fisik pada penyulang yang sama. Deskriptif saja; tidak membuktikan sebab-akibat. WO uji, dibatalkan, dan selesai-diteruskan tidak dihitung.</p>
            </div>
        </div>
    @endif
</div>
@endsection
