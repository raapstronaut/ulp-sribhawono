@extends('layouts.admin')

@section('title', 'Relasi Aset')

@section('content')
<div class="mx-auto max-w-6xl space-y-4 pb-10">
    <div class="pln-workspace-panel">
        <div class="pln-panel-title">DATA INTERNAL / RELASI ASET</div>
        <div class="pln-panel-body">
            <h1 class="text-xl font-bold text-slate-900">Relasi aset</h1>
            <p class="mt-1 text-sm text-slate-600">Menampilkan WO, temuan INSPEKSI, P0, gangguan internal, riwayat gangguan SPS, dan observasi vegetasi yang <strong>persis</strong> menyebut tiang, keypoint, atau ID POHON yang dicari. Tidak ada pencocokan perkiraan; data yang tidak menyebut aset muncul di tab Kualitas Data sebagai data tanpa relasi.</p>
        </div>
    </div>
    <form method="GET" action="{{ route('admin.internal-data.asset') }}" class="pln-workspace-panel">
        <div class="pln-panel-body flex flex-wrap items-end gap-3">
            <label class="block text-xs font-semibold text-slate-700">No. tiang<input type="text" name="no_tiang" value="{{ $noTiang }}" maxlength="64" class="mt-1 block pln-field"></label>
            <label class="block text-xs font-semibold text-slate-700">ID keypoint<input type="number" name="keypoint_id" value="{{ $keypointId }}" min="1" class="mt-1 block pln-field"></label>
            <label class="block text-xs font-semibold text-slate-700">ID POHON<input type="text" name="id_pohon" value="{{ $idPohon }}" maxlength="64" class="mt-1 block pln-field"></label>
        </div>
        <div class="pln-action-row"><button class="pln-btn pln-btn-primary" type="submit">Cari</button><a class="pln-btn" href="{{ route('admin.internal-data.index', ['tab' => 'kualitas']) }}">Kualitas data</a></div>
    </form>
    @forelse ($relations as $group => $items)
        <div class="pln-workspace-panel" data-relation-group="{{ $group }}">
            <div class="pln-panel-title">{{ mb_strtoupper($group) }} ({{ count($items) }})</div>
            <div class="pln-panel-body text-sm">
                @forelse ($items as $item)
                    <div class="border-b border-slate-100 py-1">@if ($item['url'])<a class="text-blue-700 hover:underline" href="{{ $item['url'] }}">{{ $item['label'] }}</a>@else{{ $item['label'] }}@endif <span class="text-xs text-slate-500">{{ $item['detail'] }}</span></div>
                @empty
                    <span class="text-slate-500">Tidak ada.</span>
                @endforelse
            </div>
        </div>
    @empty
        <p class="text-sm text-slate-500">Isi salah satu kolom pencarian.</p>
    @endforelse
</div>
@endsection
