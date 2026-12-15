@extends('layouts.admin')

@section('title', 'Riwayat Observasi Vegetasi')

@section('content')
<div class="mx-auto max-w-7xl space-y-4 pb-10">
    <div class="pln-workspace-panel">
        <div class="pln-panel-title">PEKERJAAN / ROW / OBSERVASI VEGETASI</div>
        <div class="pln-panel-body">
            <h1 class="text-xl font-bold text-slate-900">Riwayat Observasi Vegetasi Internal</h1>
            <p class="mt-1 text-sm text-slate-600">Catatan kondisi aktual dari temuan INSPEKSI, laporan pekerjaan ROW, dan catatan langsung TL Teknik, per ID POHON. Riwayat tidak pernah ditimpa.</p>
            <div class="mt-3 rounded-lg border border-amber-200 bg-amber-50 p-3 text-xs leading-5 text-amber-950" data-wp05-vegetation-note>
                <strong>Bukan penilaian risiko.</strong> Jarak ditampilkan sesuai nilai dan satuan yang dikirim petugas. Ambang jarak aman, laju pertumbuhan, tanggal bahaya, arti DT8, dan satuan data SPS lama belum disahkan PLN; data SPS di bawah ditampilkan mentah sebagai referensi legacy.
            </div>
        </div>
    </div>

    <form method="GET" action="{{ route('admin.vegetation-observations.index') }}" class="pln-workspace-panel">
        <div class="pln-panel-title">FILTER</div>
        <div class="pln-panel-body flex flex-wrap items-end gap-3">
            <label class="block text-xs font-semibold text-slate-700">ID POHON
                <input type="text" name="id_pohon" value="{{ $idPohon }}" maxlength="64" class="mt-1 block min-w-52 pln-field">
            </label>
        </div>
        <div class="pln-action-row">
            <button class="pln-btn pln-btn-primary" type="submit">Cari</button>
            <a class="pln-btn" href="{{ route('admin.vegetation-observations.index') }}">Reset</a>
        </div>
    </form>

    @if ($ready && $idPohon !== '' && $knownTree)
        <form method="POST" action="{{ route('admin.vegetation-observations.store') }}" class="pln-workspace-panel" data-tl-observation-form>
            @csrf
            <input type="hidden" name="id_pohon" value="{{ $idPohon }}">
            <div class="pln-panel-title">CATAT OBSERVASI KONDISI (TL TEKNIK) — POHON {{ $idPohon }}</div>
            <div class="pln-panel-body grid gap-3 md:grid-cols-4">
                <label class="block text-xs font-semibold text-slate-700">Waktu observasi (WIB)<input type="datetime-local" name="observed_at" required value="{{ old('observed_at', now(\App\Services\ShiftService::TIMEZONE)->format('Y-m-d\TH:i')) }}" class="mt-1 block w-full pln-field"></label>
                <label class="block text-xs font-semibold text-slate-700 md:col-span-2">Kondisi yang diamati<input type="text" name="condition_note" required minlength="5" maxlength="2000" value="{{ old('condition_note') }}" class="mt-1 block w-full pln-field"></label>
                <div class="grid grid-cols-2 gap-2">
                    <label class="block text-xs font-semibold text-slate-700">Jarak ukur<input type="text" name="distance_value" value="{{ old('distance_value') }}" maxlength="32" class="mt-1 block w-full pln-field"></label>
                    <label class="block text-xs font-semibold text-slate-700">Satuan<select name="distance_unit" class="mt-1 block w-full pln-field"><option value="">—</option><option value="M" @selected(old('distance_unit') === 'M')>m</option><option value="CM" @selected(old('distance_unit') === 'CM')>cm</option></select></label>
                </div>
            </div>
            <div class="pln-panel-body text-xs text-slate-500">Disimpan apa adanya beserta satuan; tidak dinilai terhadap jarak aman (belum ada referensi resmi PLN) dan tidak membuat WO.</div>
            <div class="pln-action-row"><button class="pln-btn pln-btn-primary" type="submit">Simpan observasi</button></div>
        </form>
    @elseif ($ready && $idPohon !== '')
        <div class="rounded-lg border border-slate-200 bg-white p-3 text-xs text-slate-600" data-tl-observation-unknown>ID POHON {{ $idPohon }} belum dikenal (tidak ada di identitas pohon internal maupun data SPS). Catat identitas pohon di Data Internal sebelum mencatat observasi.</div>
    @endif

    @if (! $ready)
        <div class="rounded-lg border border-slate-200 bg-white p-4 text-sm text-slate-600" data-wp05-schema-missing>Skema observasi vegetasi (WP-05) belum dipasang pada database ini. Belum ada observasi internal.</div>
    @else
        <div class="pln-workspace-panel">
            <div class="pln-panel-title">OBSERVASI INTERNAL ({{ number_format($observations->total(), 0, ',', '.') }})</div>
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-slate-200 text-sm">
                    <thead class="bg-slate-50 text-left text-xs font-semibold uppercase text-slate-500">
                        <tr>
                            <th class="px-4 py-2">Waktu</th>
                            <th class="px-4 py-2">ID POHON</th>
                            <th class="px-4 py-2">Sumber</th>
                            <th class="px-4 py-2">Tindakan</th>
                            <th class="px-4 py-2">Kondisi</th>
                            <th class="px-4 py-2">Jarak ukur</th>
                            <th class="px-4 py-2">Petugas</th>
                            <th class="px-4 py-2">Relasi</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @forelse ($observations as $observation)
                            <tr data-observation="{{ $observation->id }}">
                                <td class="px-4 py-3 text-xs">{{ $observation->observed_at?->timezone('Asia/Jakarta')->format('d/m/Y H:i') }}</td>
                                <td class="px-4 py-3 text-xs"><a class="font-semibold text-blue-700" href="{{ route('admin.vegetation-observations.index', ['id_pohon' => $observation->id_pohon]) }}">{{ $observation->id_pohon }}</a></td>
                                <td class="px-4 py-3 text-xs">{{ $observation->sourceLabel() }}<div class="mt-0.5 {{ $observation->isOperationalReference() ? 'text-emerald-700' : 'text-amber-700' }}">{{ $observation->validationLabel() }}</div></td>
                                <td class="px-4 py-3 text-xs">{{ $observation->action_type ?? '—' }}</td>
                                <td class="px-4 py-3 text-xs">{{ $observation->condition_note ?? '—' }}</td>
                                <td class="px-4 py-3 text-xs">{{ $observation->distanceLabel() ?? '—' }}@if ($observation->distance_raw)<div class="text-slate-400">mentah: {{ $observation->distance_raw }}</div>@endif</td>
                                <td class="px-4 py-3 text-xs">{{ $observation->fieldTeam?->code }} · {{ $observation->recordedBy?->name }}</td>
                                <td class="px-4 py-3 text-xs">
                                    @if ($observation->workOrder)
                                        <a class="text-blue-700" href="{{ route('admin.work-orders.show', $observation->workOrder) }}">{{ $observation->workOrder->code }}</a>
                                    @endif
                                    @if ($observation->finding)
                                        <a class="text-blue-700" href="{{ route('admin.inspeksi.show', $observation->finding->inspection_id) }}#temuan-{{ $observation->finding->id }}">Temuan {{ $observation->finding->finding_code }}</a>
                                        <span class="text-slate-400">({{ $observation->finding->validationLabel() }})</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="8" class="px-4 py-6 text-center text-sm text-slate-500">Belum ada observasi internal{{ $idPohon !== '' ? ' untuk ID POHON ini' : '' }}.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div class="p-3">{{ $observations->links() }}</div>
        </div>
    @endif

    @if ($idPohon !== '')
        <div class="pln-workspace-panel">
            <div class="pln-panel-title">DATA SPS LEGACY (MENTAH, TIDAK DIUBAH)</div>
            <div class="pln-panel-body text-xs">
                @forelse ($legacy as $row)
                    <div class="border-b border-slate-100 py-2" data-legacy-row="{{ $row->id }}">Baris staging #{{ $row->id }} · {{ $row->nama_pohon_raw ?? '-' }} · penyulang {{ $row->penyulang_raw ?? '-' }} · kondisi (mentah) {{ $row->kondisi_raw ?? '-' }}</div>
                @empty
                    <div class="text-slate-500">Tidak ada baris SPS dengan ID POHON ini.</div>
                @endforelse
            </div>
        </div>
    @endif
</div>
@endsection
