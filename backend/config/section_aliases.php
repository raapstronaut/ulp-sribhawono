<?php

/*
| Alias Section (nama Section di sumber APKUK → nama Section di SECTION_PIC_RAW), dibaca
| App\Services\Apkuk\SectionAliasRegistry.
|
| Prinsip:
| - Data sumber SPS tidak diubah; alias hanya dipakai saat mencari Posko PIC.
| - Setiap alias dibatasi satu penyulang; tidak ada fuzzy matching otomatis.
| - Hanya status VERIFIED yang memiliki `approval` lengkap (by, at, reference) yang dipakai untuk
|   penugasan. USULAN hanya tampil di pratinjau (`php artisan section-aliases:preview`).
| - Alias ambigu (penyulang + alias sama, target berbeda), alias yang sudah merupakan Section sah,
|   atau target yang tidak ada pada penyulang tersebut ditahan dan tidak pernah dipakai.
|
| Mengubah USULAN → VERIFIED hanya setelah konfirmasi tertulis PLN; isi approval dengan nama
| pemberi konfirmasi, tanggal, dan nomor/rujukan dokumen.
*/

return [
    'aliases' => [
        [
            'penyulang' => 'REOG',
            'alias' => 'REC BRAJA DEWA',
            'canonical' => 'RECLOSER BRAJA DEWA',
            'status' => 'USULAN',
            'provenance' => [
                'APKUK SPS (section): "REC BRAJA DEWA" pada penyulang REOG — 140 baris BELUM EKSEKUSI',
                'SECTION_PIC_RAW baris 45: "RECLOSER BRAJA DEWA", penyulang REOG, POSKO PIC WAY JEPARA',
                'Keypoint REOG RECLOSER: "REC BRAJADEWA" (-5.2307700, 105.7512700)',
                'Pola: seluruh baris recloser di SECTION_PIC_RAW berawalan "RECLOSER", APKUK memakai "REC"',
            ],
            'approval' => null,
        ],
        [
            'penyulang' => 'REOG',
            'alias' => 'REC ULP SBW',
            'canonical' => 'RECLOSER ULP SBW',
            'status' => 'USULAN',
            'provenance' => [
                'APKUK SPS (section): "REC ULP SBW" pada penyulang REOG — 125 baris, seluruhnya kebutuhan 0',
                'SECTION_PIC_RAW: "RECLOSER ULP SBW", penyulang REOG, POSKO PIC SRIBHAWONO',
                'Keypoint REOG RECLOSER: "REC ULP SBW"',
            ],
            'approval' => null,
        ],
        [
            'penyulang' => 'KUNINGAN 2',
            'alias' => 'REC SUKRI BALAK',
            'canonical' => 'RECLOSER SUKRI BALAK',
            'status' => 'USULAN',
            'provenance' => [
                'APKUK SPS (section): "REC SUKRI BALAK" pada penyulang KUNINGAN 2 — 65 baris, 13 BELUM EKSEKUSI',
                'SECTION_PIC_RAW baris 35: "RECLOSER SUKRI BALAK", penyulang KUNINGAN 2, POSKO PIC PUGUNG',
                'Catatan: 3 baris APKUK "REC SUKRI BALAK" di penyulang BEDANA TIDAK tercakup alias ini',
            ],
            'approval' => null,
        ],
        [
            'penyulang' => 'BEDANA',
            'alias' => 'REC SIMPANG PUGUNG',
            'canonical' => 'RECLOSER SIMPANG PUGUNG',
            'status' => 'USULAN',
            'provenance' => [
                'APKUK SPS (section): "REC SIMPANG PUGUNG" pada penyulang BEDANA — 201 baris, 85 BELUM EKSEKUSI',
                'SECTION_PIC_RAW baris 13: "RECLOSER SIMPANG PUGUNG", penyulang BEDANA, POSKO PIC PUGUNG',
                'Keypoint BEDANA RECLOSER: "REC SIMPANG PUGUNG" (-5.3137810, 105.5619020)',
                'Catatan: baris APKUK di penyulang KUNINGAN 2 dan PAYUNG TIDAK tercakup alias ini',
            ],
            'approval' => null,
        ],
    ],
];
