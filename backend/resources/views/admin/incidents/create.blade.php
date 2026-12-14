@extends('layouts.admin')

@section('title', 'Entri Laporan Gangguan (cadangan TL)')

@section('content')
<div class="mx-auto max-w-4xl space-y-4 pb-10">
    <div class="pln-workspace-panel">
        <div class="pln-panel-title">OPERASI / LAPORAN GANGGUAN / ENTRI CADANGAN TL</div>
        <div class="pln-panel-body">
            <h1 class="text-xl font-bold text-slate-900">Entri laporan gangguan lewat Web Admin</h1>
            <p class="mt-1 text-sm text-slate-600">Hanya sebagai cadangan (mis. laporan POSKO via telepon). Alasan wajib dan tercatat di audit. Laporan tetap menunggu validasi TL.</p>
        </div>
    </div>
    @if (! $ready || ! $enabled)
        <div class="rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900" data-incident-create-blocked>
            {{ ! $ready ? 'Skema laporan gangguan (WP-06) belum dipasang.' : 'Pembuatan laporan belum diaktifkan (INCIDENT_REPORTING_ENABLED=false).' }}
        </div>
    @else
        <form method="POST" action="{{ route('admin.incidents.store') }}" enctype="multipart/form-data" class="pln-workspace-panel">
            @csrf
            <div class="pln-panel-title">DATA LAPORAN</div>
            <div class="pln-panel-body space-y-3">
                @if ($errors->any())<div class="rounded border border-red-200 bg-red-50 p-3 text-xs text-red-800">@foreach ($errors->all() as $e)<div>{{ $e }}</div>@endforeach</div>@endif
                <label class="block text-xs font-semibold text-slate-700">POSKO pelapor *
                    <select name="posko_id" required class="mt-1 block w-full pln-field"><option value="">Pilih…</option>@foreach ($poskoOptions as $id => $name)<option value="{{ $id }}" @selected(old('posko_id') === $id)>{{ $name }}</option>@endforeach</select>
                </label>
                @include('admin.incidents._fields', ['values' => []])
                <label class="block text-xs font-semibold text-slate-700">Alasan entri lewat Web Admin *
                    <input type="text" name="admin_reason" value="{{ old('admin_reason') }}" required maxlength="1000" class="mt-1 block w-full pln-field">
                </label>
                <label class="block text-xs font-semibold text-slate-700">Foto (opsional, maks. 10)
                    <input type="file" name="photos[]" multiple accept="image/*" class="mt-1 block w-full text-xs">
                </label>
            </div>
            <div class="pln-action-row">
                <button class="pln-btn pln-btn-primary" type="submit">Simpan laporan</button>
                <a class="pln-btn" href="{{ route('admin.incidents.index') }}">Batal</a>
            </div>
        </form>
    @endif
</div>
@endsection
