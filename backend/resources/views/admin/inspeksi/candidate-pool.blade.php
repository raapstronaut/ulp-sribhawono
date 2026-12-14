@extends('layouts.admin')

@section('title', 'Kolam Kandidat INSPEKSI')

@php
    use App\Services\Inspection\InspectionCandidatePool;
    $tones = [
        'MENUNGGU_VALIDASI' => 'amber', 'PERLU_KOREKSI' => 'amber', 'DITOLAK' => 'red', 'DISETUJUI' => 'blue',
        'KANDIDAT_TERSEDIA' => 'emerald', 'SUDAH_DITUGASKAN' => 'blue', 'SUDAH_DITANGANI' => 'slate', 'TERTAHAN' => 'amber',
    ];
@endphp

@section('content')
<div class="mx-auto max-w-7xl space-y-4 pb-10">
    <div class="pln-workspace-panel">
        <div class="pln-panel-title">PEKERJAAN / INSPEKSI / KOLAM KANDIDAT</div>
        <div class="pln-panel-body">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h1 class="text-xl font-bold text-slate-900">Kolam Kandidat dari Temuan INSPEKSI</h1>
                    <p class="mt-1 text-sm text-slate-600">Status setiap temuan internal dari validasi TL Teknik sampai pekerjaan selesai. Tidak membaca SPS.</p>
                </div>
                <div class="flex gap-3 text-sm">
                    <a href="{{ route('admin.inspeksi.queue') }}" class="font-semibold text-blue-700 underline">Antrean ACC</a>
                    <a href="{{ route('admin.inspeksi.index') }}" class="font-semibold text-blue-700 underline">INSPEKSI</a>
                </div>
            </div>
            <div class="mt-3 rounded-lg border border-blue-200 bg-blue-50 p-3 text-xs leading-5 text-blue-950" data-wp05-pool-note>
                Temuan rutin yang <strong>kandidat tersedia</strong> dinilai generator: POSKO per shift (pemetaan Section–Posko, kuota 6, konflik tiang aktif) dan ROW harian (tim + jenis kerja dari Admin, kuota 10/tim). Temuan mendesak tetap dapat diterbitkan manual dari detail inspeksi. Urutan kandidat adalah aturan baseline, bukan ranking ML tervalidasi.
            </div>
        </div>
    </div>

    <div class="grid gap-2 sm:grid-cols-4 lg:grid-cols-8">
        @foreach (InspectionCandidatePool::STATE_LABELS as $code => $label)
            <a href="{{ route('admin.inspeksi.candidates', array_filter(['state' => $code, 'team' => $team])) }}" class="rounded-lg border {{ $state === $code ? 'border-blue-500' : 'border-slate-200' }} bg-white p-3" data-pool-count="{{ $code }}">
                <div class="text-[10px] font-bold uppercase text-slate-500">{{ $label }}</div>
                <div class="mt-1 text-xl font-bold text-slate-900">{{ $counts[$code] }}</div>
            </a>
        @endforeach
    </div>

    <form method="GET" action="{{ route('admin.inspeksi.candidates') }}" class="pln-workspace-panel">
        <div class="pln-panel-title">FILTER</div>
        <div class="pln-panel-body flex flex-wrap items-end gap-3">
            <label class="block text-xs font-semibold text-slate-700">Tim tujuan
                <select name="team" class="mt-1 block min-w-44 pln-field">
                    <option value="">Semua</option>
                    @foreach (['POSKO', 'ROW', 'HARSUS'] as $item)
                        <option value="{{ $item }}" @selected($team === $item)>{{ $item }}</option>
                    @endforeach
                </select>
            </label>
            <label class="block text-xs font-semibold text-slate-700">Status kolam
                <select name="state" class="mt-1 block min-w-52 pln-field">
                    <option value="">Semua</option>
                    @foreach (InspectionCandidatePool::STATE_LABELS as $code => $label)
                        <option value="{{ $code }}" @selected($state === $code)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
        </div>
        <div class="pln-action-row">
            <button class="pln-btn pln-btn-primary" type="submit">Search</button>
            <a class="pln-btn" href="{{ route('admin.inspeksi.candidates') }}">Reset</a>
        </div>
    </form>

    <div class="pln-workspace-panel">
        <div class="pln-panel-title">TEMUAN ({{ number_format($items->total(), 0, ',', '.') }})</div>
        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-slate-200 text-sm">
                <thead class="bg-slate-50 text-left text-xs font-semibold uppercase text-slate-500">
                    <tr>
                        <th class="px-4 py-2">Temuan</th>
                        <th class="px-4 py-2">Tim tujuan</th>
                        <th class="px-4 py-2">Lokasi / target</th>
                        <th class="px-4 py-2">Status kolam</th>
                        <th class="px-4 py-2">WO tindak lanjut</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse ($items as $item)
                        @php($finding = $item['finding'])
                        <tr data-pool-finding="{{ $finding->id }}" data-pool-state="{{ $item['state'] }}">
                            <td class="px-4 py-3">
                                <a class="font-semibold text-blue-700" href="{{ route('admin.inspeksi.show', $finding->inspection_id) }}#temuan-{{ $finding->id }}">{{ $finding->inspection?->code }} · {{ $finding->finding_code }}</a>
                                <div class="text-xs text-slate-500">{{ \Illuminate\Support\Str::limit($finding->description, 90) }}</div>
                                <div class="text-[11px] text-slate-400">{{ $finding->occurred_at?->timezone('Asia/Jakarta')->format('d/m/Y H:i') }} · {{ $finding->inspection?->fieldTeam?->code }} · {{ $finding->media_count }} foto · sumber internal</div>
                            </td>
                            <td class="px-4 py-3 text-xs">
                                {{ $finding->suggested_team_type ?? '—' }}
                                @if ($item['row_plan'])
                                    <div class="text-slate-500">{{ $item['row_plan']['work_type'] }} · {{ $item['row_plan']['team_code'] }}</div>
                                @endif
                            </td>
                            <td class="px-4 py-3 text-xs">
                                {{ $finding->inspection?->penyulang?->nama_penyulang }}
                                @if ($finding->apkuk_no_tiang) <div>Tiang {{ $finding->apkuk_no_tiang }} · {{ $finding->apkuk_target_quantity }} bh</div> @endif
                                @if ($finding->keypoint) <div>{{ $finding->asset_label }}</div> @endif
                                @if ($finding->latitude) <div class="text-slate-400">{{ $finding->latitude }}, {{ $finding->longitude }}</div> @endif
                            </td>
                            <td class="px-4 py-3 text-xs">
                                <x-admin.status-badge :tone="$tones[$item['state']] ?? 'slate'">{{ InspectionCandidatePool::label($item['state']) }}</x-admin.status-badge>
                                @if ($item['reason'])
                                    <div class="mt-1 text-amber-800" data-pool-reason="{{ $item['reason'] }}">{{ InspectionCandidatePool::reasonLabel($item['reason']) }}</div>
                                @endif
                            </td>
                            <td class="px-4 py-3 text-xs">
                                @if ($finding->followUpWorkOrder)
                                    <a class="font-semibold text-blue-700" href="{{ route('admin.work-orders.show', $finding->followUpWorkOrder) }}">{{ $finding->followUpWorkOrder->code }}</a>
                                    <div class="text-slate-500">{{ $finding->followUpWorkOrder->status->label() }}</div>
                                @else
                                    —
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="px-4 py-6 text-center text-sm text-slate-500">Belum ada temuan INSPEKSI internal untuk filter ini.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="p-3">{{ $items->links() }}</div>
    </div>
</div>
@endsection
