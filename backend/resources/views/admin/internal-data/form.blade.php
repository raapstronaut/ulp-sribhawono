@extends('layouts.admin')

@section('title', ($model ? 'Ubah ' : 'Tambah ').$type)

@section('content')
@php
    $labels = ['posko' => 'POSKO', 'penyulang' => 'Penyulang', 'pohon' => 'Identitas pohon', 'aset' => 'Aset jaringan'];
    $v = fn (string $k, $default = null) => old($k, $model?->getAttribute($k) ?? $default);
    $codeField = ['posko' => 'kode_posko', 'penyulang' => 'kode_penyulang', 'pohon' => 'id_pohon', 'aset' => 'asset_code'][$type];
@endphp
<div class="mx-auto max-w-3xl space-y-4 pb-10">
    <div class="pln-workspace-panel">
        <div class="pln-panel-title">DATA INTERNAL / {{ mb_strtoupper($labels[$type]) }}</div>
        <div class="pln-panel-body">
            <h1 class="text-xl font-bold text-slate-900">{{ $model ? 'Ubah' : 'Tambah' }} {{ mb_strtolower($labels[$type]) }}</h1>
            @if ($inUse)<p class="mt-1 text-xs text-amber-800" data-in-use>Data ini sudah punya riwayat: kode/ID tidak dapat diganti dan data tidak dapat dihapus — nonaktifkan bila tidak dipakai lagi.</p>@endif
            @unless ($ready)<p class="mt-1 text-xs text-amber-800">Skema {{ $type === 'aset' ? 'aset internal' : 'WP-07' }} belum dipasang; penyimpanan akan ditolak.</p>@endunless
        </div>
    </div>
    @if ($errors->any())<div class="rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800">@foreach ($errors->all() as $e)<div>{{ $e }}</div>@endforeach</div>@endif
    <form method="POST" action="{{ $model ? route('admin.internal-data.update', [$type, $model->id]) : route('admin.internal-data.store', $type) }}" class="pln-workspace-panel">
        @csrf
        @if ($model) @method('PUT') @endif
        <div class="pln-panel-body space-y-3">
            @if ($type === 'aset')
                <label class="block text-xs font-semibold text-slate-700">Jenis aset *
                    <select name="asset_type" required class="mt-1 block w-full pln-field" @disabled($inUse)>@foreach ($assetTypes as $code => $label)<option value="{{ $code }}" @selected($v('asset_type') === $code)>{{ $label }}</option>@endforeach</select>
                    @if ($inUse)<input type="hidden" name="asset_type" value="{{ $model->asset_type }}">@endif
                </label>
            @endif
            <label class="block text-xs font-semibold text-slate-700">{{ $type === 'pohon' ? 'ID POHON' : ($type === 'aset' ? 'Kode aset (no. tiang / ID gardu / nama keypoint)' : 'Kode') }} *
                <input type="text" name="{{ $codeField }}" value="{{ $v($codeField) }}" required maxlength="{{ $type === 'aset' ? 100 : 64 }}" @readonly($inUse) class="mt-1 block w-full pln-field">
            </label>
            @if ($type === 'posko')
                <label class="block text-xs font-semibold text-slate-700">Nama POSKO *<input type="text" name="nama_posko" value="{{ $v('nama_posko') }}" required maxlength="255" class="mt-1 block w-full pln-field"></label>
            @elseif ($type === 'penyulang')
                <label class="block text-xs font-semibold text-slate-700">Nama penyulang *<input type="text" name="nama_penyulang" value="{{ $v('nama_penyulang') }}" required maxlength="255" class="mt-1 block w-full pln-field"></label>
                <label class="block text-xs font-semibold text-slate-700">Gardu induk<input type="text" name="gardu_induk" value="{{ $v('gardu_induk') }}" maxlength="255" class="mt-1 block w-full pln-field"></label>
                <fieldset class="text-xs"><legend class="font-semibold text-slate-700">POSKO yang menangani</legend>
                    @foreach ($poskoOptions as $p)
                        <label class="mr-4 inline-flex items-center gap-1"><input type="checkbox" name="posko_ids[]" value="{{ $p->id }}" @checked(in_array($p->id, old('posko_ids', $selectedPoskos), true))> {{ $p->nama_posko }}{{ $p->is_active ? '' : ' (nonaktif)' }}</label>
                    @endforeach
                </fieldset>
            @elseif ($type === 'aset')
                <label class="block text-xs font-semibold text-slate-700">Penyulang *
                    <select name="penyulang_id" required class="mt-1 block w-full pln-field"><option value="">Pilih</option>@foreach ($penyulangOptions as $id => $name)<option value="{{ $id }}" @selected($v('penyulang_id') === $id)>{{ $name }}</option>@endforeach</select>
                </label>
                <label class="block text-xs font-semibold text-slate-700">Nama / keterangan singkat<input type="text" name="name" value="{{ $v('name') }}" maxlength="255" class="mt-1 block w-full pln-field"></label>
                <div class="grid grid-cols-2 gap-2">
                    <label class="block text-xs font-semibold text-slate-700">Lintang<input type="text" name="latitude" value="{{ $v('latitude') }}" class="mt-1 block w-full pln-field"></label>
                    <label class="block text-xs font-semibold text-slate-700">Bujur<input type="text" name="longitude" value="{{ $v('longitude') }}" class="mt-1 block w-full pln-field"></label>
                </div>
                <label class="block text-xs font-semibold text-slate-700">Referensi dokumen sumber<input type="text" name="reference" value="{{ $v('reference') }}" maxlength="255" class="mt-1 block w-full pln-field"></label>
                <label class="block text-xs font-semibold text-slate-700">Catatan<textarea name="note" rows="2" class="mt-1 block w-full pln-field">{{ $v('note') }}</textarea></label>
                @if ($model)<p class="text-xs text-slate-500">Asal: {{ $model->origin === 'SPS_REF' ? 'kode ada di data sinkronisasi ('.$model->source_table.' #'.$model->source_ref.')' : 'dicatat internal' }}.</p>@endif
            @else
                <label class="block text-xs font-semibold text-slate-700">Label<input type="text" name="label" value="{{ $v('label') }}" maxlength="255" class="mt-1 block w-full pln-field"></label>
                <label class="block text-xs font-semibold text-slate-700">Penyulang
                    <select name="penyulang_id" class="mt-1 block w-full pln-field"><option value="">Belum diketahui</option>@foreach ($penyulangOptions as $id => $name)<option value="{{ $id }}" @selected($v('penyulang_id') === $id)>{{ $name }}</option>@endforeach</select>
                </label>
                <label class="block text-xs font-semibold text-slate-700">No. tiang terdekat<input type="text" name="no_tiang_terdekat" value="{{ $v('no_tiang_terdekat') }}" maxlength="64" class="mt-1 block w-full pln-field"></label>
                <div class="grid grid-cols-2 gap-2">
                    <label class="block text-xs font-semibold text-slate-700">Lintang<input type="text" name="latitude" value="{{ $v('latitude') }}" class="mt-1 block w-full pln-field"></label>
                    <label class="block text-xs font-semibold text-slate-700">Bujur<input type="text" name="longitude" value="{{ $v('longitude') }}" class="mt-1 block w-full pln-field"></label>
                </div>
                <label class="block text-xs font-semibold text-slate-700">Catatan<textarea name="note" rows="2" class="mt-1 block w-full pln-field">{{ $v('note') }}</textarea></label>
            @endif
            <label class="inline-flex items-center gap-2 text-xs font-semibold text-slate-700"><input type="hidden" name="is_active" value="0"><input type="checkbox" name="is_active" value="1" @checked((bool) old('is_active', $model?->is_active ?? true))> Aktif</label>
            <label class="block text-xs font-semibold text-slate-700">Alasan perubahan (tercatat di Audit Log)<input type="text" name="reason" value="{{ old('reason') }}" maxlength="1000" class="mt-1 block w-full pln-field"></label>
        </div>
        <div class="pln-action-row">
            <button class="pln-btn pln-btn-primary" type="submit">Simpan</button>
            <a class="pln-btn" href="{{ route('admin.internal-data.index', ['tab' => $type]) }}">Batal</a>
        </div>
    </form>
    @if ($model && ! $inUse)
        <form method="POST" action="{{ route('admin.internal-data.destroy', [$type, $model->id]) }}" class="pln-workspace-panel">@csrf @method('DELETE')
            <div class="pln-panel-title">HAPUS (HANYA DATA TANPA RIWAYAT)</div>
            <div class="pln-panel-body"><label class="block text-xs font-semibold text-slate-700">Alasan *<input type="text" name="reason" required minlength="5" maxlength="1000" class="mt-1 block w-full pln-field"></label></div>
            <div class="pln-action-row"><button class="pln-btn" type="submit">Hapus</button></div>
        </form>
    @endif
</div>
@endsection
