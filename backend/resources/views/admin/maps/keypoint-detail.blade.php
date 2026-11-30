@extends('layouts.admin')

@section('title', 'Detail Keypoint')

@section('content')
<div class="mx-auto max-w-7xl space-y-3 pb-10">
    <div class="pln-workspace-panel">
        <div class="pln-panel-title">DATA JARINGAN / DETAIL KEYPOINT</div>
        <div class="pln-panel-body">
            <a class="text-xs font-semibold text-blue-700 underline" href="{{ route('admin.maps.index') }}">Kembali ke Peta Jaringan</a>
            <h1 class="mt-2 text-xl font-bold text-slate-900">{{ $point->nama ?: 'Keypoint tanpa nama' }}</h1>
            <p class="text-sm text-slate-600">{{ $point->jenis }} / {{ $point->penyulang }}</p>
            <p class="mt-3 rounded border border-amber-200 bg-amber-50 p-3 text-xs text-amber-950">Data sumber Keypoint. Identitas ini belum dipadankan dengan master aset permanen.</p>
        </div>
    </div>
    <div class="pln-workspace-panel">
        <div class="pln-panel-title">INFORMASI KEYPOINT</div>
        <div class="pln-panel-body">
            <dl class="pln-detail-dl">
                @foreach ([
                    'ID record' => $point->id,
                    'Nama' => $point->nama,
                    'Jenis' => $point->jenis,
                    'Penyulang sumber' => $point->penyulang,
                    'Latitude' => $point->latitude,
                    'Longitude' => $point->longitude,
                    'Catatan' => $point->note ?? null,
                    'Sumber input' => $point->sumber_input ?? null,
                    'Baris sumber' => $point->source_row_number ?? null,
                ] as $label => $value)
                    <dt>{{ $label }}</dt><dd>{{ filled($value) ? $value : 'Belum tersedia' }}</dd>
                @endforeach
            </dl>
        </div>
    </div>
    <div class="pln-workspace-panel">
        <div class="pln-panel-title">TEKNIS / HISTORI / WO &amp; INSPEKSI / FOTO</div>
        <div class="pln-panel-body text-sm text-slate-700">Spesifikasi peralatan, histori dan dokumentasi aset belum dapat dikaitkan secara terverifikasi ke record Keypoint ini. Tidak ada informasi yang ditebak dari koordinat atau nama.</div>
    </div>
</div>
@endsection
