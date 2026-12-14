@extends('layouts.admin')

@section('title', $report->code)

@section('content')
@php
    $R = \App\Models\IncidentReport::class;
    $wib = fn ($at) => \App\Models\IncidentReport::wib($at) ?? '—';
    $tone = ['MENUNGGU' => 'bg-amber-100 text-amber-800', 'PERLU_KOREKSI' => 'bg-orange-100 text-orange-800', 'DISETUJUI' => 'bg-emerald-100 text-emerald-800', 'DITOLAK' => 'bg-red-100 text-red-800'];
    $status = $report->validation_status;
    $cell = fn ($v) => ! is_scalar($v) ? '—' : (is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}/', $v) ? \App\Models\IncidentReport::wib(\Carbon\CarbonImmutable::parse($v)) : $v);
    $values = [
        'penyulang_id' => $report->penyulang_id, 'apkt_number' => $report->apkt_number, 'occurred_at' => $local($report->occurred_at),
        'recovered_at' => $local($report->recovered_at), 'no_tiang' => $report->no_tiang, 'keypoint_id' => $report->keypoint_id,
        'asset_label' => $report->asset_label, 'latitude' => $report->latitude, 'longitude' => $report->longitude, 'cause_code' => $report->cause_code,
        'cause_note' => $report->cause_note, 'description' => $report->description, 'actions_taken' => $report->actions_taken,
    ];
@endphp
<div class="mx-auto max-w-6xl space-y-4 pb-12">
    @if (session('status'))<div class="rounded-lg border border-emerald-200 bg-emerald-50 p-3 text-sm text-emerald-900">{{ session('status') }}</div>@endif
    @if ($errors->any())<div class="rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800">@foreach ($errors->all() as $e)<div>{{ $e }}</div>@endforeach</div>@endif

    <div class="pln-workspace-panel">
        <div class="pln-panel-title">OPERASI / LAPORAN GANGGUAN / DETAIL</div>
        <div class="pln-panel-body">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <div class="mb-2 flex flex-wrap gap-2 text-[10px] font-bold uppercase">
                        <span class="rounded bg-blue-600 px-2 py-1 text-white">INTERNAL</span>
                        <span class="rounded border border-slate-300 px-2 py-1 text-slate-700">{{ $report->entry_channel === 'ADMIN' ? 'Entri cadangan TL (Web Admin)' : 'Aplikasi POSKO' }}</span>
                        <span class="rounded px-2 py-1 {{ $tone[$status] ?? '' }}" data-incident-validation="{{ $status }}">{{ $report->validationLabel() }}</span>
                        <span class="rounded px-2 py-1 {{ $report->recovery_status === 'PULIH' ? 'bg-emerald-50 text-emerald-800' : 'bg-red-50 text-red-800' }}" data-incident-recovery="{{ $report->recovery_status }}">{{ $report->recoveryLabel() }}</span>
                    </div>
                    <h1 class="text-xl font-bold text-slate-900">{{ $report->code }}</h1>
                    <p class="mt-1 text-sm text-slate-600">{{ $report->posko?->nama_posko }} · {{ $report->penyulang?->nama_penyulang }}{{ $report->section_name ? ' · '.$report->section_name : '' }}</p>
                </div>
                <a href="{{ route('admin.incidents.index') }}" class="pln-btn">Kembali</a>
            </div>
            <p class="mt-3 text-xs text-slate-500">Disetujui TL ≠ sudah pulih. Validasi TL adalah default development, bukan prosedur resmi PLN. Tidak ada WO otomatis dari laporan gangguan.</p>
        </div>
    </div>

    <div class="grid gap-4 md:grid-cols-2">
        <div class="pln-workspace-panel">
            <div class="pln-panel-title">WAKTU</div>
            <dl class="pln-panel-body grid grid-cols-2 gap-2 text-sm">
                <dt class="text-slate-500">Kejadian</dt><dd data-incident-occurred>{{ $wib($report->occurred_at) }}</dd>
                <dt class="text-slate-500">Pulih</dt><dd>{{ $wib($report->recovered_at) }}</dd>
                <dt class="text-slate-500">Durasi (dihitung)</dt><dd data-incident-duration>{{ $report->durationLabel() ?? 'Belum pulih' }}</dd>
                <dt class="text-slate-500">Diterima server</dt><dd>{{ $wib($report->received_at) }}</dd>
                <dt class="text-slate-500">Divalidasi</dt><dd>{{ $wib($report->validated_at) }} {{ $report->validatedBy?->name ? '· '.$report->validatedBy->name : '' }}</dd>
            </dl>
        </div>
        <div class="pln-workspace-panel">
            <div class="pln-panel-title">LOKASI &amp; ASET</div>
            <dl class="pln-panel-body grid grid-cols-2 gap-2 text-sm">
                <dt class="text-slate-500">No. tiang</dt><dd>{{ $report->no_tiang ?? 'Tidak diketahui' }}</dd>
                <dt class="text-slate-500">Keypoint</dt><dd>{{ $report->keypoint_id ? '#'.$report->keypoint_id : 'Tidak ditautkan' }}</dd>
                <dt class="text-slate-500">Label aset</dt><dd>{{ $report->asset_label ?? '—' }}</dd>
                <dt class="text-slate-500">Koordinat</dt><dd>{{ $report->latitude !== null ? $report->latitude.', '.$report->longitude : 'Tidak ada' }}</dd>
                <dt class="text-slate-500">Nomor APKT</dt><dd>{{ $report->apkt_number ?? 'Belum ada' }}</dd>
                <dt class="text-slate-500">Riwayat SPS terkait</dt><dd>{{ $report->linked_gangguan_id ?? 'Tidak ditautkan' }}</dd>
                <dt class="text-slate-500">WO tindak lanjut</dt><dd>@if ($report->followUpWorkOrder)<a class="text-blue-700 hover:underline" href="{{ route('admin.work-orders.show', $report->followUpWorkOrder) }}">{{ $report->followUpWorkOrder->code }}</a>@else — @endif</dd>
            </dl>
        </div>
    </div>

    <div class="pln-workspace-panel">
        <div class="pln-panel-title">URAIAN</div>
        <div class="pln-panel-body space-y-2 text-sm">
            <p><span class="font-semibold">Penyebab:</span> {{ $report->cause_code ? (\App\Models\ReferenceCode::labelFor('INCIDENT_CAUSE', $report->cause_code) ?? $report->cause_code) : 'Belum diketahui' }}{{ $report->cause_note ? ' — '.$report->cause_note : '' }}</p>
            <p class="whitespace-pre-line">{{ $report->description }}</p>
            @if ($report->actions_taken)<p class="whitespace-pre-line"><span class="font-semibold">Tindakan:</span> {{ $report->actions_taken }}</p>@endif
            @if ($report->validation_note)<p class="rounded bg-slate-50 p-2 text-xs"><span class="font-semibold">Catatan TL:</span> {{ $report->validation_note }}</p>@endif
        </div>
    </div>

    @if ($duplicates['internal']->isNotEmpty() || $duplicates['legacy']->isNotEmpty())
        <div class="pln-workspace-panel border-amber-300" data-incident-duplicates>
            <div class="pln-panel-title">KEMUNGKINAN DUPLIKAT — TINJAU, TIDAK DIGABUNG OTOMATIS</div>
            <div class="pln-panel-body space-y-1 text-sm">
                @foreach ($duplicates['internal'] as $d)
                    <div>Internal <a class="text-blue-700 hover:underline" href="{{ route('admin.incidents.show', $d) }}">{{ $d->code }}</a> · {{ $wib($d->occurred_at) }} · APKT {{ $d->apkt_number ?? '—' }} · {{ $d->validationLabel() }}</div>
                @endforeach
                @foreach ($duplicates['legacy'] as $g)
                    <div data-duplicate-legacy="{{ $g->id_gangguan }}">SPS <span class="font-mono">{{ $g->id_gangguan }}</span> · {{ $g->tanggal_kejadian }} {{ $g->lepas }} · {{ $g->penyulang }} · {{ $g->penyebab ?? 'penyebab tidak tercatat' }}</div>
                @endforeach
            </div>
        </div>
    @endif

    <div class="pln-workspace-panel">
        <div class="pln-panel-title">FOTO ({{ $report->media->count() }})</div>
        <div class="pln-panel-body flex flex-wrap gap-3">
            @forelse ($report->media as $m)
                <a href="{{ route('admin.incidents.media', $m->id) }}" target="_blank" class="block w-36 text-xs"><img src="{{ route('admin.incidents.media', $m->id) }}" alt="{{ $m->photo_type }}" class="h-28 w-36 rounded border object-cover" loading="lazy"><span class="text-slate-600">{{ \App\Models\IncidentReportMedia::TYPE_LABELS[$m->photo_type] ?? $m->photo_type }}</span></a>
            @empty
                <span class="text-sm text-slate-500">Tidak ada foto.</span>
            @endforelse
        </div>
    </div>

    <div class="pln-workspace-panel">
        <div class="pln-panel-title">RIWAYAT STATUS &amp; KOREKSI</div>
        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-slate-200 text-sm" data-incident-history>
                <thead class="bg-slate-50 text-left text-xs font-semibold uppercase text-slate-500"><tr><th class="px-4 py-2">Waktu</th><th class="px-4 py-2">Peristiwa</th><th class="px-4 py-2">Oleh</th><th class="px-4 py-2">Catatan</th><th class="px-4 py-2">Perubahan</th></tr></thead>
                <tbody class="divide-y divide-slate-100">
                    @foreach ($report->events as $e)
                        <tr>
                            <td class="px-4 py-2 text-xs">{{ $wib($e->created_at) }}</td>
                            <td class="px-4 py-2">{{ $e->label() }}</td>
                            <td class="px-4 py-2 text-xs">{{ $e->actor?->name ?? '—' }}</td>
                            <td class="px-4 py-2 text-xs">{{ $e->note ?? '—' }}</td>
                            <td class="px-4 py-2 text-xs">
                                @if (is_array($e->before) && is_array($e->after))
                                    @foreach ($e->after as $k => $val)
                                        @if (($e->before[$k] ?? null) !== $val)<div><span class="font-mono">{{ $k }}</span>: {{ $cell($e->before[$k] ?? null) }} → {{ $cell($val) }}</div>@endif
                                    @endforeach
                                @else — @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>

    <div class="grid gap-4 md:grid-cols-2">
        @if ($status === $R::VALIDATION_MENUNGGU)
            <form method="POST" action="{{ route('admin.incidents.approve', $report) }}" class="pln-workspace-panel">@csrf
                <div class="pln-panel-title">VALIDASI TL</div>
                <div class="pln-panel-body space-y-2"><label class="block text-xs font-semibold text-slate-700">Catatan (opsional)<input type="text" name="note" maxlength="2000" class="mt-1 block w-full pln-field"></label>
                    <label class="inline-flex items-start gap-2 text-xs text-slate-700" data-confirm-distinct><input type="checkbox" name="confirm_distinct" value="1" class="mt-0.5"> Saya sudah memeriksa daftar kemungkinan duplikat dan kejadian ini <strong>berbeda</strong> (tercatat di catatan validasi). Laporan tidak pernah digabung otomatis.</label></div>
                <div class="pln-action-row"><button class="pln-btn pln-btn-primary" type="submit">Setujui (validasi)</button></div>
            </form>
            <form method="POST" action="{{ route('admin.incidents.request-correction', $report) }}" class="pln-workspace-panel">@csrf
                <div class="pln-panel-title">MINTA KOREKSI</div>
                <div class="pln-panel-body"><label class="block text-xs font-semibold text-slate-700">Data yang perlu dikoreksi *<input type="text" name="note" required maxlength="2000" class="mt-1 block w-full pln-field"></label></div>
                <div class="pln-action-row"><button class="pln-btn" type="submit">Minta koreksi</button></div>
            </form>
        @endif
        @if (in_array($status, [$R::VALIDATION_MENUNGGU, $R::VALIDATION_PERLU_KOREKSI], true))
            <form method="POST" action="{{ route('admin.incidents.reject', $report) }}" class="pln-workspace-panel">@csrf
                <div class="pln-panel-title">TOLAK</div>
                <div class="pln-panel-body"><label class="block text-xs font-semibold text-slate-700">Alasan *<input type="text" name="reason" required maxlength="2000" class="mt-1 block w-full pln-field"></label></div>
                <div class="pln-action-row"><button class="pln-btn" type="submit">Tolak laporan</button></div>
            </form>
        @endif
        <form method="POST" action="{{ route('admin.incidents.link-legacy', $report) }}" class="pln-workspace-panel">@csrf
            <div class="pln-panel-title">TAUTKAN KE RIWAYAT SPS (TIDAK MENGUBAH SPS)</div>
            <div class="pln-panel-body space-y-2">
                <label class="block text-xs font-semibold text-slate-700">ID gangguan SPS (kosong = lepas tautan)<input type="text" name="linked_gangguan_id" value="{{ $report->linked_gangguan_id }}" maxlength="100" class="mt-1 block w-full pln-field"></label>
                <label class="block text-xs font-semibold text-slate-700">Alasan *<input type="text" name="note" required maxlength="2000" class="mt-1 block w-full pln-field"></label>
            </div>
            <div class="pln-action-row"><button class="pln-btn" type="submit">Simpan tautan</button></div>
        </form>
        @if ($status === $R::VALIDATION_DISETUJUI)
            <form method="POST" action="{{ route('admin.incidents.follow-up', $report) }}" class="pln-workspace-panel">@csrf
                <div class="pln-panel-title">TINDAK LANJUT</div>
                <div class="pln-panel-body space-y-2">
                    <p class="text-xs text-slate-600">Buat WO lewat menu WO yang ada (manual Admin), lalu tautkan kodenya di sini.</p>
                    <label class="block text-xs font-semibold text-slate-700">Kode WO *<input type="text" name="work_order_code" required maxlength="40" class="mt-1 block w-full pln-field"></label>
                    <label class="block text-xs font-semibold text-slate-700">Catatan<input type="text" name="note" maxlength="2000" class="mt-1 block w-full pln-field"></label>
                </div>
                <div class="pln-action-row"><button class="pln-btn" type="submit">Tautkan WO</button></div>
            </form>
        @endif
    </div>

    @if (in_array($status, [$R::VALIDATION_MENUNGGU, $R::VALIDATION_PERLU_KOREKSI], true))
        <form method="POST" action="{{ route('admin.incidents.correct', $report) }}" class="pln-workspace-panel" data-incident-correct>@csrf
            <div class="pln-panel-title">KOREKSI OLEH TL (TERCATAT DI RIWAYAT)</div>
            <div class="pln-panel-body space-y-3">
                @include('admin.incidents._fields', ['values' => $values])
                <label class="block text-xs font-semibold text-slate-700">Catatan koreksi *<input type="text" name="note" required maxlength="2000" class="mt-1 block w-full pln-field"></label>
            </div>
            <div class="pln-action-row"><button class="pln-btn pln-btn-primary" type="submit">Simpan koreksi</button></div>
        </form>
    @endif
</div>
@endsection
