@extends('layouts.admin')

@section('title', $wo->code)

@section('content')
@php
    use App\Enums\WorkOrderStatus;
    use App\Models\WorkOrder;
    use App\Models\WorkOrderStatusLog;
    use App\Services\Work\WorkOrderEditor;
    $tz = \App\Services\ShiftService::TIMEZONE;
    $fmt = fn ($dt) => $dt ? $dt->copy()->timezone($tz)->format('d/m/Y H:i').' WIB' : '-';
    $target = $wo->apkukTarget;
    $location = $wo->locationTarget;
    $coordinates = $wo->targetCoordinates();
    $workable = in_array($wo->status, [WorkOrderStatus::Ditugaskan, WorkOrderStatus::DijadwalkanUlang, WorkOrderStatus::Dikerjakan], true);
    $startable = in_array($wo->status, [WorkOrderStatus::Ditugaskan, WorkOrderStatus::DijadwalkanUlang], true);
    $back = match ($wo->team_type) {
        WorkOrder::TEAM_HARSUS => ['admin.harsus.index', 'HARSUS'],
        WorkOrder::TEAM_ROW => ['admin.row.index', 'ROW'],
        default => ['admin.work-orders.index', 'Work Order'],
    };
    $reportTone = ['TIDAK_PERLU' => 'emerald', 'MENUNGGU_VERIFIKASI' => 'amber', 'DISETUJUI' => 'emerald', 'DITOLAK' => 'red'];
    $decisionTone = ['MENUNGGU_ACC' => 'amber', 'EFEKTIF' => 'emerald', 'DISETUJUI' => 'emerald', 'DITOLAK' => 'red', 'TERBUKA' => 'amber', 'SELESAI' => 'emerald'];
@endphp
<div class="mx-auto max-w-7xl space-y-6 pb-12">
    @if ($wo->team_type === \App\Models\WorkOrder::TEAM_POSKO && $wo->work_type === \App\Models\WorkOrder::TYPE_PEMASANGAN_APKUK)
        <x-admin.posko-tabs />
    @endif
    <x-admin.page-header section="Pekerjaan" :parent="$back[1]" :parent-url="route($back[0])" :title="$wo->code"
        :description="$wo->teamLabel().' · '.$wo->workTypeLabel().' · '.$wo->sourceLabel()">
        <x-slot:actions>
            <x-admin.wo-status :work-order="$wo" />
            @if (WorkOrderEditor::isEditable($wo))
                <x-admin.button variant="secondary" size="sm" :href="route('admin.work-orders.edit', $wo)">Ubah data / jadwal</x-admin.button>
            @endif
        </x-slot:actions>
    </x-admin.page-header>

    @if ($wo->status === WorkOrderStatus::MenungguVerifikasi || $wo->status === WorkOrderStatus::RescheduleDiajukan || $wo->escalations->contains('status', 'MENUNGGU_ACC'))
        <x-admin.notice tone="warning" title="Menunggu keputusan Admin:">
            WO ini memiliki laporan, pengajuan reschedule, atau limpahan yang menunggu keputusan.
            <a class="font-semibold underline" href="{{ route('admin.reviews.index') }}">Buka Review & Validasi</a>.
        </x-admin.notice>
    @endif

    @if ($wo->isApkuk())
        <section aria-label="Ringkasan WO APKUK" class="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
            <div class="grid grid-cols-2 gap-4 lg:grid-cols-4">
                <div><div class="text-[11px] font-bold uppercase text-slate-500">Status pekerjaan</div><div class="mt-1 text-sm font-bold text-slate-900">{{ $wo->status->label() }}@if ($wo->isOverdue()) <span class="text-rose-700">· Terlambat</span>@endif</div></div>
                <div><div class="text-[11px] font-bold uppercase text-slate-500">POSKO penanggung jawab</div><div class="mt-1 text-sm font-bold text-slate-900">{{ $wo->posko?->nama_posko ?? 'Belum ditentukan' }}</div></div>
                <div><div class="text-[11px] font-bold uppercase text-slate-500">Jadwal operasional</div><div class="mt-1 text-sm font-bold text-slate-900">{{ $wo->work_date?->format('d/m/Y') ?? '—' }} · Shift {{ $wo->shift_code ?? '—' }}</div></div>
                <div><div class="text-[11px] font-bold uppercase text-slate-500">Target APKUK</div><div class="mt-1 text-sm font-bold text-slate-900">{{ $target?->target_quantity ?? '—' }} bh</div></div>
            </div>
        </section>
    @endif
    <div class="pln-workspace-panel" data-pln-detail-root data-pln-detail-default="{{ in_array(old('_panel'), ['kelola', 'laporan'], true) ? old('_panel') : ($errors->any() && $wo->status->isActive() ? 'aksi' : 'penugasan') }}">
        <div class="pln-panel-title">DETAIL WORK ORDER / {{ $wo->teamLabel() }}</div>
        <div class="pln-subtabs" role="tablist" aria-label="Navigasi detail pekerjaan - Tab detail work order">
            <button type="button" class="pln-subtab" id="pln-tab-penugasan" role="tab" data-pln-detail-tab="penugasan" aria-controls="pln-panel-penugasan" aria-selected="true">Penugasan</button>
            <button type="button" class="pln-subtab" id="pln-tab-lokasi" role="tab" data-pln-detail-tab="lokasi" aria-controls="pln-panel-lokasi" aria-selected="false">Lokasi &amp; Sumber</button>
            <button type="button" class="pln-subtab" id="pln-tab-laporan" role="tab" data-pln-detail-tab="laporan" aria-controls="pln-panel-laporan" aria-selected="false">Laporan &amp; Bukti</button>
            <button type="button" class="pln-subtab" id="pln-tab-riwayat" role="tab" data-pln-detail-tab="riwayat" aria-controls="pln-panel-riwayat" aria-selected="false">Riwayat</button>
            @if ($wo->status->isActive())
                <button type="button" class="pln-subtab" id="pln-tab-aksi" role="tab" data-pln-detail-tab="aksi" aria-controls="aksi" aria-selected="false">Tindakan Admin</button>
            @endif
            @if ($management['ready'])
                <button type="button" class="pln-subtab" id="pln-tab-kelola" role="tab" data-pln-detail-tab="kelola" aria-controls="pln-panel-kelola" aria-selected="false">Kelola WO</button>
            @endif
        </div>
    </div>
    <div id="pln-panel-penugasan" role="tabpanel" aria-labelledby="pln-tab-penugasan" data-pln-detail-panel="penugasan" class="grid grid-cols-1 gap-6 lg:grid-cols-3">
        <x-admin.panel title="Penugasan" id="penugasan" class="lg:col-span-2">
            <dl class="grid grid-cols-1 gap-5 text-sm sm:grid-cols-3">
                <x-admin.detail-item label="Tim">{{ $wo->teamLabel() }}</x-admin.detail-item>
                <x-admin.detail-item label="Jenis pekerjaan">{{ $wo->workTypeLabel() }}</x-admin.detail-item>
                <x-admin.detail-item label="Tim pelaksana">{{ $wo->fieldTeam?->name ?? 'Semua tim '.$wo->teamLabel() }}</x-admin.detail-item>
                <x-admin.detail-item label="POSKO">{{ $wo->posko?->nama_posko }}</x-admin.detail-item>
                <x-admin.detail-item label="Penyulang">{{ $wo->penyulang?->nama_penyulang }}</x-admin.detail-item>
                <x-admin.detail-item label="Section">{{ $wo->section_name ?? 'Belum diketahui' }}</x-admin.detail-item>
                <x-admin.detail-item label="Tanggal operasional">{{ $wo->work_date?->format('d/m/Y') }}</x-admin.detail-item>
                <x-admin.detail-item label="Shift">{{ $shift ? 'Shift '.$shift['code'].' — '.$shift['name'].' ('.$shift['time'].')' : 'Tanpa shift' }}</x-admin.detail-item>
                <x-admin.detail-item label="Batas waktu">{{ $fmt($wo->due_at) }}</x-admin.detail-item>
                <x-admin.detail-item label="Mulai dikerjakan">{{ $fmt($wo->started_at) }}</x-admin.detail-item>
                <x-admin.detail-item label="Selesai">{{ $fmt($wo->completed_at) }}</x-admin.detail-item>
                <x-admin.detail-item label="Dibuat">{{ $fmt($wo->created_at) }} · {{ $wo->createdBy?->displayName() ?? 'Sistem' }}</x-admin.detail-item>
            </dl>
            @if ($wo->parent)
                <p class="mt-4 rounded-lg border border-violet-100 bg-violet-50 p-3 text-xs text-violet-800" data-wo-parent-kind="{{ $wo->source }}">{{ match ($wo->source) {
                    \App\Models\WorkOrder::SOURCE_FIELD_P0 => 'P0 lapangan dibuat dari WO harian',
                    \App\Models\WorkOrder::SOURCE_FIELD_FINDING => 'Tindak lanjut temuan lapangan; WO asal',
                    default => 'Child WO limpahan dari',
                } }} <a class="font-semibold underline" href="{{ route('admin.work-orders.show', $wo->parent) }}">{{ $wo->parent->code }}</a>.</p>
            @endif
            @foreach ($wo->children as $child)
                <p class="mt-4 rounded-lg border border-violet-100 bg-violet-50 p-3 text-xs text-violet-800">Diteruskan ke <a class="font-semibold underline" href="{{ route('admin.work-orders.show', $child) }}">{{ $child->code }}</a> ({{ $child->teamLabel() }} · {{ $child->status->label() }}).</p>
            @endforeach
            @if ($wo->notes)
                <div class="mt-4 rounded-lg border border-slate-100 bg-slate-50 p-3 text-sm text-slate-700"><span class="mb-1 block text-xs text-slate-500">Catatan</span>{{ $wo->notes }}</div>
            @endif
            @if ($wo->cancelled_at)
                <div class="mt-4 rounded-lg border border-slate-200 bg-slate-50 p-3 text-sm text-slate-700">
                    <span class="mb-1 block text-xs text-slate-500">Dibatalkan {{ $fmt($wo->cancelled_at) }} oleh {{ $wo->cancelledBy?->displayName() ?? '-' }}</span>
                    {{ $wo->cancel_reason }}
                </div>
            @endif
        </x-admin.panel>

        @if ($wo->isApkuk())
            <x-admin.panel title="Realisasi APKUK" description="Satuan buah (bh), terisi dari laporan pelaksanaan.">
                <div class="grid grid-cols-3 gap-3 text-center">
                    <div class="rounded-lg bg-slate-50 p-3"><div class="text-[10px] font-bold uppercase text-slate-500">Target</div><div class="text-2xl font-black text-slate-900">{{ $target?->target_quantity ?? '-' }}</div></div>
                    <div class="rounded-lg bg-slate-50 p-3"><div class="text-[10px] font-bold uppercase text-slate-500">Terpasang</div><div class="text-2xl font-black text-slate-900">{{ $target?->installed_quantity ?? '—' }}</div></div>
                    <div class="rounded-lg bg-slate-50 p-3"><div class="text-[10px] font-bold uppercase text-slate-500">Sisa</div><div class="text-2xl font-black text-slate-900">{{ $target?->remaining_quantity ?? '—' }}</div></div>
                </div>
            </x-admin.panel>
        @else
            <x-admin.panel title="Ringkasan">
                <dl class="space-y-3 text-sm">
                    <x-admin.detail-item label="Laporan">{{ $wo->reports->count() }}</x-admin.detail-item>
                    <x-admin.detail-item label="Foto bukti">{{ $wo->media->count() }}</x-admin.detail-item>
                    <x-admin.detail-item label="Kendala terbuka">{{ $wo->issues->where('status', 'TERBUKA')->count() }}</x-admin.detail-item>
                </dl>
            </x-admin.panel>
        @endif
    </div>

    <div id="pln-panel-lokasi" role="tabpanel" aria-labelledby="pln-tab-lokasi" data-pln-detail-panel="lokasi" class="space-y-4">
    @if ($target)
        @php $needId = $target->getAttribute('apkuk_internal_need_id'); @endphp
        <x-admin.panel id="lokasi" :title="match (true) { $target->inspection_finding_id !== null => 'Target tiang (snapshot INSPEKSI)', $needId !== null => 'Target tiang (kebutuhan APKUK internal TL)', default => 'Target tiang (snapshot data APKUK)' }"
            :description="match (true) {
                $target->inspection_finding_id !== null => 'Disalin dari temuan INSPEKSI yang disetujui Admin; perubahan inspeksi berikutnya tidak mengubah target WO.',
                $needId !== null => 'Disalin dari kebutuhan APKUK yang dicatat TL Teknik tanpa SPS; tidak ada baris SPS untuk target ini.',
                default => 'Disalin dari baris apkuks #'.$target->apkuk_id.' saat WO dibuat; sinkronisasi berikutnya tidak mengubah target WO.',
            }">
            <dl class="grid grid-cols-2 gap-5 text-sm md:grid-cols-4">
                <x-admin.detail-item label="No. tiang">{{ $target->no_tiang }}</x-admin.detail-item>
                @if ($target->inspection_finding_id)
                    <x-admin.detail-item label="ID temuan INSPEKSI">{{ $target->inspection_finding_id }}</x-admin.detail-item>
                @endif
                <x-admin.detail-item label="Penyulang (sumber)">{{ $target->penyulang_source }}</x-admin.detail-item>
                <x-admin.detail-item label="Section (sumber)">{{ $target->section_source }}</x-admin.detail-item>
                <x-admin.detail-item label="Naik dari">{{ $target->naik_dari }}</x-admin.detail-item>
                <x-admin.detail-item label="Tanggal laporan">{{ $target->source_report_date?->format('d/m/Y') }}</x-admin.detail-item>
                <x-admin.detail-item label="Status sumber">{{ $target->source_status }}</x-admin.detail-item>
                <x-admin.detail-item :label="$needId !== null ? 'Kebutuhan (bh)' : 'Terpasang / kurang (sumber)'">@if ($needId !== null){{ $target->source_kurang_bh }}@else{{ $target->source_terpasang_bh ?? '-' }} / {{ $target->source_kurang_bh }}@endif</x-admin.detail-item>
                <x-admin.detail-item label="Koordinat">
                    @if ($coordinates)<a class="text-blue-600 hover:text-blue-800" target="_blank" rel="noopener" href="https://www.google.com/maps/search/?api=1&query={{ $coordinates[0] }},{{ $coordinates[1] }}">{{ $coordinates[0] }}, {{ $coordinates[1] }}</a>@endif
                </x-admin.detail-item>
            </dl>
            @if ($target->apkuk_id !== null)
                <a href="{{ route('admin.apkuk.show', $target->apkuk_id) }}" class="mt-4 inline-flex text-xs font-bold text-blue-700 hover:underline">Lihat laporan APKUK sumber →</a>
            @elseif ($target->inspection_finding_id !== null && $target->inspectionFinding?->inspection)
                <a href="{{ route('admin.inspeksi.show', $target->inspectionFinding->inspection) }}" class="mt-4 inline-flex text-xs font-bold text-blue-700 hover:underline">Lihat inspeksi sumber →</a>
            @elseif ($target->inspection_finding_id !== null)
                <p class="mt-4 text-xs text-amber-700">Tautan inspeksi sumber belum tersedia. ID temuan tetap tercatat pada snapshot WO.</p>
            @elseif ($needId !== null)
                <a href="{{ route('admin.internal-data.index', ['tab' => 'apkuk']) }}" class="mt-4 inline-flex text-xs font-bold text-blue-700 hover:underline" data-wo-source-need="{{ $needId }}">Lihat kebutuhan APKUK internal →</a>
            @endif
        </x-admin.panel>
    @elseif ($location)
        <x-admin.panel title="Target lokasi" :description="$location->typeLabel().' · snapshot saat WO dibuat'">
            <dl class="grid grid-cols-2 gap-5 text-sm md:grid-cols-4">
                <x-admin.detail-item label="Lokasi / aset">{{ $location->label }}</x-admin.detail-item>
                <x-admin.detail-item label="Jenis">{{ $location->asset_type }}</x-admin.detail-item>
                <x-admin.detail-item label="Penyulang (sumber)">{{ $location->penyulang_source }}</x-admin.detail-item>
                <x-admin.detail-item label="Section (sumber)">{{ $location->section_source }}</x-admin.detail-item>
                <x-admin.detail-item label="Referensi sumber">{{ $location->sourceRefLabel() }}</x-admin.detail-item>
                <x-admin.detail-item label="Koordinat">
                    @if ($coordinates)<a class="text-blue-600 hover:text-blue-800" target="_blank" rel="noopener" href="https://www.google.com/maps/search/?api=1&query={{ $coordinates[0] }},{{ $coordinates[1] }}">{{ $coordinates[0] }}, {{ $coordinates[1] }}</a>@else Tidak tersedia @endif
                </x-admin.detail-item>
                @foreach (collect($location->snapshot ?? [])->only(['id_tiang', 'kondisi', 'jarak_pohon', 'tanggal_perkiraan_bahaya', 'note', 'finding_code']) as $key => $value)
                    @if (filled($value))
                        <x-admin.detail-item :label="ucfirst(str_replace('_', ' ', $key))">{{ $value }}</x-admin.detail-item>
                    @endif
                @endforeach
            </dl>
        </x-admin.panel>
    @endif
    </div>

    <div id="pln-panel-laporan" role="tabpanel" aria-labelledby="pln-tab-laporan" data-pln-detail-panel="laporan">
    <x-admin.panel title="Laporan pelaksanaan & bukti" id="laporan" :description="$wo->reports->isEmpty() ? 'Belum ada laporan. Laporan berisi foto BEFORE/AFTER, GPS, petugas, dan hasil pekerjaan.' : null">
        <div class="space-y-4">
            @foreach ($wo->reports as $report)
                <div class="rounded-lg border border-slate-200 p-4 text-sm">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <strong class="text-slate-900">{{ $report->typeLabel() }}
                            @if ($management['ready'])
                                <span class="ml-1 text-xs font-normal text-slate-500">versi {{ $report->report_revision ?? 1 }} · siklus {{ $report->work_cycle ?? 1 }}</span>
                            @endif
                        </strong>
                        <span class="flex flex-wrap items-center gap-1">
                            @if ($management['ready'] && $report->isCorrection())
                                <x-admin.status-badge tone="blue">Koreksi TL Teknik</x-admin.status-badge>
                            @elseif ($management['ready'])
                                <x-admin.status-badge tone="slate">Kiriman asli</x-admin.status-badge>
                            @endif
                            @if ($management['ready'] && ! $report->isCurrentVersion())
                                <x-admin.status-badge tone="amber">Digantikan koreksi</x-admin.status-badge>
                            @endif
                            <x-admin.status-badge :tone="$reportTone[$report->verification_status] ?? 'slate'">{{ $report->verificationLabel() }}</x-admin.status-badge>
                        </span>
                    </div>
                    @if ($management['ready'] && $report->isCorrection())
                        <p class="mt-1 text-xs text-blue-800">Dikoreksi {{ $fmt($report->created_at) }} oleh {{ $report->correctedBy?->displayName() ?? '-' }}. Alasan: {{ $report->correction_reason }}. Foto bukti ada pada versi sebelumnya.</p>
                    @endif
                    <div class="mt-1 text-xs text-slate-500">
                        {{ $fmt($report->occurred_at) }} · dikirim {{ $report->submittedByTeam?->name ?? 'Admin (atas nama tim)' }}
                        @if ($report->installed_quantity !== null) · terpasang {{ $report->installed_quantity }} bh · sisa {{ $report->remaining_quantity ?? '-' }} bh @endif
                        @if ($report->latitude) · GPS {{ $report->latitude }}, {{ $report->longitude }} @endif
                    </div>
                    <div class="mt-1 text-xs text-slate-600">Petugas: {{ $report->personnel->pluck('personnel_name')->implode(', ') ?: '-' }}</div>
                    @if ($report->notes)<p class="mt-2 text-xs text-slate-700">{{ $report->notes }}</p>@endif
                    @if ($report->media->isNotEmpty())
                        <div class="mt-3 flex flex-wrap gap-2">
                            @foreach ($report->media as $photo)
                                <a href="{{ route('admin.media.work-orders', $photo) }}" target="_blank" rel="noopener" class="group block w-24">
                                    <img src="{{ route('admin.media.work-orders', $photo) }}" alt="Foto {{ $photo->photo_type }}" loading="lazy" class="h-20 w-24 rounded-md border border-slate-200 object-cover group-hover:border-blue-400">
                                    <span class="mt-0.5 block text-center text-[10px] font-semibold text-slate-500">{{ $photo->photo_type }}</span>
                                </a>
                            @endforeach
                        </div>
                    @endif
                    @if ($report->verified_at)
                        <p class="mt-2 text-xs text-slate-500">Diputuskan {{ $fmt($report->verified_at) }} oleh {{ $report->verifiedBy?->displayName() }}@if ($report->verification_note): “{{ $report->verification_note }}”@endif</p>
                    @endif
                    @if ($management['ready'] && \App\Services\Work\WorkOrderManagementService::correctionBlocker($wo, $report) === null)
                        <details class="mt-3 rounded-lg border border-slate-200 p-3">
                            <summary class="cursor-pointer text-xs font-bold text-blue-700">Koreksi laporan (TL Teknik)</summary>
                            <form method="POST" action="{{ route('admin.work-orders.reports.correct', [$wo, $report]) }}" class="mt-3 grid gap-3 md:grid-cols-2" data-confirm="Simpan koreksi sebagai versi baru? Versi lama dan fotonya tetap tersimpan.">
                                @csrf
                                <input type="hidden" name="_panel" value="laporan">
                                @if ($report->report_type === \App\Models\WorkOrderReport::TYPE_PEMASANGAN_SELESAI)
                                    <label class="flex flex-col gap-1 text-xs font-semibold text-slate-700">Jumlah terpasang (bh)
                                        <input type="number" name="installed_quantity" min="1" max="1000" value="{{ $report->installed_quantity }}" class="rounded-lg border border-slate-300 px-3 py-2 text-sm font-normal">
                                    </label>
                                @endif
                                <label class="flex flex-col gap-1 text-xs font-semibold text-slate-700 md:col-span-2">Catatan laporan
                                    <textarea name="notes" rows="2" maxlength="2000" class="rounded-lg border border-slate-300 px-3 py-2 text-sm font-normal">{{ $report->notes }}</textarea>
                                </label>
                                <label class="flex flex-col gap-1 text-xs font-semibold text-slate-700 md:col-span-2">Alasan koreksi <span class="text-red-600">*</span>
                                    <input type="text" name="reason" required minlength="5" maxlength="1000" class="rounded-lg border border-slate-300 px-3 py-2 text-sm font-normal" placeholder="Wajib, minimal 5 karakter">
                                </label>
                                <div class="md:col-span-2"><x-admin.button variant="secondary">Simpan koreksi</x-admin.button></div>
                            </form>
                        </details>
                    @endif
                </div>
            @endforeach
        </div>
    </x-admin.panel>
    </div>

    <div id="pln-panel-riwayat" role="tabpanel" aria-labelledby="pln-tab-riwayat" data-pln-detail-panel="riwayat" class="grid grid-cols-1 gap-6 lg:grid-cols-3">
        <x-admin.panel title="Reschedule" id="reschedule">
            @forelse ($wo->reschedules as $reschedule)
                <div class="mb-3 rounded-lg border border-slate-100 p-3 text-xs">
                    <div class="flex justify-between gap-2"><strong>{{ \App\Models\ReferenceCode::labelFor('RESCHEDULE_REASON', $reschedule->reason_code) ?? $reschedule->reason_code }}</strong><x-admin.status-badge :tone="$decisionTone[$reschedule->status] ?? 'slate'">{{ $reschedule->statusLabel() }}</x-admin.status-badge></div>
                    <div class="mt-1 text-slate-500">{{ $reschedule->from_work_date?->format('d/m/Y') }} {{ $reschedule->from_shift_code }} → {{ $reschedule->proposed_work_date?->format('d/m/Y') }} {{ $reschedule->proposed_shift_code }}</div>
                    <div class="mt-1 text-slate-600">{{ $reschedule->note }}</div>
                    @if ($reschedule->reviewed_at)<div class="mt-1 text-slate-500">Keputusan {{ $reschedule->reviewedBy?->displayName() }}: {{ $reschedule->review_note ?? '-' }}</div>@endif
                </div>
            @empty
                <p class="text-xs text-slate-500">Belum ada pengajuan reschedule.</p>
            @endforelse
        </x-admin.panel>
        <x-admin.panel title="Limpahan">
            @forelse ($wo->escalations as $escalation)
                <div class="mb-3 rounded-lg border border-slate-100 p-3 text-xs">
                    <div class="flex justify-between gap-2"><strong>{{ $escalation->target_team_type }} · {{ \App\Models\WorkOrder::WORK_TYPE_LABELS[$escalation->target_work_type] ?? $escalation->target_work_type }}</strong><x-admin.status-badge :tone="$decisionTone[$escalation->status] ?? 'slate'">{{ $escalation->statusLabel() }}</x-admin.status-badge></div>
                    @if (\App\Support\FieldWorkflowSchema::ready())
                        <div class="mt-1 text-[11px] font-semibold text-slate-600" data-escalation-kind="{{ $escalation->escalation_kind ?? 'LEGACY' }}">Jenis: {{ $escalation->kindLabel() }}{{ $escalation->escalation_kind === \App\Models\WorkEscalation::KIND_INDEPENDEN ? ' · WO induk tidak berubah' : '' }}</div>
                    @endif
                    <div class="mt-1 text-slate-600">{{ $escalation->note }}</div>
                    @if ($escalation->childWorkOrder)<div class="mt-1">Child WO: <a class="font-semibold text-blue-600" href="{{ route('admin.work-orders.show', $escalation->childWorkOrder) }}">{{ $escalation->childWorkOrder->code }}</a></div>@endif
                    @if ($escalation->reviewed_at)<div class="mt-1 text-slate-500">Keputusan {{ $escalation->reviewedBy?->displayName() }}: {{ $escalation->review_note ?? '-' }}</div>@endif
                </div>
            @empty
                <p class="text-xs text-slate-500">Tidak ada permintaan limpahan.</p>
            @endforelse
        </x-admin.panel>
        <x-admin.panel title="Kendala / Special Case">
            @forelse ($wo->issues as $issue)
                <div class="mb-3 rounded-lg border border-slate-100 p-3 text-xs">
                    <div class="flex justify-between gap-2"><strong>{{ $issue->typeLabel() }}</strong><x-admin.status-badge :tone="$decisionTone[$issue->status] ?? 'slate'">{{ \App\Models\WorkOrderIssue::STATUS_LABELS[$issue->status] ?? $issue->status }}</x-admin.status-badge></div>
                    <div class="mt-1 text-slate-600">{{ $issue->description }}</div>
                    @if ($issue->resolved_at)<div class="mt-1 text-slate-500">{{ \App\Models\WorkOrderIssue::RESOLUTION_LABELS[$issue->resolution_action] ?? $issue->resolution_action }} — {{ $issue->resolution_note }} ({{ $issue->resolvedBy?->displayName() }})</div>@endif
                </div>
            @empty
                <p class="text-xs text-slate-500">Tidak ada kendala tercatat.</p>
            @endforelse
        </x-admin.panel>
    </div>

    @if ($wo->status->isActive())
        <x-admin.panel id="aksi" data-pln-detail-panel="aksi" role="tabpanel" aria-labelledby="pln-tab-aksi" title="Catat atas nama tim lapangan" description="Dipakai selama aplikasi Android belum tersedia. Pencatatan memakai aturan yang sama dengan aplikasi (foto BEFORE/AFTER, petugas, status) dan tercatat sebagai input Admin di riwayat audit.">
            <div class="grid grid-cols-1 gap-6 xl:grid-cols-2">
                <div class="space-y-4">
                    @if ($startable)
                        <form method="POST" action="{{ route('admin.work-orders.start', $wo) }}" class="flex flex-col gap-3 rounded-lg border border-slate-200 p-4 sm:flex-row sm:items-end">
                            @csrf
                            <input type="hidden" name="target_revision" value="{{ $wo->currentTargetRevision() }}"><input type="hidden" name="work_cycle" value="{{ $wo->currentWorkCycle() }}">
                            <x-admin.select name="field_team_id" label="Tim pelaksana" :options="$teams->pluck('name', 'id')->all()" :value="$wo->field_team_id" placeholder="(sesuai WO)" class="sm:w-64" />
                            <x-admin.button>Tandai mulai dikerjakan</x-admin.button>
                        </form>
                    @endif

                    @if ($workable)
                        <form method="POST" action="{{ route('admin.work-orders.reports', $wo) }}" enctype="multipart/form-data" class="space-y-3 rounded-lg border border-slate-200 p-4" data-confirm="Simpan laporan pelaksanaan ini? Status WO akan berubah sesuai jenis laporan.">
                            @csrf
                            <input type="hidden" name="target_revision" value="{{ $wo->currentTargetRevision() }}"><input type="hidden" name="work_cycle" value="{{ $wo->currentWorkCycle() }}">
                            <h3 class="text-sm font-bold text-slate-900">Laporan pelaksanaan</h3>
                            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                <x-admin.select name="report_type" label="Jenis laporan" :options="$reportTypes" required />
                                <x-admin.select name="field_team_id" label="Tim pelaksana" :options="$teams->pluck('name', 'id')->all()" :value="$wo->field_team_id" placeholder="(sesuai WO)" />
                                @if ($wo->isApkuk())
                                    <x-admin.input type="number" name="installed_quantity" label="APKUK terpasang (bh)" min="1" max="1000" hint="Wajib untuk Pemasangan selesai." />
                                @endif
                                <x-admin.input type="datetime-local" name="occurred_at" label="Waktu pelaksanaan (WIB)" :value="$nowWib" required />
                                <x-admin.input name="latitude" label="Latitude" placeholder="-5.20" hint="Opsional bila input Admin." />
                                <x-admin.input name="longitude" label="Longitude" placeholder="105.70" />
                            </div>
                            <fieldset>
                                <legend class="text-xs font-semibold text-slate-700">Petugas aktual <span class="text-red-600">*</span></legend>
                                <div class="mt-1 grid max-h-40 grid-cols-1 gap-1 overflow-y-auto rounded-lg border border-slate-200 p-2 sm:grid-cols-2">
                                    @forelse ($teams->flatMap->personnel as $person)
                                        <label class="flex items-center gap-2 text-xs text-slate-700"><input type="checkbox" name="personnel_ids[]" value="{{ $person->id }}" @checked(in_array($person->id, old('personnel_ids', []), true))> {{ $person->name }}</label>
                                    @empty
                                        <p class="text-xs text-slate-500">Belum ada petugas aktif pada tim {{ $wo->teamLabel() }}. Tambahkan di Master Data atau isi nama manual.</p>
                                    @endforelse
                                </div>
                            </fieldset>
                            <x-admin.input name="personnel_names" label="Nama petugas lain (pisahkan dengan koma)" hint="Untuk petugas yang belum ada di master." />
                            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                <x-admin.input type="file" name="photos_before[]" label="Foto BEFORE" accept="image/*" multiple />
                                <x-admin.input type="file" name="photos_after[]" label="Foto AFTER" accept="image/*" multiple />
                            </div>
                            <x-admin.textarea name="notes" label="Catatan" rows="2" />
                            <x-admin.button>Simpan laporan</x-admin.button>
                        </form>
                    @endif
                </div>
                <div class="space-y-4">
                    @if ($workable && $escalationTargets !== [])
                        <form method="POST" action="{{ route('admin.work-orders.escalations', $wo) }}" class="space-y-3 rounded-lg border border-slate-200 p-4">
                            @csrf
                            <input type="hidden" name="target_revision" value="{{ $wo->currentTargetRevision() }}"><input type="hidden" name="work_cycle" value="{{ $wo->currentWorkCycle() }}">
                            <h3 class="text-sm font-bold text-slate-900">Ajukan limpahan ke tim lain</h3>
                            <p class="text-[11px] text-slate-500">Untuk kebutuhan pemadaman, peralatan khusus, atau kompetensi teknis. Hujan/akses sementara gunakan reschedule. WO sumber tidak dihapus; ACC di Review & Validasi.</p>
                            @if ($escalationReasons === [])
                                <x-admin.notice tone="warning">Belum ada kode <strong>Alasan limpahan</strong>. Tambahkan di <a class="underline" href="{{ route('admin.master-data.index', ['tab' => 'kode']) }}">Master Data → Kode Referensi</a>.</x-admin.notice>
                            @else
                                <x-admin.select name="target" label="Tim & jenis tujuan" :options="$escalationTargets" placeholder="Pilih tujuan" required />
                                <x-admin.select name="reason_code" label="Alasan" :options="$escalationReasons" placeholder="Pilih alasan" required />
                                @if (\App\Support\FieldWorkflowSchema::fieldP0Enabled())
                                    <x-admin.select name="escalation_kind" label="Jenis limpahan" :options="\App\Models\WorkEscalation::KIND_LABELS" placeholder="Pilih jenis" required />
                                @endif
                                <x-admin.textarea name="note" label="Catatan" rows="2" required />
                                <x-admin.button variant="secondary">Ajukan limpahan</x-admin.button>
                            @endif
                        </form>
                    @endif

                    <form method="POST" action="{{ route('admin.work-orders.issues', $wo) }}" class="space-y-3 rounded-lg border border-slate-200 p-4">
                        @csrf
                        <input type="hidden" name="target_revision" value="{{ $wo->currentTargetRevision() }}"><input type="hidden" name="work_cycle" value="{{ $wo->currentWorkCycle() }}">
                        <h3 class="text-sm font-bold text-slate-900">Catat kendala / special case</h3>
                        <x-admin.select name="issue_type" label="Jenis kendala" :options="$issueTypes" placeholder="Pilih jenis" required />
                        <x-admin.textarea name="description" label="Uraian" rows="2" required />
                        <x-admin.button variant="secondary">Catat kendala</x-admin.button>
                    </form>

                    @if ($wo->status->canTransitionTo(WorkOrderStatus::Dibatalkan))
                        <div class="rounded-lg border border-red-100 p-4">
                            <h3 class="text-sm font-bold text-slate-900">Batalkan WO</h3>
                            @if ($wo->supportsAdminCancellation())
                                <p class="mt-1 text-[11px] text-slate-500">Pembatalan tercatat di riwayat audit dan melepas kunci lokasi sehingga dapat dibuatkan WO baru.</p>
                                <form method="POST" action="{{ route('admin.work-orders.cancel', $wo) }}" class="mt-3 flex flex-col gap-3 md:flex-row" data-confirm="Batalkan WO {{ $wo->code }}? Tindakan ini tidak dapat dikembalikan.">
                                    @csrf
                                    <input type="text" name="cancel_reason" required minlength="5" maxlength="1000" value="{{ old('cancel_reason') }}" placeholder="Alasan pembatalan (wajib)" class="flex-1 rounded-lg border border-slate-300 px-3 py-2 text-sm">
                                    <x-admin.button variant="danger">Batalkan WO</x-admin.button>
                                </form>
                            @else
                                <p class="mt-1 text-[11px] text-slate-500">WO limpahan (child/parent eskalasi) dan WO otomatis sistem belum dapat dibatalkan karena aturan pembatalannya belum disahkan.</p>
                                <div class="mt-3"><x-admin.unavailable-action label="Batalkan WO" variant="secondary" reason="Aturan batal WO limpahan/otomatis belum disahkan." /></div>
                            @endif
                        </div>
                    @endif
                </div>
            </div>
        </x-admin.panel>
    @endif

    @if ($management['ready'])
        <div id="pln-panel-kelola" role="tabpanel" aria-labelledby="pln-tab-kelola" data-pln-detail-panel="kelola" class="grid grid-cols-1 gap-6 lg:grid-cols-2">
            <x-admin.panel title="Ganti target" description="TL Teknik dapat mengganti target sebelum WO dikerjakan. Identitas WO tetap, target lama tersimpan di riwayat, WO pindah ke urutan prioritas terakhir, dan kuota rutin tidak bertambah.">
                @if ($management['replace_blocker'] !== null)
                    <x-admin.notice tone="info">{{ $management['replace_blocker'] }}</x-admin.notice>
                @else
                    <form method="POST" action="{{ route('admin.work-orders.replace-target', $wo) }}" class="space-y-3" data-confirm="Ganti target WO {{ $wo->code }}? Target lama tetap tercatat di riwayat.">
                        @csrf
                        <input type="hidden" name="_panel" value="kelola">
                        @if ($management['replace_kind'] === \App\Services\Work\WorkOrderManagementService::TARGET_APKUK)
                            <x-admin.input name="apkuk_id" label="ID data APKUK pengganti" type="number" min="1" required hint="Tiang pada penyulang yang sama, memenuhi syarat, dan belum punya WO aktif." />
                            <a class="text-xs font-semibold text-blue-700 underline" href="{{ route('admin.work-orders.create', ['penyulang_id' => $wo->penyulang_id]) }}" target="_blank" rel="noopener">Lihat kandidat tiang pada penyulang ini →</a>
                        @elseif ($management['replace_kind'] === \App\Services\Work\WorkOrderManagementService::TARGET_KEYPOINT)
                            <x-admin.input name="keypoint_id" label="ID aset jaringan (keypoint) pengganti" type="number" min="1" required hint="Aset pada penyulang yang sama dengan WO." />
                        @else
                            <x-admin.input name="vegetation_id" label="ID titik vegetasi pengganti" type="number" min="1" required hint="Titik pada penyulang yang sama dengan WO." />
                            <x-admin.input name="vegetation_id_pohon" label="ID POHON (opsional, untuk memastikan data tidak berubah)" />
                        @endif
                        <x-admin.input name="reason" label="Alasan penggantian" required />
                        <x-admin.button variant="secondary">Ganti target</x-admin.button>
                    </form>
                @endif
            </x-admin.panel>

            <x-admin.panel title="Buka kembali WO" description="Hanya WO Selesai. Jadwal dipilih Admin; bila hari ini dan shift masih berjalan, pekerjaan langsung tersedia di aplikasi. Di luar kuota generator; realisasi siklus sebelumnya tidak dihitung ulang.">
                @if ($management['reopen_blocker'] !== null)
                    <x-admin.notice tone="info">{{ $management['reopen_blocker'] }}</x-admin.notice>
                @else
                    <form method="POST" action="{{ route('admin.work-orders.reopen', $wo) }}" class="space-y-3" data-confirm="Buka kembali WO {{ $wo->code }}? Riwayat penyelesaian sebelumnya tetap tersimpan.">
                        @csrf
                        <input type="hidden" name="_panel" value="kelola">
                        <x-admin.input name="work_date" label="Tanggal kerja" type="date" :value="$management['today']" required />
                        @if ($wo->shift_code !== null)
                            <x-admin.select name="shift_code" label="Shift" :options="$management['shift_options']" :value="$management['current_shift']" required />
                        @else
                            <x-admin.input name="due_date" label="Target selesai (opsional, bawaan = tanggal kerja)" type="date" />
                        @endif
                        <x-admin.input name="reason" label="Alasan buka kembali" required />
                        <x-admin.button variant="secondary">Buka kembali</x-admin.button>
                    </form>
                @endif
            </x-admin.panel>

            <x-admin.panel title="Riwayat target" :description="$wo->targetRevisions->isEmpty() ? 'Target belum pernah diganti (revisi 1).' : 'Revisi target berlaku: '.$wo->currentTargetRevision().'.'">
                <ol class="space-y-3 text-sm">
                    @foreach ($wo->targetRevisions as $revision)
                        <li class="rounded-lg border border-slate-200 p-3">
                            <div class="font-semibold text-slate-800">Revisi {{ $revision->revision }}: {{ \App\Models\WorkOrderTargetRevision::labelOf($revision->previous_target) }} → {{ \App\Models\WorkOrderTargetRevision::labelOf($revision->new_target) }}</div>
                            <div class="text-xs text-slate-500">{{ $fmt($revision->created_at) }} · {{ $revision->changedBy?->displayName() ?? '-' }}</div>
                            <div class="mt-1 text-xs text-slate-600">Alasan: {{ $revision->reason }}</div>
                        </li>
                    @endforeach
                </ol>
            </x-admin.panel>

            <x-admin.panel title="Riwayat buka kembali" :description="$wo->reopens->isEmpty() ? 'WO belum pernah dibuka kembali (siklus 1).' : 'Siklus kerja berlaku: '.$wo->currentWorkCycle().'.'">
                <ol class="space-y-3 text-sm">
                    @foreach ($wo->reopens as $reopen)
                        <li class="rounded-lg border border-slate-200 p-3">
                            <div class="font-semibold text-slate-800">Siklus {{ $reopen->work_cycle }} · jadwal {{ $reopen->work_date?->format('d/m/Y') }}@if ($reopen->shift_code) shift {{ $reopen->shift_code }}@endif</div>
                            <div class="text-xs text-slate-500">{{ $fmt($reopen->created_at) }} · {{ $reopen->reopenedBy?->displayName() ?? '-' }}</div>
                            <div class="mt-1 text-xs text-slate-600">Siklus sebelumnya: {{ $reopen->previous_status }}, mulai {{ $fmt($reopen->previous_started_at) }}, selesai {{ $fmt($reopen->previous_completed_at) }}@if ($reopen->previous_installed_quantity !== null), terpasang {{ $reopen->previous_installed_quantity }} bh @endif</div>
                            <div class="mt-1 text-xs text-slate-600">Alasan: {{ $reopen->reason }}</div>
                        </li>
                    @endforeach
                </ol>
            </x-admin.panel>
        </div>
    @endif

    <x-admin.panel id="riwayat" data-pln-detail-panel="riwayat" title="Riwayat audit" description="Append-only: setiap perubahan status, data, dan keputusan tercatat dengan pelaku dan waktu.">
        <ol class="space-y-3">
            @foreach ($wo->statusLogs as $log)
                <li class="flex gap-3 text-sm">
                    <span class="mt-1.5 h-2 w-2 shrink-0 rounded-full bg-blue-500"></span>
                    <div class="min-w-0">
                        <div class="font-semibold text-slate-800">
                            {{ WorkOrderStatusLog::ACTION_LABELS[$log->action] ?? $log->action }}
                            @if ($log->from_status || $log->to_status)
                                <span class="font-normal text-slate-500">{{ $log->from_status ?? '—' }} → {{ $log->to_status ?? '—' }}</span>
                            @endif
                        </div>
                        <div class="text-xs text-slate-500">{{ $fmt($log->created_at) }} · {{ $log->actor?->displayName() ?? 'Sistem' }}@if (($log->payload['channel'] ?? null) === 'ADMIN_WEB') · input Admin atas nama tim @elseif (($log->payload['channel'] ?? null) === 'MOBILE') · aplikasi lapangan @endif</div>
                        @if ($log->reason)<div class="mt-1 text-xs text-slate-600">Alasan: {{ $log->reason }}</div>@endif
                        @if ($log->action === WorkOrderStatusLog::ACTION_TARGET_REPLACED)
                            <div class="mt-1 text-xs text-slate-600">Target {{ $log->payload['previous_target'] ?? '-' }} → {{ $log->payload['new_target'] ?? '-' }} (revisi {{ $log->payload['target_revision'] ?? '-' }}) · urutan prioritas terakhir · kuota rutin tetap</div>
                        @elseif ($log->action === WorkOrderStatusLog::ACTION_REOPENED)
                            <div class="mt-1 text-xs text-slate-600">Siklus {{ $log->payload['work_cycle'] ?? '-' }} · jadwal {{ $log->payload['work_date'] ?? '-' }}@if ($log->payload['shift_code'] ?? null) shift {{ $log->payload['shift_code'] }}@endif · di luar kuota generator</div>
                        @elseif ($log->action === WorkOrderStatusLog::ACTION_REPORT_CORRECTED && isset($log->payload['after']))
                            <div class="mt-1 text-xs text-slate-600">
                                @foreach ($log->payload['after'] as $key => $value)
                                    <div><code>{{ $key }}</code>: {{ is_scalar($log->payload['before'][$key] ?? null) ? $log->payload['before'][$key] : '—' }} → {{ is_scalar($value) ? $value : '—' }}</div>
                                @endforeach
                            </div>
                        @endif
                        @if ($log->action === WorkOrderStatusLog::ACTION_UPDATED && isset($log->payload['after']))
                            <div class="mt-1 text-xs text-slate-600">
                                @foreach ($log->payload['after'] as $key => $value)
                                    <div><code>{{ $key }}</code>: {{ is_scalar($log->payload['before'][$key] ?? null) ? $log->payload['before'][$key] : '—' }} → {{ is_scalar($value) ? $value : '—' }}</div>
                                @endforeach
                            </div>
                        @endif
                    </div>
                </li>
            @endforeach
        </ol>
    </x-admin.panel>
    @if (isset($crewAudit) && $crewAudit !== null)
        @include('admin.partials.posko-crew-audit', ['crewAudit' => $crewAudit])
    @endif

</div>
@endsection

@section('scripts')
    @include('layouts.partials.work-detail-tabs-script')
@endsection
