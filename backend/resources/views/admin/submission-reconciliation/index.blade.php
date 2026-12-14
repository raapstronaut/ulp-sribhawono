@extends('layouts.admin')

@section('title', 'Rekonsiliasi Kiriman')

@section('content')
@php
    $tz = \App\Services\ShiftService::TIMEZONE;
    $fmt = fn ($dt) => $dt ? \Illuminate\Support\Carbon::parse($dt)->timezone($tz)->format('d/m/Y H:i:s').' WIB' : '-';
    $typeTone = ['INSPEKSI' => 'indigo', 'LAPORAN_WO' => 'blue', 'TEMUAN_PASILA' => 'amber'];
@endphp
<div class="mx-auto max-w-7xl space-y-6">
    <x-admin.page-header
        section="Pengaturan & Admin"
        title="Rekonsiliasi Kiriman"
        state="live"
        description="Cari client_request_id kiriman HP yang statusnya tidak pasti: INSPEKSI, laporan WO (APKUK, ROW, HARSUS, P0), temuan PASILA, permintaan limpahan, serta P0 lapangan dan temuan P0 tidak tuntas (bila migrasi WP-03 diterapkan). Diterima tidak berarti sudah diverifikasi. Halaman ini hanya membaca data."
    />

    <x-admin.notice tone="info" title="Cara membaca hasil.">
        Pencarian exact (bukan sebagian). Kunci unik per jenis kiriman, bukan lintas jenis, sehingga satu kunci dapat muncul di lebih dari satu jenis.
        Halaman ini tidak membuat kiriman pengganti, tidak mengubah status, dan tidak menghapus apa pun; tindak lanjut memakai halaman detail yang ditautkan.
    </x-admin.notice>

    <x-admin.panel flush title="Cari kiriman">
        <x-admin.filter-bar :action="route('admin.submission-reconciliation.index')" :reset-url="route('admin.submission-reconciliation.index')" :active="$key !== ''" button-label="Cari">
            <x-admin.filter-input name="client_request_id" label="client_request_id" :value="$key" placeholder="Contoh: 3b1f2c4d-5e6f-4a7b-8c9d-0e1f2a3b4c5d" />
        </x-admin.filter-bar>
        @if ($error)
            <div class="p-4"><x-admin.notice tone="warning" title="Kunci tidak valid.">{{ $error }}</x-admin.notice></div>
        @endif
    </x-admin.panel>

    @if ($results !== null)
        @if ($results === [])
            <x-admin.notice tone="warning" title="Tidak ditemukan.">
                Belum ada kiriman INSPEKSI, laporan WO, temuan PASILA, limpahan, atau P0 lapangan dengan client_request_id <span class="font-mono">{{ $key }}</span> pada saat pencarian ini.
                Ini <strong>bukan bukti</strong> kiriman gagal: permintaan bisa masih diproses, belum tiba, atau memakai kunci berbeda.
                Admin juga tidak dapat menjamin permintaan lama tidak akan tercatat kemudian. Jangan meminta petugas mengirim ulang dengan kunci baru hanya berdasarkan hasil ini;
                minta HP mengulang kiriman dengan kunci dan isi yang sama, lalu cari lagi.
            </x-admin.notice>
        @else
            @if (count($results) > 1)
                <x-admin.notice tone="warning" title="Kunci yang sama ada di {{ count($results) }} jenis kiriman.">
                    Setiap jenis punya ruang kunci sendiri, jadi ini bukan duplikat satu kiriman. Cocokkan jenis kiriman dengan yang dilaporkan petugas.
                </x-admin.notice>
            @endif

            @foreach ($results as $row)
                <x-admin.panel :title="$row['type_label'].' · '.$row['code']" data-submission-type="{{ $row['type'] }}">
                    <dl class="grid grid-cols-1 gap-4 text-sm sm:grid-cols-2 lg:grid-cols-4">
                        <x-admin.detail-item label="client_request_id"><span class="font-mono">{{ $row['client_request_id'] }}</span></x-admin.detail-item>
                        <x-admin.detail-item label="Jenis"><x-admin.status-badge :tone="$typeTone[$row['type']] ?? 'slate'">{{ $row['type_label'] }}</x-admin.status-badge>@if ($row['work_type']) <span class="text-xs text-slate-500">{{ $row['work_type'] }}</span>@endif</x-admin.detail-item>
                        <x-admin.detail-item label="ID / kode"><span class="font-mono text-xs">{{ $row['record_id'] }}</span><div>{{ $row['code'] }}</div></x-admin.detail-item>
                        <x-admin.detail-item label="Status penerimaan"><x-admin.status-badge tone="emerald">{{ $row['acceptance'] }}</x-admin.status-badge></x-admin.detail-item>
                        <x-admin.detail-item label="Akun pengirim">{{ $row['sender_user'] }}</x-admin.detail-item>
                        <x-admin.detail-item label="Tim pengirim">{{ $row['sender_team'] }}</x-admin.detail-item>
                        <x-admin.detail-item label="Diterima server">{{ $fmt($row['received_at']) }}</x-admin.detail-item>
                        <x-admin.detail-item label="Record media">
                            {{ $row['media']['records'] }} record
                            @if ($row['media']['check'] !== null)
                                @php $c = $row['media']['check']; @endphp
                                <div class="mt-1 text-xs font-normal" data-file-check>
                                    File ada: {{ $c['present'] }} · hilang: {{ $c['missing'] }} · gagal diperiksa: {{ $c['failed'] }}@if ($c['unchecked'] > 0) · tidak diperiksa (batas {{ $maxFileChecks }}): {{ $c['unchecked'] }}@endif
                                </div>
                            @endif
                        </x-admin.detail-item>
                    </dl>

                    <div class="mt-4">
                        <div class="text-xs text-slate-500">Status operasional saat ini</div>
                        <ul class="mt-1 list-disc pl-5 text-sm text-slate-800">
                            @foreach ($row['status'] as $line)
                                <li>{{ $line }}</li>
                            @endforeach
                        </ul>
                    </div>

                    @foreach ($row['notes'] as $note)
                        <div class="mt-3"><x-admin.notice tone="warning">{{ $note }}</x-admin.notice></div>
                    @endforeach

                    <div class="mt-4 flex flex-wrap gap-3 text-sm">
                        @foreach ($row['links'] as $link)
                            <a href="{{ $link['url'] }}" class="font-semibold text-blue-600 hover:text-blue-800">{{ $link['label'] }}</a>
                        @endforeach
                    </div>
                </x-admin.panel>
            @endforeach

            <x-admin.panel title="Pemeriksaan file foto (opsional)">
                <p class="text-xs leading-relaxed text-slate-600">
                    "Record media" berarti baris data foto tercatat. Pemeriksaan ini hanya mengecek apakah file fisiknya ada di penyimpanan (tanpa mengunduh isi, maksimal {{ $maxFileChecks }} file per pencarian).
                    Hasil "ada" bukan verifikasi integritas isi (SHA-256 tidak dihitung). Gagal diperiksa berarti penyimpanan tidak dapat diakses saat itu, bukan bukti file hilang.
                </p>
                @if ($checkFiles)
                    <p class="mt-2 text-xs font-semibold text-slate-700">Hasil pemeriksaan file ditampilkan pada setiap kiriman di atas.</p>
                @else
                    <form method="GET" action="{{ route('admin.submission-reconciliation.index') }}" class="mt-3" data-loading-form>
                        <input type="hidden" name="client_request_id" value="{{ $key }}">
                        <input type="hidden" name="check_files" value="1">
                        <x-admin.button variant="secondary" size="sm" type="submit">Periksa keberadaan file foto</x-admin.button>
                    </form>
                @endif
            </x-admin.panel>
        @endif
    @endif
</div>
@endsection
