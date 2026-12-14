@extends('layouts.admin')

@section('title', 'Generator ROW Harian')

@section('content')
@php
    $labels = [
        'SUDAH_MEMILIKI_WO' => 'Temuan sudah punya WO',
        'PENYULANG_TIDAK_AKTIF' => 'Penyulang tidak aktif / tidak tersedia',
        'TARGET_TIDAK_VALID' => 'Target lokasi tidak valid',
        'TEMUAN_GANDA_SATU_TITIK' => 'Temuan ganda pada satu titik',
        'WO_ROW_AKTIF_DI_TITIK' => 'Masih ada WO ROW aktif pada titik tersebut',
        'BUTUH_JENIS_DAN_TIM_ROW' => 'Tim ROW + jenis kerja (RABAS/PANGKAS/TEBANG) belum dipilih Admin',
        'KUOTA_HARIAN_PENUH' => 'Melebihi slot 10 WO SYSTEM per tim',
    ];
@endphp
<div class="mx-auto max-w-7xl space-y-4 pb-10">
    <div class="pln-workspace-panel">
        <div class="pln-panel-title">PEKERJAAN / ROW / GENERATOR HARIAN</div>
        <div class="pln-panel-body">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h1 class="text-xl font-bold text-slate-900">Generator WO ROW · hari operasional {{ $date }}</h1>
                    <p class="mt-1 text-sm text-slate-600">Jadwal 08:15 WIB, maksimal 10 WO SYSTEM per tim ROW per hari. WO manual Admin di luar kuota. Halaman ini hanya pratinjau; tidak ada WO yang dibuat.</p>
                </div>
                <div class="flex gap-3 text-sm">
                    <a href="{{ route('admin.row.plan', ['work_date' => $date]) }}" class="font-semibold text-blue-700 underline">Perencanaan ROW</a>
                    <a href="{{ route('admin.inspeksi.candidates', ['team' => 'ROW']) }}" class="font-semibold text-blue-700 underline">Kolam kandidat ROW</a>
                </div>
            </div>
            <div class="mt-3 grid gap-2 text-xs sm:grid-cols-3" data-row-generator-flags>
                <div class="rounded-lg border p-3 {{ $report['generation_enabled'] ? 'border-emerald-200 bg-emerald-50' : 'border-slate-200 bg-slate-50' }}">Flag generator: <strong>{{ $report['generation_enabled'] ? 'AKTIF' : 'MATI (default)' }}</strong></div>
                <div class="rounded-lg border border-slate-200 bg-slate-50 p-3">Skema WP-05: <strong>{{ $report['schema_ready'] ? 'tersedia' : 'belum dipasang' }}</strong></div>
                <div class="rounded-lg border border-slate-200 bg-slate-50 p-3">Kesiapan waktu: <strong>{{ $readiness['status'] }}</strong>{{ $readiness['reason'] ? ' · '.$readiness['reason'] : '' }}</div>
            </div>
            @if ($blocked)
                <div class="mt-3 rounded-lg border border-amber-200 bg-amber-50 p-3 text-xs text-amber-900" data-row-generator-blocked>Generate ditolak: {{ $blocked }}</div>
            @endif
            <div class="mt-3 rounded-lg border border-slate-200 bg-slate-50 p-3 text-xs text-slate-700" data-row-vegetation-source>{{ $report['vegetation_source']['reason'] }} {{ $report['carry_over_policy'] }}</div>
        </div>
    </div>

    <div class="pln-workspace-panel">
        <div class="pln-panel-title">ALOKASI PER TIM ROW</div>
        <div class="overflow-x-auto">
            <table class="min-w-full text-sm">
                <thead class="bg-slate-50 text-left text-xs uppercase text-slate-500"><tr><th class="p-2">Tim</th><th class="p-2">SYSTEM hari ini / target</th><th class="p-2">Manual (di luar kuota)</th><th class="p-2">Rencana baru</th><th class="p-2">Kekurangan</th><th class="p-2">Status</th><th class="p-2">Kandidat</th></tr></thead>
                <tbody>
                    @forelse ($report['rows'] as $row)
                        <tr class="border-b align-top" data-row-team="{{ $row['team_code'] }}">
                            <td class="p-2 font-semibold">{{ $row['team_code'] }}</td>
                            <td class="p-2">{{ $row['system_existing'] }} / {{ $row['target'] }}</td>
                            <td class="p-2">{{ $row['manual'] }}</td>
                            <td class="p-2">{{ $row['new'] }}</td>
                            <td class="p-2">{{ $row['shortfall'] }}<div class="text-xs text-slate-500">{{ $row['shortfall_reason_label'] ?? '' }}</div></td>
                            <td class="p-2 text-xs">{{ $row['status'] === \App\Services\Row\RowDailyGenerator::TEAM_ALREADY_GENERATED ? 'Sudah digenerate (run #'.$row['generated_by_run_id'].')' : 'Pratinjau' }}</td>
                            <td class="p-2 text-xs">
                                @forelse ($row['planned'] as $candidate)
                                    <div>{{ $candidate['work_type'] }} · {{ $candidate['finding_code'] }} · {{ $candidate['target_label'] }}</div>
                                @empty
                                    —
                                @endforelse
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="p-4 text-center text-slate-500">Belum ada tim ROW aktif.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div class="pln-workspace-panel">
        <div class="pln-panel-title">KANDIDAT TERTAHAN ({{ count($report['held']) }})</div>
        <div class="pln-panel-body text-xs">
            @foreach ($report['held_by_reason'] as $reason => $count)
                <span class="mr-2 inline-block rounded border border-slate-200 bg-slate-50 px-2 py-1" data-held-reason="{{ $reason }}">{{ $labels[$reason] ?? $reason }}: <strong>{{ $count }}</strong></span>
            @endforeach
            @foreach (array_slice($report['held'], 0, 100) as $entry)
                <div class="border-b border-slate-100 py-1">{{ $entry['finding_code'] }} · {{ $labels[$entry['reason']] ?? $entry['reason'] }}</div>
            @endforeach
        </div>
    </div>

    <div class="pln-workspace-panel">
        <div class="pln-panel-title">RIWAYAT RUN GENERATOR ROW</div>
        <div class="overflow-x-auto">
            <table class="min-w-full text-sm">
                <thead class="bg-slate-50 text-left text-xs uppercase text-slate-500"><tr><th class="p-2">#</th><th class="p-2">Tanggal</th><th class="p-2">Mode</th><th class="p-2">Status</th><th class="p-2">Pemicu</th><th class="p-2">Pesan</th></tr></thead>
                <tbody>
                    @forelse ($runs as $run)
                        <tr class="border-b"><td class="p-2">{{ $run->id }}</td><td class="p-2">{{ $run->operational_date?->toDateString() }}</td><td class="p-2">{{ $run->mode }}</td><td class="p-2">{{ $run->statusLabel() }}</td><td class="p-2">{{ $run->trigger }}</td><td class="p-2 text-xs">{{ $run->message }}</td></tr>
                    @empty
                        <tr><td colspan="6" class="p-4 text-center text-slate-500">Belum ada run generator ROW.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
@endsection
