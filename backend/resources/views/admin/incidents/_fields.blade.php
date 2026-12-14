@php $v = fn (string $k, $default = null) => old($k, $values[$k] ?? $default); @endphp
<div class="grid gap-3 md:grid-cols-2">
    <label class="block text-xs font-semibold text-slate-700">Penyulang *
        <select name="penyulang_id" required class="mt-1 block w-full pln-field"><option value="">Pilih…</option>@foreach ($penyulangOptions as $id => $name)<option value="{{ $id }}" @selected($v('penyulang_id') === $id)>{{ $name }}</option>@endforeach</select>
    </label>
    <label class="block text-xs font-semibold text-slate-700">Nomor APKT (opsional — jangan dikarang)
        <input type="text" name="apkt_number" value="{{ $v('apkt_number') }}" maxlength="64" class="mt-1 block w-full pln-field">
    </label>
    <label class="block text-xs font-semibold text-slate-700">Waktu kejadian (WIB) *
        <input type="datetime-local" name="occurred_at" value="{{ $v('occurred_at') }}" required class="mt-1 block w-full pln-field">
    </label>
    <label class="block text-xs font-semibold text-slate-700">Waktu pulih (WIB, kosongkan bila masih berlangsung)
        <input type="datetime-local" name="recovered_at" value="{{ $v('recovered_at') }}" class="mt-1 block w-full pln-field">
    </label>
    <label class="block text-xs font-semibold text-slate-700">No. tiang (bila diketahui)
        <input type="text" name="no_tiang" value="{{ $v('no_tiang') }}" maxlength="64" class="mt-1 block w-full pln-field">
    </label>
    <label class="block text-xs font-semibold text-slate-700">ID keypoint (bila diketahui)
        <input type="number" name="keypoint_id" value="{{ $v('keypoint_id') }}" min="1" class="mt-1 block w-full pln-field">
    </label>
    <label class="block text-xs font-semibold text-slate-700">Label aset/lokasi
        <input type="text" name="asset_label" value="{{ $v('asset_label') }}" maxlength="255" class="mt-1 block w-full pln-field">
    </label>
    <div class="grid grid-cols-2 gap-2">
        <label class="block text-xs font-semibold text-slate-700">Lintang<input type="text" name="latitude" value="{{ $v('latitude') }}" class="mt-1 block w-full pln-field"></label>
        <label class="block text-xs font-semibold text-slate-700">Bujur<input type="text" name="longitude" value="{{ $v('longitude') }}" class="mt-1 block w-full pln-field"></label>
    </div>
    <label class="block text-xs font-semibold text-slate-700">Penyebab (opsional)
        <select name="cause_code" class="mt-1 block w-full pln-field"><option value="">Belum diketahui</option>@foreach ($causeOptions as $code => $label)<option value="{{ $code }}" @selected($v('cause_code') === $code)>{{ $label }}</option>@endforeach</select>
        @if ($causeOptions === [])<span class="mt-1 block font-normal text-slate-500">Daftar penyebab belum diisi TL di Master Data (kategori INCIDENT_CAUSE).</span>@endif
    </label>
    <label class="block text-xs font-semibold text-slate-700">Catatan penyebab
        <input type="text" name="cause_note" value="{{ $v('cause_note') }}" maxlength="2000" class="mt-1 block w-full pln-field">
    </label>
    <label class="block text-xs font-semibold text-slate-700 md:col-span-2">Uraian gangguan *
        <textarea name="description" required rows="3" class="mt-1 block w-full pln-field">{{ $v('description') }}</textarea>
    </label>
    <label class="block text-xs font-semibold text-slate-700 md:col-span-2">Tindakan yang dilakukan
        <textarea name="actions_taken" rows="2" class="mt-1 block w-full pln-field">{{ $v('actions_taken') }}</textarea>
    </label>
</div>
