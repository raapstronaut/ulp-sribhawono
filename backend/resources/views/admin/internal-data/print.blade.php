<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>{{ $title }} {{ $from }} s.d. {{ $to }}</title>
    <style>
        body { font-family: Arial, sans-serif; font-size: 10px; color: #0f172a; margin: 16px; }
        h1 { font-size: 14px; margin: 0 0 4px; }
        p { margin: 0 0 8px; color: #475569; }
        table { border-collapse: collapse; width: 100%; }
        th, td { border: 1px solid #cbd5e1; padding: 3px 4px; text-align: left; vertical-align: top; }
        th { background: #f1f5f9; }
        .no-print { margin-bottom: 8px; }
        @media print { .no-print { display: none; } @page { size: A4 landscape; margin: 10mm; } }
    </style>
</head>
<body>
    <div class="no-print"><button type="button" onclick="window.print()">Cetak / Simpan sebagai PDF</button></div>
    <h1>PLN ULP Sribhawono — {{ $title }}</h1>
    <p>Periode {{ $from }} s.d. {{ $to }} (WIB) · dicetak {{ $printedAt }} · {{ count($rows) }} baris @if ($truncated) · {{ $truncated }} baris lain tidak dicetak, gunakan CSV/Excel @endif</p>
    <table data-print-table>
        <thead><tr>@foreach ($header as $h)<th>{{ $h }}</th>@endforeach</tr></thead>
        <tbody>
            @forelse ($rows as $row)
                <tr>@foreach ($row as $cell)<td>{{ $cell }}</td>@endforeach</tr>
            @empty
                <tr><td colspan="{{ max(1, count($header)) }}">Tidak ada data pada periode ini.</td></tr>
            @endforelse
        </tbody>
    </table>
</body>
</html>
