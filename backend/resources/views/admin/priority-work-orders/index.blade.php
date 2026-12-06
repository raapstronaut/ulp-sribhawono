@extends('layouts.admin')

@section('title', 'Prioritas & Distribusi WO')

@section('content')
@php
    $statusClasses = [
        'ELIGIBLE' => 'border-emerald-200 bg-emerald-50 text-emerald-700',
        'INELIGIBLE' => 'border-rose-200 bg-rose-50 text-rose-700',
        'BLOCKED' => 'border-amber-200 bg-amber-50 text-amber-700',
    ];
    $hasFilter = collect($filters)->except('pasila_work_order_id')->filter(fn ($value) => $value !== '')->isNotEmpty();
@endphp

<div class="mx-auto max-w-7xl space-y-6">
    <div class="flex flex-col justify-between gap-4 lg:flex-row lg:items-end">
        <div>
            <nav aria-label="Breadcrumb" class="text-xs font-semibold text-slate-500">ML / Web Admin / <span class="text-blue-700">Prioritas Work Order</span></nav>
            <h1 class="mt-1 text-2xl font-black tracking-tight text-slate-900">Antrean Prioritas & Distribusi Seluruh WO</h1>
            <p class="mt-1 max-w-3xl text-sm text-slate-600">Preview baca-saja untuk P0/POSKO, APKUK, ROW, HARSUS, serta provenance temuan yang sudah menjadi WO resmi.</p>
        </div>
        <span class="inline-flex h-fit items-center rounded-full border border-slate-200 bg-white px-3 py-1.5 text-xs font-semibold text-slate-600">Snapshot {{ $snapshot_version }}</span>
    </div>

    <x-admin.notice tone="warning">
        <strong>Preview only.</strong> Halaman ini tidak membuat, menerbitkan, mengesahkan, mendistribusikan, atau menjadwalkan ulang WO. Temuan PASILA/INSPEKSI tanpa WO resmi tidak masuk antrean aktif.
    </x-admin.notice>

    @if($priority_warning)
        <x-admin.notice tone="warning">
            Urutan lintas lane belum memiliki kebijakan bisnis yang disahkan. APKUK hanya memakai baseline existing b2.1 setelah eligibility lulus; lane lain tetap ditampilkan terpisah tanpa skor lintas tipe.
        </x-admin.notice>
    @endif

    <section class="grid grid-cols-2 gap-3 lg:grid-cols-5" aria-label="Ringkasan antrean prioritas">
        @foreach([
            ['label' => 'WO aktif', 'value' => $summary['active'], 'class' => 'text-slate-900'],
            ['label' => 'Eligible', 'value' => $summary['eligible'], 'class' => 'text-emerald-700'],
            ['label' => 'Ineligible', 'value' => $summary['ineligible'], 'class' => 'text-rose-700'],
            ['label' => 'Blocked', 'value' => $summary['blocked'], 'class' => 'text-amber-700'],
            ['label' => 'Priority undecided', 'value' => $summary['undecided_priority'], 'class' => 'text-slate-700'],
        ] as $stat)
            <div class="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
                <div class="text-[11px] font-bold uppercase tracking-wide text-slate-500">{{ $stat['label'] }}</div>
                <div class="mt-2 text-3xl font-black tabular-nums {{ $stat['class'] }}">{{ $stat['value'] }}</div>
            </div>
        @endforeach
    </section>

    <section class="rounded-xl border border-amber-200 bg-amber-50 p-5" aria-labelledby="allocation-heading">
        <div class="flex flex-col justify-between gap-2 sm:flex-row sm:items-start">
            <div>
                <h2 id="allocation-heading" class="text-base font-bold text-amber-950">Preview distribusi read-only</h2>
                <p class="mt-1 text-xs text-amber-900">Tidak ada assignment final, perpindahan tim, jadwal, atau penulisan database. Capacity umum seluruh lane belum tersedia.</p>
            </div>
            <span class="rounded-md border border-amber-300 px-2 py-1 text-[10px] font-bold text-amber-900">{{ $allocation_preview['status'] }}</span>
        </div>
        <div class="mt-3 grid gap-3 text-xs text-amber-950 md:grid-cols-3">
            <div><span class="font-bold">Dipertimbangkan:</span> {{ collect($allocation_preview['items'])->where('allocation_status', 'CONSIDERED')->count() }}</div>
            <div><span class="font-bold">Blocked:</span> {{ collect($allocation_preview['items'])->where('allocation_status', 'BLOCKED')->count() }}</div>
            <div><span class="font-bold">Capacity:</span> UNKNOWN / belum ada kontrak universal</div>
        </div>
        @if($allocation_preview['reason_codes'] !== [])
            <div class="mt-3 flex flex-wrap gap-1">
                @foreach($allocation_preview['reason_codes'] as $reason)
                    <span class="rounded border border-amber-300 bg-white px-1.5 py-0.5 text-[10px] text-amber-900">{{ $reason }}</span>
                @endforeach
            </div>
        @endif
    </section>

    <section class="grid gap-6 lg:grid-cols-2" aria-label="Workload dan rekomendasi lane">
        <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
            <div class="flex items-start justify-between gap-3">
                <div>
                    <h2 class="text-base font-bold text-slate-900">Workload tim teramati</h2>
                    <p class="mt-1 text-xs text-slate-500">Jumlah WO aktif dari snapshot filter; bukan effort, durasi, atau kapasitas.</p>
                </div>
                <span class="rounded-md border border-amber-200 bg-amber-50 px-2 py-1 text-[10px] font-bold text-amber-800">CAPACITY UNKNOWN</span>
            </div>
            <div class="mt-4 overflow-x-auto">
                <table class="min-w-full text-left text-xs">
                    <thead class="border-b border-slate-200 text-[10px] uppercase tracking-wide text-slate-500">
                        <tr><th class="px-2 py-2">Tim</th><th class="px-2 py-2">Aktif</th><th class="px-2 py-2">Overdue</th><th class="px-2 py-2">Shift</th><th class="px-2 py-2">Lane P0/APKUK/ROW/HARSUS</th><th class="px-2 py-2">Capacity</th></tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @forelse($workload['rows'] as $row)
                            <tr>
                                <td class="px-2 py-2 font-semibold text-slate-800">{{ $row['team_code'] ?? 'UNKNOWN' }}<div class="font-normal text-[10px] text-slate-500">{{ $row['team_type'] ?? 'team belum teridentifikasi' }}</div></td>
                                <td class="px-2 py-2 font-bold">{{ $row['active_wo'] }}</td>
                                <td class="px-2 py-2 {{ $row['overdue'] > 0 ? 'font-bold text-rose-700' : 'text-slate-600' }}">{{ $row['overdue'] }}</td>
                                <td class="px-2 py-2 text-slate-600">{{ collect($row['by_shift'])->map(fn ($count, $shift) => $shift.': '.$count)->implode(', ') ?: '—' }}</td>
                                <td class="px-2 py-2 text-slate-600">{{ collect($row['by_lane'])->map(fn ($count, $lane) => $lane.': '.$count)->implode(', ') ?: '—' }}</td>
                                <td class="px-2 py-2 text-amber-700">{{ $row['capacity']['status'] }}<div class="text-[10px]">{{ implode(', ', $row['capacity']['reason_codes']) }}</div></td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="px-2 py-4 text-slate-500">Tidak ada team aktif atau WO pada filter.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
            <div>
                <h2 class="text-base font-bold text-slate-900">Priority preview per lane</h2>
                <p class="mt-1 text-xs text-slate-500">Tidak ada bobot global. Due date hanya alat tampilan bila tersedia.</p>
            </div>
            <div class="mt-4 space-y-2">
                @foreach($lane_priority_preview['lanes'] as $lane => $lanePreview)
                    <div class="rounded-lg border border-slate-200 bg-slate-50 p-3">
                        <div class="flex items-center justify-between gap-2">
                            <span class="text-xs font-bold text-slate-800">{{ $lanePreview['label'] }}</span>
                            <span class="rounded border border-slate-300 bg-white px-1.5 py-0.5 text-[10px] font-bold text-slate-700">{{ $lanePreview['status'] }}</span>
                        </div>
                        <div class="mt-1 text-[11px] text-slate-600">Eligible {{ $lanePreview['eligible'] }} · Blocked {{ $lanePreview['blocked'] }}</div>
                        <div class="mt-1 text-[10px] text-slate-500">{{ $lanePreview['explanation'] }}</div>
                    </div>
                @endforeach
            </div>
        </div>
    </section>

    <section class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm" aria-labelledby="filters-heading">
        <div class="mb-4">
            <h2 id="filters-heading" class="text-base font-bold text-slate-900">Filter snapshot</h2>
            <p class="mt-1 text-xs text-slate-500">Filter hanya membaca Work Order aktif. Status terminal tidak menjadi kandidat antrean aktif.</p>
        </div>
        <form method="GET" action="{{ route('admin.priority-work-orders.index') }}" class="grid gap-3 md:grid-cols-3 lg:grid-cols-4">
            <label class="text-xs font-semibold text-slate-600">Cari kode/section
                <input name="q" value="{{ $filters['q'] }}" class="mt-1 block w-full rounded-lg border-slate-300 text-sm" placeholder="Kode WO atau section">
            </label>
            <label class="text-xs font-semibold text-slate-600">Tim
                <select name="team_type" class="mt-1 block w-full rounded-lg border-slate-300 text-sm">
                    <option value="">Semua tim</option>
                    @foreach($team_options as $team)
                        <option value="{{ $team }}" @selected($filters['team_type'] === $team)>{{ \App\Models\WorkOrder::TEAM_LABELS[$team] ?? $team }}</option>
                    @endforeach
                </select>
            </label>
            <label class="text-xs font-semibold text-slate-600">Jenis pekerjaan
                <select name="work_type" class="mt-1 block w-full rounded-lg border-slate-300 text-sm">
                    <option value="">Semua jenis</option>
                    @foreach($work_type_options as $types)
                        @foreach($types as $workType)
                            <option value="{{ $workType }}" @selected($filters['work_type'] === $workType)>{{ \App\Models\WorkOrder::WORK_TYPE_LABELS[$workType] ?? $workType }}</option>
                        @endforeach
                    @endforeach
                </select>
            </label>
            <label class="text-xs font-semibold text-slate-600">POSKO
                <select name="posko_id" class="mt-1 block w-full rounded-lg border-slate-300 text-sm">
                    <option value="">Semua POSKO</option>
                    @foreach($poskos as $posko)
                        <option value="{{ $posko->id }}" @selected($filters['posko_id'] === $posko->id)>{{ $posko->nama_posko }}</option>
                    @endforeach
                </select>
            </label>
            <label class="text-xs font-semibold text-slate-600">Penyulang
                <select name="penyulang_id" class="mt-1 block w-full rounded-lg border-slate-300 text-sm">
                    <option value="">Semua penyulang</option>
                    @foreach($penyulangs as $penyulang)
                        <option value="{{ $penyulang->id }}" @selected($filters['penyulang_id'] === $penyulang->id)>{{ $penyulang->kode_penyulang }} — {{ $penyulang->nama_penyulang }}</option>
                    @endforeach
                </select>
            </label>
            <label class="text-xs font-semibold text-slate-600">Status aktif
                <select name="status" class="mt-1 block w-full rounded-lg border-slate-300 text-sm">
                    <option value="">Semua status aktif</option>
                    @foreach($status_options as $status)
                        <option value="{{ $status }}" @selected($filters['status'] === $status)>{{ $status }}</option>
                    @endforeach
                </select>
            </label>
            <div class="flex items-end gap-2 md:col-span-3 lg:col-span-2">
                <button type="submit" class="rounded-lg bg-blue-600 px-4 py-2.5 text-sm font-bold text-white hover:bg-blue-700">Terapkan</button>
                @if($hasFilter)
                    <a href="{{ route('admin.priority-work-orders.index') }}" class="rounded-lg border border-slate-300 bg-white px-4 py-2.5 text-sm font-semibold text-slate-700 hover:bg-slate-50">Reset</a>
                @endif
            </div>
        </form>
    </section>

    <section class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm" aria-labelledby="pasila-heading">
        <div class="flex flex-col justify-between gap-3 sm:flex-row sm:items-start">
            <div>
                <h2 id="pasila-heading" class="text-base font-bold text-slate-900">Kesiapan preview rute PASILA</h2>
                <p class="mt-1 text-xs text-slate-500">Asal wajib report penyelesaian APKUK yang terverifikasi; tujuan wajib Kantor ULP Sribhawono. Tidak ada sesi yang dibuka/ditutup dari halaman ini.</p>
            </div>
            <span class="inline-flex h-fit rounded-md border px-2 py-1 text-[10px] font-bold {{ $pasila['preview']['status'] === 'COMPLETE' ? 'border-emerald-200 bg-emerald-50 text-emerald-700' : 'border-amber-200 bg-amber-50 text-amber-700' }}">{{ $pasila['preview']['status'] }}</span>
        </div>
        <form method="GET" action="{{ route('admin.priority-work-orders.index') }}" class="mt-4 flex flex-col gap-2 sm:flex-row sm:items-end">
            <label class="w-full text-xs font-semibold text-slate-600 sm:max-w-xl">Pilih APKUK selesai sebagai kandidat asal
                <select name="pasila_work_order_id" class="mt-1 block w-full rounded-lg border-slate-300 text-sm" onchange="this.form.submit()">
                    <option value="">— Belum memilih —</option>
                    @foreach($pasila['options'] as $option)
                        <option value="{{ $option->id }}" @selected($pasila['selected']?->id === $option->id)>{{ $option->code }} · {{ $option->completed_at?->format('d/m/Y H:i') }}</option>
                    @endforeach
                </select>
            </label>
            <input type="hidden" name="team_type" value="{{ $filters['team_type'] }}">
            <input type="hidden" name="work_type" value="{{ $filters['work_type'] }}">
            <input type="hidden" name="posko_id" value="{{ $filters['posko_id'] }}">
            <input type="hidden" name="penyulang_id" value="{{ $filters['penyulang_id'] }}">
            <input type="hidden" name="status" value="{{ $filters['status'] }}">
            <input type="hidden" name="q" value="{{ $filters['q'] }}">
        </form>
        <div class="mt-4 grid gap-4 lg:grid-cols-2">
            <div class="rounded-lg border border-slate-200 bg-slate-50 p-4 text-xs text-slate-700">
                <div class="font-bold text-slate-900">Status data</div>
                <div class="mt-2">WO asal: {{ $pasila['selected']?->code ?? 'belum tersedia' }}</div>
                <div>Mode: {{ $pasila['mode'] }}</div>
                @if($pasila['selected'])
                    <div class="mt-1">Completion: {{ $pasila['selected']->completed_at?->format('d/m/Y H:i') ?? '—' }}</div>
                    <div>Origin report: {{ $pasila['preview']['origin']['latitude'] ?? '—' }}, {{ $pasila['preview']['origin']['longitude'] ?? '—' }}</div>
                @endif
                @if(!$pasila['available'])
                    <div class="mt-2 font-semibold text-amber-700">BLOCKED: belum ada APKUK berstatus SELESAI yang dapat dipilih.</div>
                @endif
            </div>
            <div class="rounded-lg border border-amber-200 bg-amber-50 p-4 text-xs text-amber-900">
                <div class="font-bold">Reason codes / data yang belum tersedia</div>
                <ul class="mt-2 list-disc space-y-1 pl-5">
                    @forelse($pasila['preview']['reason_codes'] as $reason)
                        <li>{{ $reason }}</li>
                    @empty
                        <li>Tidak ada reason code.</li>
                    @endforelse
                </ul>
                @if($pasila['preview']['missing_data'] !== [])
                    <div class="mt-3 font-semibold">Missing: {{ implode(', ', $pasila['preview']['missing_data']) }}</div>
                @endif
            </div>
        </div>
    </section>

    @foreach($lanes_labels as $lane => $label)
        <section class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm" aria-labelledby="lane-{{ $lane }}">
            <div class="flex items-center justify-between border-b border-slate-200 px-5 py-4">
                <div>
                    <h2 id="lane-{{ $lane }}" class="text-base font-bold text-slate-900">{{ $label }}</h2>
                    <p class="mt-1 text-xs text-slate-500">Urutan lane: {{ $lane === \App\Services\Ml\Priority\WorkOrderEligibilityEngine::LANE_POSKO_APKUK ? 'baseline APKUK b2.1 setelah eligibility' : 'belum ada prioritas bisnis lintas tipe yang disahkan' }}.</p>
                </div>
                <span class="rounded-full bg-slate-100 px-2.5 py-1 text-xs font-bold text-slate-700">{{ $lanes[$lane]->count() }} WO</span>
            </div>
            <div class="overflow-x-auto">
                <table class="min-w-[1250px] w-full text-left text-sm">
                    <thead class="border-b border-slate-200 bg-slate-50 text-[10px] uppercase tracking-wide text-slate-500">
                        <tr>
                            <th class="px-5 py-3">WO</th>
                            <th class="px-5 py-3">Pekerjaan / provenance</th>
                            <th class="px-5 py-3">Lokasi</th>
                            <th class="px-5 py-3">Jadwal</th>
                            <th class="px-5 py-3">Eligibility</th>
                            <th class="px-5 py-3">Penjelasan</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @forelse($lanes[$lane] as $item)
                            @php($wo = $item['work_order'])
                            <tr class="align-top hover:bg-slate-50/70">
                                <td class="px-5 py-4">
                                    <a href="{{ route('admin.work-orders.show', $wo) }}" class="font-bold text-blue-700 hover:underline">{{ $wo->code }}</a>
                                    <div class="mt-1 text-[11px] text-slate-500">{{ $wo->status?->value }}</div>
                                </td>
                                <td class="px-5 py-4">
                                    <div class="font-semibold text-slate-800">{{ $wo->workTypeLabel() }}</div>
                                    <div class="mt-1 text-xs text-slate-500">Sumber: {{ $wo->sourceLabel() }}</div>
                                    <div class="text-xs text-slate-500">Team: {{ $wo->fieldTeam?->name ?? 'belum dibuktikan' }}</div>
                                    <div class="text-xs text-slate-500">Approval: {{ $item['source_snapshot']['approval']['inspection_validation_status'] ?? $item['source_snapshot']['approval']['p0_approval_status'] ?? 'tidak diperlukan/—' }}</div>
                                    <div class="text-xs text-slate-500">Provenance: {{ $item['source_snapshot']['source_provenance']['finding_id'] ? 'INSPEKSI #'.$item['source_snapshot']['source_provenance']['finding_id'] : ($item['source_snapshot']['source_provenance']['p0_item_id'] ? 'P0 #'.$item['source_snapshot']['source_provenance']['p0_item_id'] : 'WO resmi langsung') }}</div>
                                </td>
                                <td class="px-5 py-4 text-xs text-slate-600">
                                    <div>POSKO: {{ $wo->posko?->nama_posko ?? '—' }}</div>
                                    <div>Penyulang: {{ $wo->penyulang?->kode_penyulang ?? '—' }}</div>
                                    <div>Section: {{ $wo->section_name ?? '—' }}</div>
                                    <div>Target: {{ $item['source_snapshot']['target']['label'] ?? '—' }}</div>
                                </td>
                                <td class="px-5 py-4 text-xs text-slate-600">
                                    <div>{{ $wo->work_date?->format('d/m/Y') ?? 'tanggal belum ada' }}</div>
                                    <div>Shift {{ $wo->shift_code ?? '—' }}</div>
                                    <div>Due: {{ $wo->due_at?->format('d/m/Y H:i') ?? '—' }}</div>
                                </td>
                                <td class="px-5 py-4">
                                    <span class="inline-flex rounded-md border px-2 py-1 text-[10px] font-bold {{ $statusClasses[$item['display_state']] ?? $statusClasses['BLOCKED'] }}">{{ $item['display_state'] }}</span>
                                    @if($item['recommendation_rank'])
                                        <div class="mt-2 text-xs font-semibold text-blue-700">Rank lane #{{ $item['recommendation_rank'] }}</div>
                                    @endif
                                    <div class="mt-2 flex max-w-[230px] flex-wrap gap-1">
                                        @foreach($item['reason_codes'] as $reason)
                                            <span class="rounded border border-slate-200 bg-slate-50 px-1.5 py-0.5 text-[10px] text-slate-600">{{ $reason }}</span>
                                        @endforeach
                                    </div>
                                </td>
                                <td class="max-w-[300px] px-5 py-4 text-xs text-slate-600">
                                    <div>{{ $item['explanation']['ranking'] }}</div>
                                    @if($item['missing_data'] !== [])
                                        <div class="mt-2 font-semibold text-amber-700">Missing: {{ implode(', ', $item['missing_data']) }}</div>
                                    @endif
                                    <div class="mt-2 text-[11px] text-slate-500">Ownership: {{ $item['source_snapshot']['ownership_status'] ?? 'UNVERIFIED' }}</div>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="px-5 py-10 text-center text-sm text-slate-500">{{ $hasFilter ? 'Tidak ada WO aktif yang cocok dengan filter.' : 'Belum ada WO aktif pada lane ini.' }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    @endforeach

    <div class="flex flex-col items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white px-5 py-4 text-xs text-slate-600 sm:flex-row">
        <div>Snapshot ini membaca {{ $items->total() }} WO aktif setelah filter. Versi {{ $snapshot_version }} · {{ $snapshot_at }}</div>
        @if($items->hasPages())
            <div class="flex items-center gap-3">
                @if($items->onFirstPage()) <span class="text-slate-400">Sebelumnya</span> @else <a class="font-semibold text-blue-700 hover:underline" href="{{ $items->previousPageUrl() }}">Sebelumnya</a> @endif
                <span>Hal. {{ $items->currentPage() }} / {{ $items->lastPage() }}</span>
                @if($items->hasMorePages()) <a class="font-semibold text-blue-700 hover:underline" href="{{ $items->nextPageUrl() }}">Berikutnya</a> @else <span class="text-slate-400">Berikutnya</span> @endif
            </div>
        @endif
    </div>
</div>
@endsection
