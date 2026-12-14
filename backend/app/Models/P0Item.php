<?php

namespace App\Models;

use App\Enums\WorkOrderStatus;
use App\Support\FieldWorkflowSchema;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Satu P0 POSKO. Pekerjaannya adalah WO P0 (work_order_id).
 *
 * Legacy (workflow_version NULL): usulan SYSTEM (menunggu ACC Admin) atau P0 manual Admin, selalu
 * terkait sesi PASILA dan sumber temuan PASILA/inspeksi. Semantik lama tetap dibaca apa adanya.
 *
 * P0 lapangan (workflow_version FIELD_V1, WP-03): dibuat petugas POSKO tanpa ACC awal dari WO harian
 * (source_work_order_id, tanpa sesi PASILA) atau dari sesi PASILA berjalan; hasil diverifikasi TL
 * Teknik lewat laporan WO P0. P0 tidak tuntas dikonversi menjadi temuan lapangan (FieldFinding).
 * P0 tindak lanjut POSKO dari temuan lapangan: origin ADMIN, source FIELD_FINDING.
 */
class P0Item extends Model
{
    use HasUuids;

    public const ORIGIN_SYSTEM = 'SYSTEM';

    public const ORIGIN_ADMIN = 'ADMIN';

    /** P0 lapangan yang dibuat petugas POSKO (WP-03). */
    public const ORIGIN_FIELD = 'FIELD';

    public const WORKFLOW_FIELD_V1 = 'FIELD_V1';

    public const SOURCE_PASILA_FINDING = 'PASILA_FINDING';

    public const SOURCE_INSPECTION_FINDING = 'INSPECTION_FINDING';

    /** P0 lapangan yang ditemukan saat mengerjakan WO harian POSKO (tanpa sesi PASILA). */
    public const SOURCE_WORK_ORDER = 'WORK_ORDER';

    /** P0 lapangan yang ditemukan saat patroli PASILA (sesi PASILA berjalan milik Posko). */
    public const SOURCE_PASILA_SESSION = 'PASILA_SESSION';

    /** P0 tindak lanjut POSKO yang diterbitkan TL Teknik dari temuan lapangan. */
    public const SOURCE_FIELD_FINDING = 'FIELD_FINDING';

    public const APPROVAL_MENUNGGU = 'MENUNGGU_ACC';

    public const APPROVAL_DISETUJUI = 'DISETUJUI';

    public const APPROVAL_DITOLAK = 'DITOLAK';

    public const APPROVAL_TIDAK_PERLU = 'TIDAK_PERLU';

    public const REPLACEMENT_TIDAK_PERLU = 'TIDAK_PERLU';

    public const REPLACEMENT_WAJIB = 'WAJIB';

    public const REPLACEMENT_TERPENUHI = 'TERPENUHI';

    /** Kategori monitoring (dihitung dari persetujuan, pengganti, dan status WO). */
    public const STAGE_MENUNGGU_ACC = 'MENUNGGU_ACC';

    public const STAGE_MENUNGGU_PENGGANTI = 'MENUNGGU_PENGGANTI';

    public const STAGE_DIGANTI = 'DITOLAK_SUDAH_DIGANTI';

    public const STAGE_AKTIF = 'AKTIF';

    public const STAGE_MENUNGGU_VERIFIKASI = 'MENUNGGU_VERIFIKASI';

    public const STAGE_SELESAI = 'SELESAI';

    public const STAGE_SELESAI_DITERUSKAN = 'SELESAI_DITERUSKAN';

    public const STAGE_TIDAK_DILANJUTKAN = 'TIDAK_DILANJUTKAN';

    /** Usulan SYSTEM ditolak tanpa kewajiban pengganti (aturan WP-03). */
    public const STAGE_DITOLAK = 'DITOLAK';

    /** P0 tidak tuntas yang sudah dikonversi menjadi temuan lapangan; bukan penyelesaian fisik. */
    public const STAGE_MENJADI_TEMUAN = 'MENJADI_TEMUAN';

    public const ORIGIN_LABELS = [
        self::ORIGIN_SYSTEM => 'Usulan SYSTEM',
        self::ORIGIN_ADMIN => 'Manual Admin',
        self::ORIGIN_FIELD => 'P0 lapangan (petugas POSKO)',
    ];

    public const SOURCE_LABELS = [
        self::SOURCE_PASILA_FINDING => 'Temuan PASILA',
        self::SOURCE_INSPECTION_FINDING => 'Temuan inspeksi tervalidasi',
        self::SOURCE_WORK_ORDER => 'Ditemukan saat WO harian',
        self::SOURCE_PASILA_SESSION => 'Ditemukan saat patroli PASILA',
        self::SOURCE_FIELD_FINDING => 'Tindak lanjut temuan lapangan',
    ];

    public const STAGE_LABELS = [
        self::STAGE_MENUNGGU_ACC => 'Menunggu ACC Admin',
        self::STAGE_MENUNGGU_PENGGANTI => 'Ditolak (catatan lama: pengganti pernah diwajibkan, kini tidak wajib)',
        self::STAGE_DIGANTI => 'Ditolak, pengganti sudah dibuat',
        self::STAGE_DITOLAK => 'Usulan ditolak',
        self::STAGE_AKTIF => 'Aktif (dikerjakan POSKO)',
        self::STAGE_MENUNGGU_VERIFIKASI => 'Selesai dilaporkan, menunggu verifikasi',
        self::STAGE_SELESAI => 'Selesai',
        self::STAGE_SELESAI_DITERUSKAN => 'Selesai diteruskan',
        self::STAGE_TIDAK_DILANJUTKAN => 'WO dibatalkan',
        self::STAGE_MENJADI_TEMUAN => 'Tidak tuntas, menjadi temuan',
    ];

    protected $fillable = [
        'code',
        'pasila_session_id',
        'sequence',
        'posko_id',
        'penyulang_id',
        'section_key',
        'section_name',
        'origin',
        'source_type',
        'pasila_finding_id',
        'inspection_finding_id',
        'active_source_key',
        'source_snapshot',
        'description',
        'recommendation',
        'approval_status',
        'replacement_status',
        'replaces_p0_item_id',
        'work_order_id',
        'created_by_user_id',
        'reviewed_by_user_id',
        'reviewed_at',
        'review_note',
        'workflow_version',
        'source_work_order_id',
        'field_team_id',
        'field_finding_id',
        'operational_date',
        'shift_code',
        'occurred_at',
        'latitude',
        'longitude',
        'asset_label',
        'client_request_id',
    ];

    protected function casts(): array
    {
        return [
            'sequence' => 'integer',
            'source_snapshot' => 'array',
            'recommendation' => 'array',
            'reviewed_at' => 'datetime',
            'operational_date' => 'date',
            'occurred_at' => 'datetime',
        ];
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(PasilaSession::class, 'pasila_session_id');
    }

    public function posko(): BelongsTo
    {
        return $this->belongsTo(Posko::class);
    }

    public function penyulang(): BelongsTo
    {
        return $this->belongsTo(Penyulang::class);
    }

    public function pasilaFinding(): BelongsTo
    {
        return $this->belongsTo(PasilaFinding::class);
    }

    public function inspectionFinding(): BelongsTo
    {
        return $this->belongsTo(InspectionFinding::class);
    }

    public function workOrder(): BelongsTo
    {
        return $this->belongsTo(WorkOrder::class);
    }

    public function replaces(): BelongsTo
    {
        return $this->belongsTo(self::class, 'replaces_p0_item_id');
    }

    public function replacement(): HasOne
    {
        return $this->hasOne(self::class, 'replaces_p0_item_id');
    }

    /** WO harian tempat P0 lapangan ditemukan. */
    public function sourceWorkOrder(): BelongsTo
    {
        return $this->belongsTo(WorkOrder::class, 'source_work_order_id');
    }

    public function fieldTeam(): BelongsTo
    {
        return $this->belongsTo(FieldTeam::class);
    }

    /** Temuan lapangan hasil konversi P0 ini (P0 tidak tuntas). Hanya ada bila skema WP-03 tersedia. */
    public function finding(): HasOne
    {
        return $this->hasOne(FieldFinding::class, 'p0_item_id');
    }

    /** Temuan lapangan yang menjadi sumber P0 tindak lanjut ini. */
    public function sourceFinding(): BelongsTo
    {
        return $this->belongsTo(FieldFinding::class, 'field_finding_id');
    }

    public function isFieldWorkflow(): bool
    {
        return $this->workflow_version === self::WORKFLOW_FIELD_V1;
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by_user_id');
    }

    /**
     * Tahap monitoring pekerjaan P0 khusus. SELESAI berarti pekerjaan selesai,
     * bukan pemenuhan kuota (P0 tidak memiliki target minimal per shift).
     */
    public function stage(): string
    {
        if ($this->approval_status === self::APPROVAL_MENUNGGU) {
            return self::STAGE_MENUNGGU_ACC;
        }
        if ($this->approval_status === self::APPROVAL_DITOLAK) {
            return match ($this->replacement_status) {
                self::REPLACEMENT_TERPENUHI => self::STAGE_DIGANTI,
                // Baris lama yang tercatat WAJIB tetap dibaca apa adanya (kewajiban sudah dihapus).
                self::REPLACEMENT_WAJIB => self::STAGE_MENUNGGU_PENGGANTI,
                default => self::STAGE_DITOLAK,
            };
        }

        return match ($this->workOrder?->status) {
            WorkOrderStatus::Selesai => self::STAGE_SELESAI,
            WorkOrderStatus::SelesaiDiteruskan => $this->hasConvertedFinding()
                ? self::STAGE_MENJADI_TEMUAN
                : self::STAGE_SELESAI_DITERUSKAN,
            WorkOrderStatus::MenungguVerifikasi => self::STAGE_MENUNGGU_VERIFIKASI,
            WorkOrderStatus::Dibatalkan => self::STAGE_TIDAK_DILANJUTKAN,
            default => self::STAGE_AKTIF,
        };
    }

    /**
     * Konversi P0 → temuan hanya ada pada skema WP-03; tanpa skema dianggap tidak ada (mode legacy).
     */
    public function hasConvertedFinding(): bool
    {
        if (! FieldWorkflowSchema::ready()) {
            return false;
        }

        return $this->relationLoaded('finding') ? $this->finding !== null : $this->finding()->exists();
    }

    /** P0 aktif yang shift kerjanya sudah berakhir: belum ditangani, perlu perhatian TL Teknik. */
    public function isOverdue(?CarbonInterface $now = null): bool
    {
        $wo = $this->workOrder;

        return $wo !== null && $wo->status->isActive() && $wo->due_at !== null && $wo->due_at->lt($now ?? now());
    }

    public function stageLabel(): string
    {
        return self::STAGE_LABELS[$this->stage()];
    }

    public function originLabel(): string
    {
        return self::ORIGIN_LABELS[$this->origin] ?? $this->origin;
    }

    public function sourceLabel(): string
    {
        return self::SOURCE_LABELS[$this->source_type] ?? $this->source_type;
    }
}
