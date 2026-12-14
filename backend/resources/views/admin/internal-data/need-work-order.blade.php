@extends('layouts.admin')

@section('title', 'Terbitkan WO dari kebutuhan APKUK')

@section('content')
<div class="mx-auto max-w-3xl space-y-4 pb-10">
    <div class="pln-workspace-panel">
        <div class="pln-panel-title">DATA INTERNAL / KEBUTUHAN APKUK / TERBITKAN WO</div>
        <div class="pln-panel-body text-sm">
            <h1 class="text-xl font-bold text-slate-900">Tiang {{ $need->no_tiang }} · {{ $need->quantity }} bh</h1>
            <p class="mt-1 text-xs text-slate-600">Penyulang {{ $need->penyulang?->nama_penyulang }} · {{ $need->reason }}@if ($need->reference) · Ref: {{ $need->reference }}@endif</p>
            <p class="mt-2 text-xs text-slate-600" data-need-mapping>POSKO pemilik wilayah menurut pemetaan Section saat ini: <strong>{{ $mapping['posko']?->nama_posko ?? 'belum dapat dipetakan ('.$mapping['reason'].')' }}</strong>. Penugasan manual tetap memakai POSKO yang Anda pilih; WO aktif lain tidak dipindah.</p>
        </div>
    </div>
    @if ($errors->any())<div class="rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800">@foreach ($errors->all() as $e)<div>{{ $e }}</div>@endforeach</div>@endif
    <form method="POST" action="{{ route('admin.internal-data.needs.work-order.store', $need->id) }}" class="pln-workspace-panel">
        @csrf
        <div class="pln-panel-body grid gap-3 md:grid-cols-2">
            <label class="block text-xs font-semibold text-slate-700">POSKO *<select name="posko_id" required class="mt-1 block w-full pln-field">@foreach ($poskoOptions as $id => $name)<option value="{{ $id }}" @selected(old('posko_id', $mapping['posko']?->id) === $id)>{{ $name }}</option>@endforeach</select></label>
            <label class="block text-xs font-semibold text-slate-700">Tim POSKO (opsional)<select name="field_team_id" class="mt-1 block w-full pln-field"><option value="">Belum ditentukan</option>@foreach ($teamOptions as $t)<option value="{{ $t->id }}">{{ $t->name }}</option>@endforeach</select></label>
            <label class="block text-xs font-semibold text-slate-700">Tanggal kerja *<input type="date" name="work_date" value="{{ old('work_date', $today) }}" required class="mt-1 block w-full pln-field"></label>
            <label class="block text-xs font-semibold text-slate-700">Shift *<select name="shift_code" required class="mt-1 block w-full pln-field">@foreach ($shiftCodes as $code)<option value="{{ $code }}">{{ $code }}</option>@endforeach</select></label>
            <label class="block text-xs font-semibold text-slate-700 md:col-span-2">Catatan<textarea name="notes" rows="2" class="mt-1 block w-full pln-field">{{ old('notes') }}</textarea></label>
        </div>
        <div class="pln-panel-body text-xs text-slate-500">WO manual di luar kuota generator. Tiang dengan WO APKUK aktif ditolak. Tidak ada baris SPS yang dibuat.</div>
        <div class="pln-action-row"><button class="pln-btn pln-btn-primary" type="submit">Terbitkan WO</button><a class="pln-btn" href="{{ route('admin.internal-data.index', ['tab' => 'apkuk']) }}">Batal</a></div>
    </form>
</div>
@endsection
