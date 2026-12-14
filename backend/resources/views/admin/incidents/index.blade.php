@extends('layouts.admin')

@section('title', 'Laporan Gangguan')

@section('content')
@php
    $num = fn ($n) => $n === null ? '—' : number_format($n, 0, ',', '.');
    $tabs = ['semua' => 'Semua internal', 'berlangsung' => 'Sedang berlangsung', 'pulih' => 'Sudah pulih', 'antrean' => 'Antrean validasi TL', 'sps' => 'Riwayat SPS (legacy)'];
    $tone = ['MENUNGGU' => 'bg-amber-100 text-amber-800', 'PERLU_KOREKSI' => 'bg-orange-100 text-orange-800', 'DISETUJUI' => 'bg-emerald-100 text-emerald-800', 'DITOLAK' => 'bg-red-100 text-red-800'];
@endphp
<div class="mx-auto max-w-7xl space-y-4 pb-10">
    <div class="pln-workspace-panel">
        <div class="pln-panel-title">OPERASI / LAPORAN GANGGUAN</div>
        <div class="pln-panel-body">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h1 class="text-xl font-bold text-slate-900">Laporan Gangguan</h1>
                    <p class="mt-1 text-sm text-slate-600">Laporan internal POSKO (tanpa SPS/AppSheet) dan riwayat gangguan SPS, dipisah dengan jelas. Status pemulihan terpisah dari status validasi TL.</p>
                </div>
                <div class="flex gap-2">
                    @if ($ready && $enabled)
                        <a class="pln-btn pln-btn-primary" href="{{ route('admin.incidents.create') }}">Entri cadangan TL</a>
                    @endif
                    <a class="pln-btn" href="{{ route('admin.incidents.export', request()->query()) }}" data-incident-export>Ekspor CSV (sesuai filter)</a>
                </div>
            </div>
            @unless ($enabled)
                <div class="mt-3 rounded-lg border border-slate-200 bg-slate-50 p-3 text-xs text-slate-700" data-incident-disabled>Pembuatan laporan baru belum diaktifkan (<code>INCIDENT_REPORTING_ENABLED=false</code>). Riwayat tetap dapat dibaca.</div>
            @endunless
            @unless ($ready)
                <div class="mt-3 rounded-lg border border-amber-200 bg-amber-50 p-3 text-xs text-amber-900" data-wp06-schema-missing>Skema laporan gangguan internal (WP-06) belum dipasang pada database ini. Hanya riwayat SPS yang ditampilkan.</div>
            @endunless
        </div>
    </div>

    <div class="grid grid-cols-2 gap-3 md:grid-cols-6" data-incident-summary>
        <div class="rounded-lg border border-slate-200 bg-white p-3"><div class="text-[10px] font-bold uppercase text-slate-500">Riwayat SPS</div><div class="mt-1 text-xl font-bold text-slate-800" data-summary-legacy>{{ $num($summary['legacy']) }}</div></div>
        <div class="rounded-lg border border-slate-200 bg-white p-3"><div class="text-[10px] font-bold uppercase text-slate-500">Internal belum tervalidasi</div><div class="mt-1 text-xl font-bold text-amber-700" data-summary-unvalidated>{{ $num($summary['internal_unvalidated']) }}</div></div>
        <div class="rounded-lg border border-slate-200 bg-white p-3"><div class="text-[10px] font-bold uppercase text-slate-500">Internal tervalidasi</div><div class="mt-1 text-xl font-bold text-emerald-700" data-summary-validated>{{ $num($summary['internal_validated']) }}</div></div>
        <div class="rounded-lg border border-slate-200 bg-white p-3"><div class="text-[10px] font-bold uppercase text-slate-500">Tumpang tindih SPS</div><div class="mt-1 text-xl font-bold text-slate-700">{{ $num($summary['validated_overlap_legacy']) }}</div></div>
        <div class="rounded-lg border border-blue-200 bg-blue-50 p-3"><div class="text-[10px] font-bold uppercase text-blue-700">Gabungan tervalidasi</div><div class="mt-1 text-xl font-bold text-blue-800" data-summary-combined>{{ $num($summary['combined_validated']) }}</div></div>
        <div class="rounded-lg border border-slate-200 bg-white p-3"><div class="text-[10px] font-bold uppercase text-slate-500">Sedang berlangsung</div><div class="mt-1 text-xl font-bold text-red-700">{{ $num($summary['internal_ongoing']) }}</div></div>
    </div>
    <p class="text-xs text-slate-500">Gabungan = riwayat SPS + internal tervalidasi − internal yang sudah terwakili di SPS (ditautkan TL atau nomor APKT sama). Internal belum tervalidasi tidak dihitung. {{ $summary['posko_filter_note'] }}</p>

    <form method="GET" action="{{ route('admin.incidents.index') }}" class="pln-workspace-panel">
        <div class="pln-panel-title">FILTER</div>
        <div class="pln-panel-body flex flex-wrap items-end gap-3">
            <input type="hidden" name="view" value="{{ $view }}">
            <label class="block text-xs font-semibold text-slate-700">Dari (WIB)<input type="date" name="from" value="{{ $filters['from'] }}" class="mt-1 block pln-field"></label>
            <label class="block text-xs font-semibold text-slate-700">Sampai (WIB)<input type="date" name="to" value="{{ $filters['to'] }}" class="mt-1 block pln-field"></label>
            <label class="block text-xs font-semibold text-slate-700">Penyulang
                <select name="penyulang_id" class="mt-1 block pln-field"><option value="">Semua</option>@foreach ($penyulangOptions as $id => $name)<option value="{{ $id }}" @selected($filters['penyulang_id'] === $id)>{{ $name }}</option>@endforeach</select>
            </label>
            <label class="block text-xs font-semibold text-slate-700">POSKO
                <select name="posko_id" class="mt-1 block pln-field"><option value="">Semua</option>@foreach ($poskoOptions as $id => $name)<option value="{{ $id }}" @selected($filters['posko_id'] === $id)>{{ $name }}</option>@endforeach</select>
            </label>
            <label class="block text-xs font-semibold text-slate-700">Penyebab
                <select name="cause" class="mt-1 block pln-field"><option value="">Semua</option><option value="__NONE__" @selected($filters['cause'] === '__NONE__')>Belum diketahui</option>@foreach ($causeOptions as $code => $label)<option value="{{ $code }}" @selected($filters['cause'] === $code)>{{ $label }}</option>@endforeach</select>
            </label>
            <label class="block text-xs font-semibold text-slate-700">Sumber
                <select name="source" class="mt-1 block pln-field"><option value="">Semua</option><option value="INTERNAL" @selected($filters['source'] === 'INTERNAL')>Internal</option><option value="LEGACY_SPS" @selected($filters['source'] === 'LEGACY_SPS')>Riwayat SPS</option></select>
            </label>
            <label class="block text-xs font-semibold text-slate-700">Status validasi
                <select name="validation_status" class="mt-1 block pln-field"><option value="">Semua</option>@foreach (\App\Models\IncidentReport::VALIDATION_LABELS as $code => $label)<option value="{{ $code }}" @selected($filters['validation_status'] === $code)>{{ $label }}</option>@endforeach</select>
            </label>
        </div>
        <div class="pln-action-row">
            <button class="pln-btn pln-btn-primary" type="submit">Terapkan</button>
            <a class="pln-btn" href="{{ route('admin.incidents.index') }}">Reset</a>
        </div>
    </form>

    <div class="flex flex-wrap gap-2 text-xs font-semibold">
        @foreach ($tabs as $key => $label)
            <a href="{{ route('admin.incidents.index', array_merge(request()->query(), ['view' => $key, 'page' => null])) }}" class="rounded-md border px-3 py-1.5 {{ $view === $key ? 'border-blue-600 bg-blue-600 text-white' : 'border-slate-300 bg-white text-slate-700' }}">{{ $label }}</a>
        @endforeach
    </div>

    @if ($legacy !== null)
        <div class="pln-workspace-panel" data-incident-legacy>
            <div class="pln-panel-title">RIWAYAT GANGGUAN SPS — LEGACY, HANYA BACA ({{ $num($legacy->total()) }})</div>
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-slate-200 text-sm">
                    <thead class="bg-slate-50 text-left text-xs font-semibold uppercase text-slate-500"><tr><th class="px-4 py-2">ID SPS/APKT</th><th class="px-4 py-2">Tanggal</th><th class="px-4 py-2">Penyulang</th><th class="px-4 py-2">Lepas–Masuk</th><th class="px-4 py-2">Penyebab</th><th class="px-4 py-2">No. tiang</th></tr></thead>
                    <tbody class="divide-y divide-slate-100">
                        @forelse ($legacy as $g)
                            <tr><td class="px-4 py-2 font-mono text-xs">{{ $g->id_gangguan }} <span class="ml-1 rounded bg-slate-200 px-1.5 text-[10px] font-bold text-slate-700">SPS</span></td><td class="px-4 py-2">{{ $g->tanggal_kejadian ? \Carbon\Carbon::parse($g->tanggal_kejadian)->format('d/m/Y') : '—' }}</td><td class="px-4 py-2">{{ $g->penyulang ?? '—' }}</td><td class="px-4 py-2 text-xs">{{ $g->lepas ?? '—' }} – {{ $g->masuk ?? '—' }}</td><td class="px-4 py-2">{{ $g->penyebab ?? 'Tidak tercatat' }}</td><td class="px-4 py-2">{{ $g->no_tiang ?? '—' }}</td></tr>
                        @empty
                            <tr><td colspan="6" class="px-4 py-6 text-center text-slate-500">Tidak ada riwayat SPS pada filter ini.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div class="p-3">{{ $legacy->links() }}</div>
        </div>
    @elseif ($internal !== null)
        @if ($mapPoints !== [])
            @php
                $lats = array_column($mapPoints, 'lat'); $lngs = array_column($mapPoints, 'lng');
                $minLat = min($lats); $maxLat = max($lats); $minLng = min($lngs); $maxLng = max($lngs);
                $spanLat = max($maxLat - $minLat, 0.001); $spanLng = max($maxLng - $minLng, 0.001);
            @endphp
            <div class="pln-workspace-panel" data-incident-map>
                <div class="pln-panel-title">SEBARAN KOORDINAT ({{ count($mapPoints) }} titik, tanpa peta dasar)</div>
                <div class="pln-panel-body">
                    <svg viewBox="0 0 400 220" class="h-56 w-full rounded border border-slate-200 bg-slate-50" role="img" aria-label="Sebaran koordinat laporan gangguan">
                        @foreach ($mapPoints as $p)
                            <a href="{{ $p['url'] }}"><circle cx="{{ 10 + ($p['lng'] - $minLng) / $spanLng * 380 }}" cy="{{ 210 - ($p['lat'] - $minLat) / $spanLat * 200 }}" r="5" class="{{ $p['recovery'] === 'BELUM_PULIH' ? 'fill-red-500' : 'fill-emerald-500' }}"><title>{{ $p['code'] }}</title></circle></a>
                        @endforeach
                    </svg>
                    <p class="mt-1 text-xs text-slate-500">Merah = belum pulih, hijau = pulih. Lintang {{ number_format($minLat, 4) }}…{{ number_format($maxLat, 4) }}, bujur {{ number_format($minLng, 4) }}…{{ number_format($maxLng, 4) }}. Peta dasar dapat dilihat di Peta Jaringan.</p>
                </div>
            </div>
        @endif
        <div class="pln-workspace-panel" data-incident-internal>
            <div class="pln-panel-title">LAPORAN INTERNAL ({{ $num($internal->total()) }})</div>
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-slate-200 text-sm">
                    <thead class="bg-slate-50 text-left text-xs font-semibold uppercase text-slate-500"><tr><th class="px-4 py-2">Kode</th><th class="px-4 py-2">POSKO</th><th class="px-4 py-2">Penyulang</th><th class="px-4 py-2">Kejadian</th><th class="px-4 py-2">Pulih</th><th class="px-4 py-2">Durasi</th><th class="px-4 py-2">Pemulihan</th><th class="px-4 py-2">Validasi TL</th></tr></thead>
                    <tbody class="divide-y divide-slate-100">
                        @forelse ($internal as $r)
                            <tr data-incident-row="{{ $r->id }}">
                                <td class="px-4 py-2"><a class="font-semibold text-blue-700 hover:underline" href="{{ route('admin.incidents.show', $r) }}">{{ $r->code }}</a> <span class="ml-1 rounded bg-blue-100 px-1.5 text-[10px] font-bold text-blue-800">INTERNAL</span></td>
                                <td class="px-4 py-2">{{ $r->posko?->nama_posko ?? '—' }}</td>
                                <td class="px-4 py-2">{{ $r->penyulang?->nama_penyulang ?? '—' }}</td>
                                <td class="px-4 py-2 text-xs">{{ \App\Models\IncidentReport::wib($r->occurred_at) }}</td>
                                <td class="px-4 py-2 text-xs">{{ \App\Models\IncidentReport::wib($r->recovered_at) ?? '—' }}</td>
                                <td class="px-4 py-2 text-xs">{{ $r->durationLabel() ?? '—' }}</td>
                                <td class="px-4 py-2 text-xs">{{ $r->recoveryLabel() }}</td>
                                <td class="px-4 py-2"><span class="rounded px-2 py-0.5 text-xs font-semibold {{ $tone[$r->validation_status] ?? '' }}">{{ $r->validationLabel() }}</span></td>
                            </tr>
                        @empty
                            <tr><td colspan="8" class="px-4 py-6 text-center text-slate-500">Belum ada laporan internal pada filter ini.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div class="p-3">{{ $internal->links() }}</div>
        </div>
    @endif
</div>
@endsection
