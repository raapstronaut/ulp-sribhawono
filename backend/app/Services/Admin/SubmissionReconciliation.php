<?php

namespace App\Services\Admin;

use App\Models\FieldFinding;
use App\Models\FieldTeam;
use App\Models\Inspection;
use App\Models\InspectionFinding;
use App\Models\InspectionFindingMedia;
use App\Models\P0Item;
use App\Models\PasilaFinding;
use App\Models\PasilaFindingMedia;
use App\Models\PasilaSession;
use App\Models\User;
use App\Models\WorkEscalation;
use App\Models\WorkOrder;
use App\Models\WorkOrderMedia;
use App\Models\WorkOrderReport;
use App\Services\Work\FieldWorkScope;
use App\Support\FieldWorkflowSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Rekonsiliasi kiriman mobile untuk Admin: mencari satu client_request_id secara exact di tabel
 * kiriman (inspeksi, laporan WO, temuan PASILA, permintaan limpahan, dan — bila migrasi WP-03
 * diterapkan — P0 lapangan serta temuan P0 tidak tuntas). Kunci unik per tabel, bukan lintas
 * tabel, sehingga hasil dapat berisi lebih dari satu jenis kiriman.
 *
 * Hanya membaca. Tidak membuat transaksi pengganti, tidak mengubah status, dan tidak menampilkan
 * token, sandi, hash sandi, maupun path penyimpanan. Pemeriksaan file fisik hanya berjalan bila
 * Admin memintanya, memakai exists() (tanpa mengunduh isi), dan tidak mengklaim integritas SHA-256.
 */
class SubmissionReconciliation
{
    public const MAX_KEY_LENGTH = 64;

    /** Batas media yang diperiksa file fisiknya dalam satu permintaan. */
    public const MAX_FILE_CHECKS = 120;

    public const TYPE_INSPEKSI = 'INSPEKSI';

    public const TYPE_LAPORAN_WO = 'LAPORAN_WO';

    public const TYPE_TEMUAN_PASILA = 'TEMUAN_PASILA';

    public const TYPE_LIMPAHAN = 'LIMPAHAN';

    public const TYPE_P0_LAPANGAN = 'P0_LAPANGAN';

    public const TYPE_TEMUAN_P0 = 'TEMUAN_P0';

    public const TYPE_LABELS = [
        self::TYPE_INSPEKSI => 'Kiriman INSPEKSI',
        self::TYPE_LAPORAN_WO => 'Laporan WO',
        self::TYPE_TEMUAN_PASILA => 'Temuan PASILA',
        self::TYPE_LIMPAHAN => 'Permintaan limpahan',
        self::TYPE_P0_LAPANGAN => 'P0 lapangan POSKO',
        self::TYPE_TEMUAN_P0 => 'Temuan lapangan (P0 tidak tuntas)',
    ];

    public function __construct(private readonly int $maxFileChecks = self::MAX_FILE_CHECKS) {}

    public function maxFileChecks(): int
    {
        return $this->maxFileChecks;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function find(string $key, bool $checkFiles = false): array
    {
        $this->checkFiles = $checkFiles;
        $budget = $this->maxFileChecks;

        return array_values(array_filter([
            $this->inspection($key, $budget),
            $this->workOrderReport($key, $budget),
            $this->pasilaFinding($key, $budget),
            $this->escalation($key),
            FieldWorkflowSchema::ready() ? $this->fieldP0($key) : null,
            FieldWorkflowSchema::ready() ? $this->fieldFinding($key, $budget) : null,
        ]));
    }

    /** @return array<string, mixed>|null */
    private function escalation(string $key): ?array
    {
        $escalation = WorkEscalation::query()
            ->with(['requestedBy:id,name,username', 'requestedByTeam:id,code,name,role,posko_id', 'sourceWorkOrder', 'childWorkOrder:id,code,status'])
            ->where('client_request_id', $key)
            ->first();
        if ($escalation === null) {
            return null;
        }

        $wo = $escalation->sourceWorkOrder;
        // Diterima ≠ disetujui: status menunggu ACC sampai TL Teknik memutuskan.
        $status = [
            'Limpahan: '.$escalation->statusLabel(),
            'WO sumber '.$wo->code.': '.$wo->status->label(),
        ];
        if (FieldWorkflowSchema::ready()) {
            $status[] = 'Jenis: '.$escalation->kindLabel();
        }
        $links = [['label' => 'Detail WO '.$wo->code, 'url' => route('admin.work-orders.show', $wo)]];
        if ($escalation->childWorkOrder) {
            $status[] = 'WO tindak lanjut '.$escalation->childWorkOrder->code.': '.$escalation->childWorkOrder->status->label();
            $links[] = ['label' => 'Detail WO '.$escalation->childWorkOrder->code, 'url' => route('admin.work-orders.show', $escalation->childWorkOrder)];
        }
        $notes = $this->movedAway($wo, $escalation->requestedByTeam)
            ? ['WO sumber kini di luar cakupan tim pengirim. Lookup dari HP menjawab 404; permintaan tetap tercatat di sini.']
            : [];

        return $this->row(self::TYPE_LIMPAHAN, $escalation->client_request_id, $escalation->getKey(), $wo->code, $escalation->requestedBy, $escalation->requestedByTeam,
            $escalation->created_at, $status, $notes, ['records' => 0, 'check' => null], $links);
    }

    /** @return array<string, mixed>|null */
    private function fieldP0(string $key): ?array
    {
        $item = P0Item::query()
            ->with(['createdBy:id,name,username', 'fieldTeam:id,code,name,role,posko_id', 'workOrder', 'session:id,code', 'sourceWorkOrder:id,code'])
            ->where('client_request_id', $key)
            ->first();
        if ($item === null) {
            return null;
        }

        $status = ['P0: '.$item->stageLabel(), 'Sumber: '.$item->sourceLabel().' '.($item->session?->code ?? $item->sourceWorkOrder?->code ?? '')];
        $links = [['label' => 'Detail P0 '.$item->code, 'url' => route('admin.p0.show', $item)]];
        if ($item->workOrder) {
            $status[] = 'WO P0 '.$item->workOrder->code.': '.$item->workOrder->status->label();
            $links[] = ['label' => 'Detail WO '.$item->workOrder->code, 'url' => route('admin.work-orders.show', $item->workOrder)];
        }

        return $this->row(self::TYPE_P0_LAPANGAN, $item->client_request_id, $item->getKey(), $item->code, $item->createdBy, $item->fieldTeam,
            $item->created_at, $status, [], ['records' => 0, 'check' => null], $links);
    }

    /** @return array<string, mixed>|null */
    private function fieldFinding(string $key, int &$budget): ?array
    {
        $finding = FieldFinding::query()
            ->with(['createdBy:id,name,username', 'fieldTeam:id,code,name,role,posko_id', 'p0Item', 'followUpWorkOrder:id,code,status'])
            ->where('client_request_id', $key)
            ->first();
        if ($finding === null) {
            return null;
        }

        $status = ['Validasi: '.$finding->validationLabel()];
        $links = [];
        if ($finding->p0Item) {
            $links[] = ['label' => 'Detail P0 '.$finding->p0Item->code, 'url' => route('admin.p0.show', $finding->p0Item)];
        }
        if ($finding->followUpWorkOrder) {
            $status[] = 'Tindak lanjut '.$finding->follow_up_team_type.' '.$finding->followUpWorkOrder->code.': '.$finding->followUpWorkOrder->status->label();
            $links[] = ['label' => 'Detail WO '.$finding->followUpWorkOrder->code, 'url' => route('admin.work-orders.show', $finding->followUpWorkOrder)];
        }

        return $this->row(self::TYPE_TEMUAN_P0, $finding->client_request_id, $finding->getKey(), $finding->code, $finding->createdBy, $finding->fieldTeam,
            $finding->created_at, $status, [], $this->media(WorkOrderMedia::query()->where('field_finding_id', $finding->getKey()), $budget), $links);
    }

    /** @return array<string, mixed>|null */
    private function inspection(string $key, int &$budget): ?array
    {
        $inspection = Inspection::query()
            ->with(['submittedBy:id,name,username', 'submittedByTeam:id,code,name,role', 'findings:id,inspection_id,finding_code,validation_status,follow_up_work_order_id', 'findings.followUpWorkOrder:id,code,status'])
            ->where('client_request_id', $key)
            ->first();
        if ($inspection === null) {
            return null;
        }

        $findings = $inspection->findings;
        $byValidation = $findings->countBy('validation_status');
        $status = $findings->isEmpty()
            ? ['Tanpa temuan']
            : collect(InspectionFinding::VALIDATION_LABELS)
                ->filter(fn (string $label, string $code) => ($byValidation[$code] ?? 0) > 0)
                ->map(fn (string $label, string $code) => $byValidation[$code].' temuan '.mb_strtolower($label))
                ->values()->all();

        $links = [['label' => 'Detail inspeksi '.$inspection->code, 'url' => route('admin.inspeksi.show', $inspection)]];
        foreach ($findings as $finding) {
            if ($finding->followUpWorkOrder !== null) {
                $links[] = ['label' => 'WO tindak lanjut '.$finding->followUpWorkOrder->code.' ('.$finding->followUpWorkOrder->status->label().')', 'url' => route('admin.work-orders.show', $finding->followUpWorkOrder)];
            }
        }

        $media = InspectionFindingMedia::query()->whereIn('inspection_finding_id', $findings->pluck('id'));

        return $this->row(self::TYPE_INSPEKSI, $inspection->client_request_id, $inspection->getKey(), $inspection->code, $inspection->submittedBy, $inspection->submittedByTeam,
            $inspection->created_at, $status, [], $this->media($media, $budget), $links);
    }

    /** @return array<string, mixed>|null */
    private function workOrderReport(string $key, int &$budget): ?array
    {
        $report = WorkOrderReport::query()
            ->with(['submittedBy:id,name,username', 'submittedByTeam:id,code,name,role,posko_id', 'workOrder', 'workOrder.fieldTeam:id,code,name', 'workOrder.p0Item'])
            ->where('client_request_id', $key)
            ->first();
        if ($report === null) {
            return null;
        }

        $wo = $report->workOrder;
        $status = [
            'Laporan: '.(WorkOrderReport::TYPE_LABELS[$report->report_type] ?? $report->report_type),
            'Verifikasi: '.(WorkOrderReport::VERIFICATION_LABELS[$report->verification_status] ?? $report->verification_status),
            'WO '.$wo->code.': '.$wo->status->label(),
        ];
        $notes = [];
        if ($this->movedAway($wo, $report->submittedByTeam)) {
            $notes[] = 'WO ini sekarang berada di luar cakupan tim pengirim (dipindahkan ke tim/Posko lain). Lookup dari HP tim pengirim menjawab 404; laporan tetap tercatat di sini.';
        }
        if (in_array($wo->status->value, ['SELESAI', 'SELESAI_DITERUSKAN', 'DIBATALKAN'], true)) {
            $notes[] = 'WO sudah berstatus akhir ('.$wo->status->label().'). Laporan yang diterima tetap tercatat; halaman ini tidak mengubah status.';
        }

        $links = [['label' => 'Detail WO '.$wo->code, 'url' => route('admin.work-orders.show', $wo)]];
        if ($wo->work_type === WorkOrder::TYPE_P0 && $wo->p0Item !== null) {
            $links[] = ['label' => 'Detail P0 '.$wo->p0Item->code, 'url' => route('admin.p0.show', $wo->p0Item)];
        }

        $row = $this->row(self::TYPE_LAPORAN_WO, $report->client_request_id, $report->getKey(), $wo->code, $report->submittedBy, $report->submittedByTeam,
            $report->received_at ?? $report->created_at, $status, $notes, $this->media(WorkOrderMedia::query()->where('work_order_report_id', $report->getKey()), $budget), $links);
        $row['work_type'] = $wo->team_type.' · '.$wo->work_type;

        return $row;
    }

    /** @return array<string, mixed>|null */
    private function pasilaFinding(string $key, int &$budget): ?array
    {
        $finding = PasilaFinding::query()
            ->with(['submittedBy:id,name,username', 'submittedByTeam:id,code,name,role', 'session', 'session.shiftInstance', 'session.posko'])
            ->where('client_request_id', $key)
            ->first();
        if ($finding === null) {
            return null;
        }

        $session = $finding->session;
        $code = $session->code.' #'.$finding->sequence;
        $status = [
            'Temuan: '.(PasilaFinding::STATUS_LABELS[$finding->status] ?? $finding->status),
            'Sesi '.$session->code.': '.(PasilaSession::STATUS_LABELS[$session->status] ?? $session->status),
        ];
        $notes = [];
        if ($session->status === PasilaSession::STATUS_DITUTUP) {
            $notes[] = 'Sesi PASILA sudah ditutup. Temuan yang diterima tetap tercatat; halaman ini tidak membuka ulang sesi.';
        }

        $links = [['label' => 'Konteks PASILA '.$session->code, 'url' => route('admin.pasila.show', [
            'posko' => $session->posko_id,
            'work_date' => $session->shiftInstance->operational_date->toDateString(),
            'shift_code' => $session->shiftInstance->shift_code,
        ])]];
        // Admin melihat semua P0 dari temuan ini, termasuk yang menunggu ACC atau ditolak.
        $p0Items = P0Item::query()->where('pasila_finding_id', $finding->getKey())->orderBy('created_at')->orderBy('id')->get();
        foreach ($p0Items as $p0) {
            $status[] = 'P0 '.$p0->code.': '.$p0->stageLabel();
            $links[] = ['label' => 'Detail P0 '.$p0->code, 'url' => route('admin.p0.show', $p0)];
        }

        return $this->row(self::TYPE_TEMUAN_PASILA, $finding->client_request_id, $finding->getKey(), $code, $finding->submittedBy, $finding->submittedByTeam,
            $finding->received_at ?? $finding->created_at, $status, $notes, $this->media(PasilaFindingMedia::query()->where('pasila_finding_id', $finding->getKey()), $budget), $links);
    }

    /**
     * True bila tim pengirim tidak lagi termasuk cakupan FieldWorkScope WO ini (mis. WO dipindah
     * ke Posko lain, atau ditunjuk ke tim lain termasuk tim POSKO lain di Posko yang sama).
     * Memakai definisi cakupan yang sama dengan API mobile agar catatan Admin konsisten dengan 404 di HP.
     */
    private function movedAway(WorkOrder $wo, ?FieldTeam $sender): bool
    {
        if ($sender === null) {
            return false;
        }

        return ! FieldWorkScope::forTeam($sender)->whereKey($wo->getKey())->exists();
    }

    /**
     * Jumlah record media, ditambah hasil cek file fisik bila Admin memintanya. Cek memakai
     * exists() saja (tidak mengunduh isi, tidak menghitung hash). Path tidak pernah dikembalikan.
     *
     * @return array{records: int, check: array{present: int, missing: int, failed: int, unchecked: int}|null}
     */
    private function media(Builder $query, int &$budget): array
    {
        $records = (clone $query)->count();
        if (! $this->checkFiles) {
            return ['records' => $records, 'check' => null];
        }

        $check = ['present' => 0, 'missing' => 0, 'failed' => 0, 'unchecked' => 0];
        foreach ((clone $query)->orderBy('id')->get(['id', 'disk', 'storage_path']) as $media) {
            if ($budget <= 0) {
                $check['unchecked']++;

                continue;
            }
            $budget--;
            if (blank($media->disk) || blank($media->storage_path)) {
                $check['failed']++;

                continue;
            }
            try {
                Storage::disk($media->disk)->exists($media->storage_path) ? $check['present']++ : $check['missing']++;
            } catch (Throwable $e) {
                $check['failed']++;
                // Tanpa pesan mentah/path: cukup jenis media, id record, dan kelas exception.
                Log::warning('submission_reconciliation.file_check_failed', [
                    'media' => class_basename($media), 'media_id' => (string) $media->getKey(), 'exception' => $e::class,
                ]);
            }
        }

        return ['records' => $records, 'check' => $check];
    }

    private bool $checkFiles = false;

    /**
     * @param  list<string>  $status
     * @param  list<string>  $notes
     * @param  array{records: int, check: array<string, int>|null}  $media
     * @param  list<array{label: string, url: string}>  $links
     * @return array<string, mixed>
     */
    private function row(string $type, string $key, string $id, string $code, ?User $user, ?FieldTeam $team, mixed $receivedAt,
        array $status, array $notes, array $media, array $links): array
    {
        return [
            'type' => $type,
            'type_label' => self::TYPE_LABELS[$type],
            'work_type' => null,
            'client_request_id' => $key,
            'record_id' => $id,
            'code' => $code,
            'sender_user' => $user === null ? '-' : $user->name.' ('.$user->username.')',
            'sender_team' => $team === null ? '-' : $team->code.' · '.$team->name,
            'received_at' => $receivedAt,
            'acceptance' => 'DITERIMA',
            'status' => $status,
            'notes' => $notes,
            'media' => $media,
            'links' => $links,
        ];
    }
}
