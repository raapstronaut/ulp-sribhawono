@extends('layouts.admin')

@section('title', 'Data Internal')

@section('content')
<div class="mx-auto max-w-7xl space-y-4 pb-10">
    @if (session('status'))<div class="rounded-lg border border-emerald-200 bg-emerald-50 p-3 text-sm text-emerald-900">{{ session('status') }}</div>@endif
    @if ($errors->any())<div class="rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800">@foreach ($errors->all() as $e)<div>{{ $e }}</div>@endforeach</div>@endif

    <div class="pln-workspace-panel">
        <div class="pln-panel-title">DATA &amp; JARINGAN / DATA INTERNAL</div>
        <div class="pln-panel-body">
            <h1 class="text-xl font-bold text-slate-900">Data Internal</h1>
            <p class="mt-1 text-sm text-slate-600">Master dan referensi yang dikelola TL tanpa SPS/AppSheet. SPS hanya sumber historis/transisi; halaman ini tidak menjalankan sinkronisasi. Data dengan riwayat hanya dapat dinonaktifkan. Semua perubahan tercatat di Audit Log.</p>
            @unless ($ready)
                <div class="mt-3 rounded-lg border border-amber-200 bg-amber-50 p-3 text-xs text-amber-900" data-wp07-schema-missing>Skema data internal (WP-07) belum dipasang. Tampilan baca tetap tersedia; perubahan ditolak sampai migrasi diterapkan.</div>
            @endunless
            <div class="mt-3 flex flex-wrap gap-2 text-xs font-semibold">
                @foreach ($tabs as $key => $label)
                    <a href="{{ route('admin.internal-data.index', ['tab' => $key]) }}" class="rounded-md border px-3 py-1.5 {{ $tab === $key ? 'border-blue-600 bg-blue-600 text-white' : 'border-slate-300 bg-white text-slate-700' }}">{{ $label }}</a>
                @endforeach
                <a href="{{ route('admin.internal-data.asset') }}" class="rounded-md border border-slate-300 bg-white px-3 py-1.5 text-slate-700">Relasi aset</a>
            </div>
        </div>
    </div>

    @if ($tab === 'posko')
        <div class="pln-workspace-panel" data-internal-tab="posko">
            <div class="pln-panel-title">POSKO ({{ $rows->count() }})</div>
            <div class="pln-action-row"><a class="pln-btn pln-btn-primary" href="{{ route('admin.internal-data.create', 'posko') }}">Tambah POSKO</a></div>
            <table class="min-w-full divide-y divide-slate-200 text-sm">
                <thead class="bg-slate-50 text-left text-xs font-semibold uppercase text-slate-500"><tr><th class="px-4 py-2">Kode</th><th class="px-4 py-2">Nama</th><th class="px-4 py-2">Penyulang</th><th class="px-4 py-2">Status</th><th class="px-4 py-2">Asal</th><th></th></tr></thead>
                <tbody class="divide-y divide-slate-100">
                    @foreach ($rows as $p)
                        <tr><td class="px-4 py-2 font-mono text-xs">{{ $p->kode_posko }}</td><td class="px-4 py-2">{{ $p->nama_posko }}</td><td class="px-4 py-2">{{ $p->penyulangs_count }}</td><td class="px-4 py-2">{{ $p->is_active ? 'Aktif' : 'Nonaktif' }}</td><td class="px-4 py-2 text-xs">{{ $p->managed_internally ? 'Dikelola TL' : 'Asal sinkronisasi' }}</td><td class="px-4 py-2"><a class="text-blue-700 hover:underline" href="{{ route('admin.internal-data.edit', ['posko', $p->id]) }}">Ubah</a></td></tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @elseif ($tab === 'penyulang')
        <div class="pln-workspace-panel" data-internal-tab="penyulang">
            <div class="pln-panel-title">PENYULANG &amp; RELASI POSKO ({{ $rows->count() }})</div>
            <div class="pln-action-row"><a class="pln-btn pln-btn-primary" href="{{ route('admin.internal-data.create', 'penyulang') }}">Tambah penyulang</a></div>
            <table class="min-w-full divide-y divide-slate-200 text-sm">
                <thead class="bg-slate-50 text-left text-xs font-semibold uppercase text-slate-500"><tr><th class="px-4 py-2">Kode</th><th class="px-4 py-2">Nama</th><th class="px-4 py-2">Gardu induk</th><th class="px-4 py-2">POSKO</th><th class="px-4 py-2">Status</th><th class="px-4 py-2">Asal</th><th></th></tr></thead>
                <tbody class="divide-y divide-slate-100">
                    @foreach ($rows as $p)
                        <tr><td class="px-4 py-2 font-mono text-xs">{{ $p->kode_penyulang }}</td><td class="px-4 py-2">{{ $p->nama_penyulang }}</td><td class="px-4 py-2">{{ $p->gardu_induk ?? '—' }}</td>
                            <td class="px-4 py-2 text-xs">{{ $p->poskos->pluck('nama_posko')->implode(', ') ?: 'Belum dipetakan' }}</td>
                            <td class="px-4 py-2">{{ $p->is_active ? 'Aktif' : 'Nonaktif' }}</td><td class="px-4 py-2 text-xs">{{ $p->managed_internally ? 'Dikelola TL' : 'Asal sinkronisasi' }}</td>
                            <td class="px-4 py-2"><a class="text-blue-700 hover:underline" href="{{ route('admin.internal-data.edit', ['penyulang', $p->id]) }}">Ubah</a></td></tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @elseif ($tab === 'pohon')
        <div class="pln-workspace-panel" data-internal-tab="pohon">
            <div class="pln-panel-title">IDENTITAS POHON INTERNAL</div>
            <div class="pln-panel-body text-xs text-slate-600">ID POHON stabil yang dikelola TL. Kondisi dicatat sebagai observasi append-only (laporan ROW/INSPEKSI). Tidak ada jarak aman, DT8, klasifikasi risiko, atau TEBANG/PANGKAS/RABAS otomatis. Data SPS mentah tidak diubah.</div>
            @if ($ready)
                <div class="pln-action-row"><a class="pln-btn pln-btn-primary" href="{{ route('admin.internal-data.create', 'pohon') }}">Tambah identitas pohon</a></div>
                <table class="min-w-full divide-y divide-slate-200 text-sm">
                    <thead class="bg-slate-50 text-left text-xs font-semibold uppercase text-slate-500"><tr><th class="px-4 py-2">ID POHON</th><th class="px-4 py-2">Label</th><th class="px-4 py-2">Penyulang</th><th class="px-4 py-2">Tiang terdekat</th><th class="px-4 py-2">Asal</th><th class="px-4 py-2">Status</th><th></th></tr></thead>
                    <tbody class="divide-y divide-slate-100">
                        @forelse ($rows as $t)
                            <tr><td class="px-4 py-2 font-mono text-xs"><a class="text-blue-700 hover:underline" href="{{ route('admin.internal-data.asset', ['id_pohon' => $t->id_pohon]) }}">{{ $t->id_pohon }}</a></td><td class="px-4 py-2">{{ $t->label ?? '—' }}</td><td class="px-4 py-2">{{ $t->penyulang?->nama_penyulang ?? '—' }}</td><td class="px-4 py-2">{{ $t->no_tiang_terdekat ?? '—' }}</td><td class="px-4 py-2 text-xs">{{ $t->origin === 'SPS_REF' ? 'Ada di SPS (referensi)' : 'Internal' }}</td><td class="px-4 py-2">{{ $t->is_active ? 'Aktif' : 'Nonaktif' }}</td><td class="px-4 py-2"><a class="text-blue-700 hover:underline" href="{{ route('admin.internal-data.edit', ['pohon', $t->id]) }}">Ubah</a></td></tr>
                        @empty
                            <tr><td colspan="7" class="px-4 py-6 text-center text-slate-500">Belum ada identitas pohon internal.</td></tr>
                        @endforelse
                    </tbody>
                </table>
                <div class="p-3">{{ $rows->links() }}</div>
            @endif
        </div>
    @elseif ($tab === 'alias')
        <div class="pln-workspace-panel" data-internal-tab="alias">
            <div class="pln-panel-title">ALIAS SECTION — PRATINJAU DAMPAK &amp; KEPUTUSAN TL</div>
            <div class="pln-panel-body space-y-2 text-xs text-slate-600">
                <p>{{ $simulation['note'] }}</p>
                <p><strong>Keputusan TL</strong> (rujukan wajib) berlaku untuk pemetaan kandidat <strong>baru</strong>. WO aktif tidak dipindah; kandidat APKUK yang tertahan tetap tertahan sampai generator berjalan. Alias baru hanya dapat diusulkan lewat config dengan bukti.</p>
            </div>
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-slate-200 text-sm">
                    <thead class="bg-slate-50 text-left text-xs font-semibold uppercase text-slate-500"><tr><th class="px-3 py-2">Penyulang</th><th class="px-3 py-2">Alias → Section</th><th class="px-3 py-2">Status</th><th class="px-3 py-2">Dampak</th><th class="px-3 py-2">Keputusan TL</th></tr></thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach ($simulation['aliases'] as $a)
                            @php $current = $latest[\App\Services\MasterData\SectionAliasDecisionService::key($a['penyulang'], $a['alias'], $a['canonical'])] ?? null; @endphp
                            <tr data-alias-row="{{ $a['alias'] }}">
                                <td class="px-3 py-2">{{ $a['penyulang'] }}</td>
                                <td class="px-3 py-2">{{ $a['alias'] }} → {{ $a['canonical'] }}<div class="text-xs text-slate-500">POSKO target: {{ $a['proposed_posko'] ?? 'tidak terpetakan' }}</div></td>
                                <td class="px-3 py-2 text-xs">{{ $a['config_status'] }} · {{ $a['state'] }}@if ($a['note'])<div class="text-slate-500">{{ $a['note'] }}</div>@endif</td>
                                <td class="px-3 py-2 text-xs">{{ $a['active_reports'] }} baris · tertahan {{ $a['held_now'] }} · lepas bila disetujui {{ $a['released_if_approved'] }}</td>
                                <td class="px-3 py-2 text-xs">
                                    <div class="mb-1 font-semibold" data-alias-decision="{{ $current?->decision ?? 'NONE' }}">{{ $current ? \App\Models\SectionAliasDecision::LABELS[$current->decision].' · '.$current->reference : 'Belum diputuskan' }}</div>
                                    @if ($ready)
                                        <form method="POST" action="{{ route('admin.internal-data.alias') }}" class="flex flex-wrap items-end gap-1">@csrf
                                            <input type="hidden" name="penyulang" value="{{ $a['penyulang'] }}"><input type="hidden" name="alias" value="{{ $a['alias'] }}"><input type="hidden" name="canonical" value="{{ $a['canonical'] }}">
                                            <select name="decision" class="pln-field text-xs"><option value="APPROVED">Setujui</option><option value="REJECTED">Tolak</option>@if ($current)<option value="REVOKED">Cabut keputusan</option>@endif</select>
                                            <input type="text" name="reference" required placeholder="Rujukan dokumen" class="pln-field w-36 text-xs">
                                            <input type="text" name="note" placeholder="Catatan" class="pln-field w-32 text-xs">
                                            <button class="pln-btn text-xs" type="submit">Simpan</button>
                                        </form>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if ($simulation['uncovered_held'] !== [])
                <div class="pln-panel-body text-xs text-slate-600"><strong>Kandidat tertahan tanpa alias:</strong> @foreach ($simulation['uncovered_held'] as $u){{ $u['penyulang'] }} / {{ $u['section_sumber'] }} ({{ $u['candidates'] }}); @endforeach</div>
            @endif
        </div>
        <div class="pln-workspace-panel">
            <div class="pln-panel-title">RIWAYAT KEPUTUSAN ALIAS</div>
            <table class="min-w-full divide-y divide-slate-200 text-sm" data-alias-history>
                <thead class="bg-slate-50 text-left text-xs font-semibold uppercase text-slate-500"><tr><th class="px-3 py-2">Waktu</th><th class="px-3 py-2">Alias</th><th class="px-3 py-2">Keputusan</th><th class="px-3 py-2">Rujukan</th><th class="px-3 py-2">Oleh</th><th class="px-3 py-2">Dampak saat diputuskan</th></tr></thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse ($decisions as $d)
                        <tr><td class="px-3 py-2 text-xs">{{ \App\Models\IncidentReport::wib($d->created_at) }}</td><td class="px-3 py-2">{{ $d->penyulang }} · {{ $d->alias }} → {{ $d->canonical }}</td><td class="px-3 py-2">{{ \App\Models\SectionAliasDecision::LABELS[$d->decision] ?? $d->decision }}</td><td class="px-3 py-2">{{ $d->reference }}</td><td class="px-3 py-2">{{ $d->decidedBy?->name ?? '—' }}</td><td class="px-3 py-2 text-xs">{{ $d->impact ? collect($d->impact)->map(fn ($v, $k) => $k.': '.(is_scalar($v) ? $v : '—'))->implode(' · ') : '—' }}</td></tr>
                    @empty
                        <tr><td colspan="6" class="px-3 py-6 text-center text-slate-500">Belum ada keputusan.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    @elseif ($tab === 'kualitas')
        <div class="pln-workspace-panel" data-internal-tab="kualitas">
            <div class="pln-panel-title">KUALITAS DATA INTERNAL</div>
            <div class="pln-panel-body space-y-4 text-sm">
                <p class="text-xs text-slate-600">Scheduler SPS: <strong data-sps-scheduler>{{ $quality['sps_scheduler_enabled'] ? 'AKTIF' : 'MATI' }}</strong>. Ringkasan ini dihitung dari data lokal dan tetap berjalan tanpa sinkronisasi SPS. Alias Section berstatus USULAN di config: {{ $quality['mapping_pending'] }}.</p>
                @foreach (['legacy' => 'Legacy (SPS, historis)', 'internal' => 'Internal', 'unvalidated' => 'Belum tervalidasi', 'incomplete' => 'Tidak lengkap / relasi belum ada', 'conflict' => 'Duplikat / konflik', 'unlinked' => 'Tanpa relasi aset yang sah'] as $group => $label)
                    <div>
                        <div class="text-xs font-bold uppercase text-slate-500">{{ $label }}</div>
                        <dl class="mt-1 grid gap-1 md:grid-cols-2">
                            @foreach ($quality[$group] as $name => $value)
                                <div class="flex justify-between rounded border border-slate-200 bg-white px-3 py-1.5"><dt>{{ $name }}</dt><dd class="font-semibold">{{ $value === null ? 'Skema belum ada' : number_format($value, 0, ',', '.') }}</dd></div>
                            @endforeach
                        </dl>
                    </div>
                @endforeach
            </div>
        </div>
    @elseif ($tab === 'ekspor')
        <form method="GET" class="pln-workspace-panel" data-internal-tab="ekspor" onsubmit="this.action=this.dataset.base.replace('__DATASET__', this.dataset_select.value)" data-base="{{ route('admin.internal-data.export', '__DATASET__') }}">
            <div class="pln-panel-title">EKSPOR CSV</div>
            <div class="pln-panel-body flex flex-wrap items-end gap-3">
                <label class="block text-xs font-semibold text-slate-700">Data<select name="dataset_select" class="mt-1 block pln-field">@foreach ($exports as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select></label>
                <label class="block text-xs font-semibold text-slate-700">Dari (WIB)<input type="date" name="from" class="mt-1 block pln-field"></label>
                <label class="block text-xs font-semibold text-slate-700">Sampai (WIB)<input type="date" name="to" class="mt-1 block pln-field"></label>
            </div>
            <div class="pln-panel-body text-xs text-slate-500">CSV UTF-8 (terbuka di Excel). Format Excel/PDF asli belum tersedia (tanpa dependensi baru). Kredensial dan token tidak pernah ikut diekspor.</div>
            <div class="pln-action-row"><button class="pln-btn pln-btn-primary" type="submit">Unduh</button></div>
        </form>
    @endif
</div>
@endsection
