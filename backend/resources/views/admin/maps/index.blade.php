@extends('layouts.admin')

@section('content')
<div class="mx-auto max-w-[1600px] space-y-4" id="maps-page">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <h1 class="text-2xl font-bold text-slate-900">Peta Jaringan</h1>
            <p class="mt-1 text-sm text-slate-500">Monitoring Aset, Keypoint, APKUK dan rekap Gangguan — ULP Sribawono</p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <button id="maps-legend-open" type="button" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50">Legenda</button>
            <button id="maps-fit" type="button" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50">Lihat Titik Penyulang</button>
            <button id="maps-refresh" type="button" class="rounded-lg bg-blue-700 px-3 py-2 text-sm font-semibold text-white hover:bg-blue-800">Segarkan Data</button>
        </div>
    </div>

    <div class="grid grid-cols-2 gap-3 lg:grid-cols-5" aria-label="Ringkasan lokasi seluruh ULP">
        <div class="rounded-xl border border-slate-200 bg-white p-3 shadow-sm"><p class="text-xs text-slate-500">Aset dengan GPS valid (ULP)</p><p id="maps-stat-asset" class="mt-1 text-xl font-bold text-slate-800">—</p><p id="maps-asset-summary" class="text-xs text-slate-500"></p></div>
        <div class="rounded-xl border border-slate-200 bg-white p-3 shadow-sm"><p class="text-xs text-slate-500">Keypoint terpetakan (ULP)</p><p id="maps-stat-keypoint" class="mt-1 text-xl font-bold text-blue-700">—</p></div>
        <div class="rounded-xl border border-slate-200 bg-white p-3 shadow-sm"><p class="text-xs text-slate-500">APKUK terpetakan (ULP)</p><p id="maps-stat-apkuk" class="mt-1 text-xl font-bold text-violet-700">—</p></div>
        <div class="rounded-xl border border-slate-200 bg-white p-3 shadow-sm"><p class="text-xs text-slate-500">Gangguan (seluruh ULP)</p><p id="maps-stat-gangguan" class="mt-1 text-xl font-bold text-rose-700">—</p></div>
        <div class="rounded-xl border border-slate-200 bg-white p-3 shadow-sm"><p class="text-xs text-slate-500">Marker ditampilkan</p><p id="maps-stat-visible" class="mt-1 text-xl font-bold text-slate-800">—</p></div>
    </div>

    <div class="rounded-xl border border-slate-200 bg-white shadow-sm">
        <div class="grid grid-cols-1 gap-3 border-b border-slate-200 bg-slate-50 p-4 md:grid-cols-2 xl:grid-cols-5">
            <div class="xl:col-span-2">
                <label for="maps-search" class="mb-1 block text-xs font-bold text-slate-600">Cari Nama / No. Tiang / ID</label>
                <input id="maps-search" type="search" autocomplete="off" placeholder="Contoh: BRAJADEWA / F.REOG.001" class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2.5 text-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-100">
            </div>
            <div>
                <label for="maps-penyulang-filter" class="mb-1 block text-xs font-bold text-slate-600">Penyulang</label>
                <select id="maps-penyulang-filter" class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2.5 text-sm"><option value="">Pilih Penyulang</option></select>
            </div>
            <div>
                <label for="maps-jenis-filter" class="mb-1 block text-xs font-bold text-slate-600">Jenis Keypoint</label>
                <select id="maps-jenis-filter" class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2.5 text-sm"><option value="">Semua Jenis</option></select>
            </div>
            <div class="flex items-end">
                <button id="maps-reset-filter" type="button" class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2.5 text-sm font-semibold text-slate-700 hover:bg-blue-50">Reset Semua Filter</button>
            </div>
        </div>

        <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-200 p-3">
            <div class="flex flex-wrap gap-x-5 gap-y-2 text-sm text-slate-700">
                <label class="flex cursor-pointer items-center gap-2"><input id="maps-layer-pole" type="checkbox" checked class="accent-slate-700"> <span>Tiang TM</span></label>
                <label class="flex cursor-pointer items-center gap-2"><input id="maps-layer-transformer" type="checkbox" checked class="accent-cyan-700"> <span>Gardu</span></label>
                <label class="flex cursor-pointer items-center gap-2"><input id="maps-layer-keypoint" type="checkbox" checked class="accent-blue-700"> <span>Keypoint</span></label>
                <label class="flex cursor-pointer items-center gap-2"><input id="maps-layer-jtm" type="checkbox" checked class="accent-blue-700"> <span>Jaringan JTM</span></label>
                <label class="flex cursor-pointer items-center gap-2"><input id="maps-layer-apkuk" type="checkbox" class="accent-violet-700"> <span>APKUK</span></label>
                <label class="flex cursor-pointer items-center gap-2"><input id="maps-layer-incident" type="checkbox" class="accent-rose-700"> <span>Gangguan internal</span></label>
                <label class="flex cursor-pointer items-center gap-2 text-xs"><input id="maps-incident-validated" type="checkbox" class="accent-rose-700"> <span>hanya tervalidasi TL</span></label>
                <label class="flex cursor-pointer items-center gap-2"><input id="maps-layer-internal-asset" type="checkbox" class="accent-teal-700"> <span>Aset internal TL</span></label>
            </div>
            <p id="maps-filter-status" class="text-xs font-medium text-slate-500" role="status" aria-live="polite">Memuat data...</p>
        </div>

        <p class="border-b border-slate-200 px-4 py-2 text-xs text-slate-600">Pilih penyulang terlebih dahulu untuk menampilkan titik dan daftar data. Titik aset belum merupakan master terverifikasi.</p>
        <div class="flex flex-wrap items-center gap-4 border-b border-slate-200 px-4 py-2 text-xs text-slate-600">
            <span>JTM: <strong id="maps-jtm-visible">0</strong> segmen ditampilkan</span>
            <span id="maps-jtm-summary"></span>
            <span><span class="mr-1 inline-block w-6 align-middle" style="border-top:3px solid #2563eb"></span>SUTM</span>
            <span><span class="mr-1 inline-block w-6 align-middle" style="border-top:3px dashed #d97706"></span>SKUTM</span>
            <span><span class="mr-1 inline-block w-6 align-middle" style="border-top:3px dotted #9333ea"></span>SKTM</span>
            <span>Garis sumber, bukan konektivitas listrik terverifikasi.</span>
        </div>
        <div class="grid grid-cols-1 lg:grid-cols-[minmax(0,1fr)_340px]">
            <div class="relative min-w-0">
                <div id="admin-network-map" data-endpoint="{{ route('admin.maps.data') }}" class="h-[560px] w-full" aria-label="Peta lokasi jaringan distribusi"></div>
                <div id="maps-select-prompt" class="pointer-events-none absolute inset-x-4 top-4 z-[450] mx-auto max-w-md rounded-lg border border-blue-200 bg-white p-4 text-center text-sm font-semibold text-blue-800 shadow">Pilih penyulang terlebih dahulu untuk menampilkan data peta.</div>
                <p id="maps-updated" class="absolute bottom-3 left-3 z-[400] max-w-[60%] rounded-md bg-white/95 px-2 py-1 text-[11px] text-slate-600 shadow">Memuat...</p>
            </div>

            <div class="flex min-h-[420px] flex-col border-t border-slate-200 bg-white lg:h-[560px] lg:border-l lg:border-t-0">
                <div class="flex border-b border-slate-200" role="tablist" aria-label="Jenis daftar data">
                    <button id="maps-tab-locations" type="button" role="tab" aria-selected="true" class="flex-1 border-b-2 border-blue-600 px-3 py-3 text-sm font-bold text-blue-700">Titik di Peta</button>
                    <button id="maps-tab-gangguan" type="button" role="tab" aria-selected="false" class="flex-1 border-b-2 border-transparent px-3 py-3 text-sm font-semibold text-slate-600">Daftar Gangguan</button>
                    <button id="maps-tab-issues" type="button" role="tab" aria-selected="false" class="flex-1 border-b-2 border-transparent px-3 py-3 text-sm font-semibold text-slate-600">Koordinat Invalid</button>
                </div>
                <div class="border-b border-slate-100 px-3 py-2 text-xs text-slate-500" id="maps-list-caption">Klik nama untuk menuju lokasi dan membuka detail.</div>
                <div id="maps-results" class="min-h-0 flex-1 space-y-2 overflow-y-auto p-3" role="list"></div>
                <button id="maps-load-more" type="button" class="hidden border-t border-slate-200 px-3 py-3 text-sm font-semibold text-blue-700 hover:bg-blue-50">Tampilkan Lebih Banyak</button>
            </div>
        </div>

        <dialog id="maps-legend-dialog" aria-labelledby="maps-legend-title" class="m-auto w-[min(92vw,560px)] max-h-[85vh] overflow-auto rounded-lg border border-slate-300 bg-white p-0 shadow-xl" style="margin:auto;max-width:92vw;width:560px;">
            <div class="flex items-center justify-between bg-blue-700 px-4 py-3 text-white">
                <h2 id="maps-legend-title" class="text-base font-semibold">Legenda Peta Jaringan</h2>
                <button id="maps-legend-close" type="button" aria-label="Tutup legenda" class="rounded px-3 py-1 text-xl text-white">&times;</button>
            </div>
            <div class="grid grid-cols-2 gap-3 p-4 sm:grid-cols-3">
                <div class="overflow-hidden rounded-md border border-slate-200 text-center"><div class="flex h-16 items-center justify-center"><svg aria-hidden="true" viewBox="0 0 24 24" width="28" height="28" style="color:#dc2626"><path d="M12 3v18M5 9h14M8 5v4M16 5v4" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" fill="none"/></svg></div><div class="border-t border-slate-200 bg-slate-50 p-2 text-xs font-semibold text-slate-700">Tiang TM</div></div>
                <div class="overflow-hidden rounded-md border border-slate-200 text-center"><div class="flex h-16 items-center justify-center"><svg aria-hidden="true" viewBox="0 0 24 24" width="28" height="28" style="color:#15803d"><rect x="5" y="3" width="14" height="16" rx="2" fill="none" stroke="currentColor" stroke-width="2"/><path d="M8 7h8M8 11h8M8 19v3M16 19v3" stroke="currentColor" stroke-width="2"/><circle cx="12" cy="15" r="2" fill="currentColor"/></svg></div><div class="border-t border-slate-200 bg-slate-50 p-2 text-xs font-semibold text-slate-700">Gardu</div></div>
                <div class="overflow-hidden rounded-md border border-slate-200 text-center"><div class="flex h-16 items-center justify-center"><svg aria-hidden="true" viewBox="0 0 24 24" width="28" height="28" style="color:#2563eb"><circle cx="12" cy="12" r="6" fill="currentColor" stroke="white" stroke-width="1.5"/></svg></div><div class="border-t border-slate-200 bg-slate-50 p-2 text-xs font-semibold text-slate-700">Recloser</div></div>
                <div class="overflow-hidden rounded-md border border-slate-200 text-center"><div class="flex h-16 items-center justify-center"><svg aria-hidden="true" viewBox="0 0 24 24" width="28" height="28" style="color:#f59e0b"><circle cx="12" cy="12" r="6" fill="currentColor" stroke="white" stroke-width="1.5"/></svg></div><div class="border-t border-slate-200 bg-slate-50 p-2 text-xs font-semibold text-slate-700">LBSM</div></div>
                <div class="overflow-hidden rounded-md border border-slate-200 text-center"><div class="flex h-16 items-center justify-center"><svg aria-hidden="true" viewBox="0 0 24 24" width="28" height="28" style="color:#16a34a"><circle cx="12" cy="12" r="6" fill="currentColor" stroke="white" stroke-width="1.5"/></svg></div><div class="border-t border-slate-200 bg-slate-50 p-2 text-xs font-semibold text-slate-700">FCO</div></div>
                <div class="overflow-hidden rounded-md border border-slate-200 text-center"><div class="flex h-16 items-center justify-center"><svg aria-hidden="true" viewBox="0 0 24 24" width="28" height="28" style="color:#7c3aed"><circle cx="12" cy="12" r="6" fill="currentColor" stroke="white" stroke-width="1.5"/></svg></div><div class="border-t border-slate-200 bg-slate-50 p-2 text-xs font-semibold text-slate-700">APKUK</div></div>
                <div class="overflow-hidden rounded-md border border-slate-200 text-center"><div class="flex h-16 items-center justify-center"><svg aria-hidden="true" viewBox="0 0 24 24" width="28" height="28" style="color:#db2777"><circle cx="12" cy="12" r="6" fill="currentColor" stroke="white" stroke-width="1.5"/></svg></div><div class="border-t border-slate-200 bg-slate-50 p-2 text-xs font-semibold text-slate-700">APKUK menunggu rekonsiliasi</div></div>
                <div class="overflow-hidden rounded-md border border-slate-200 text-center"><div class="flex h-16 items-center justify-center"><svg aria-hidden="true" viewBox="0 0 24 24" width="28" height="28" style="color:#e11d48"><circle cx="12" cy="12" r="6" fill="currentColor" stroke="white" stroke-width="1.5"/></svg></div><div class="border-t border-slate-200 bg-slate-50 p-2 text-xs font-semibold text-slate-700">Gangguan internal tervalidasi</div></div>
                <div class="overflow-hidden rounded-md border border-slate-200 text-center"><div class="flex h-16 items-center justify-center"><svg aria-hidden="true" viewBox="0 0 24 24" width="28" height="28" style="color:#f97316"><circle cx="12" cy="12" r="6" fill="currentColor" stroke="white" stroke-width="1.5"/></svg></div><div class="border-t border-slate-200 bg-slate-50 p-2 text-xs font-semibold text-slate-700">Gangguan internal belum tervalidasi</div></div>
                <div class="overflow-hidden rounded-md border border-slate-200 text-center"><div class="flex h-16 items-center justify-center"><svg aria-hidden="true" viewBox="0 0 24 24" width="28" height="28" style="color:#64748b"><circle cx="12" cy="12" r="6" fill="currentColor" stroke="white" stroke-width="1.5"/></svg></div><div class="border-t border-slate-200 bg-slate-50 p-2 text-xs font-semibold text-slate-700">Keypoint lain</div></div>
            </div>
            <p class="px-4 pb-4 text-xs text-slate-500">Simbol aset menunjukkan jenis inventaris sumber, bukan status aktif atau verifikasi teknis.</p>
        </dialog>
        <div class="border-t border-slate-100 px-4 py-3 text-xs text-amber-800">
            <strong>Catatan data:</strong> Riwayat gangguan SPS belum menyimpan koordinat, jadi hanya tampil sebagai daftar, bukan marker. Laporan gangguan internal POSKO yang memiliki koordinat sah dapat ditampilkan lewat layer "Gangguan internal" (default mati; laporan ditolak TL tidak ditampilkan). Tidak ada pelacakan GPS langsung. APKUK yang tidak mempunyai koordinat atau sudah menjadi histori juga tidak ditampilkan sebagai marker. Titik dengan koordinat bernilai 0 atau di luar wilayah operasional ULP tidak dipetakan dan tidak memengaruhi batas tampilan peta; daftarnya ada di tab Koordinat Invalid, dan nilai aslinya di database dan sumber tidak diubah. APKUK yang tidak lagi ada di sumber terbaru tampil merah muda dengan tanda "menunggu rekonsiliasi" dan tidak dihitung sebagai APKUK aktif, sampai muncul kembali atau diarsipkan di <a href="{{ route('admin.apkuk-reconciliation.index') }}" class="font-semibold underline">Antrean Rekonsiliasi APKUK</a>.
        </div>
    </div>
</div>
@endsection
