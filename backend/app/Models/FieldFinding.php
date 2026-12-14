<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Temuan lapangan POSKO (WP-03). Saat ini satu jenis: P0 yang tidak dapat dituntaskan petugas.
 *
 * Temuan bukan pekerjaan selesai. TL Teknik memvalidasi lalu menentukan tindak lanjut ke POSKO
 * (P0 baru), ROW, atau HARSUS; atau menolak dengan alasan. Bukti parsial tetap tersimpan sebagai
 * media WO P0 asal (field_finding_id), sehingga histori P0 tidak dipindahkan atau dihapus.
 */
class FieldFinding extends Model
{
    use HasUuids;

    public const KIND_P0_TIDAK_TUNTAS = 'P0_TIDAK_TUNTAS';

    public const VALIDATION_MENUNGGU = 'MENUNGGU_VALIDASI';

    public const VALIDATION_DISETUJUI = 'DISETUJUI';

    public const VALIDATION_DITOLAK = 'DITOLAK';

    public const KIND_LABELS = [
        self::KIND_P0_TIDAK_TUNTAS => 'P0 tidak tuntas',
    ];

    public const VALIDATION_LABELS = [
        self::VALIDATION_MENUNGGU => 'Menunggu validasi TL Teknik',
        self::VALIDATION_DISETUJUI => 'Divalidasi, tindak lanjut dibuat',
        self::VALIDATION_DITOLAK => 'Ditolak TL Teknik',
    ];

    /** Tim tindak lanjut yang dapat dipilih TL Teknik; POSKO = P0 baru, bukan WO APKUK. */
    public const FOLLOW_UP_TEAMS = [WorkOrder::TEAM_POSKO, WorkOrder::TEAM_ROW, WorkOrder::TEAM_HARSUS];

    protected $fillable = [
        'code',
        'kind',
        'p0_item_id',
        'source_work_order_id',
        'origin_work_order_id',
        'pasila_session_id',
        'posko_id',
        'field_team_id',
        'penyulang_id',
        'section_name',
        'operational_date',
        'shift_code',
        'occurred_at',
        'reason',
        'notes',
        'latitude',
        'longitude',
        'asset_label',
        'target_snapshot',
        'validation_status',
        'validated_by_user_id',
        'validated_at',
        'validation_note',
        'follow_up_team_type',
        'follow_up_work_order_id',
        'client_request_id',
        'created_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'operational_date' => 'date',
            'occurred_at' => 'datetime',
            'validated_at' => 'datetime',
            'target_snapshot' => 'array',
        ];
    }

    public function p0Item(): BelongsTo
    {
        return $this->belongsTo(P0Item::class);
    }

    /** WO P0 yang tidak tuntas (berstatus SELESAI_DITERUSKAN setelah konversi). */
    public function sourceWorkOrder(): BelongsTo
    {
        return $this->belongsTo(WorkOrder::class, 'source_work_order_id');
    }

    /** WO harian tempat P0 ditemukan (bila P0 bersumber dari WO harian). */
    public function originWorkOrder(): BelongsTo
    {
        return $this->belongsTo(WorkOrder::class, 'origin_work_order_id');
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(PasilaSession::class, 'pasila_session_id');
    }

    public function posko(): BelongsTo
    {
        return $this->belongsTo(Posko::class);
    }

    public function fieldTeam(): BelongsTo
    {
        return $this->belongsTo(FieldTeam::class);
    }

    public function penyulang(): BelongsTo
    {
        return $this->belongsTo(Penyulang::class);
    }

    public function followUpWorkOrder(): BelongsTo
    {
        return $this->belongsTo(WorkOrder::class, 'follow_up_work_order_id');
    }

    /** P0 tindak lanjut POSKO yang diterbitkan dari temuan ini. */
    public function followUpP0(): HasOne
    {
        return $this->hasOne(P0Item::class, 'field_finding_id');
    }

    public function media(): HasMany
    {
        return $this->hasMany(WorkOrderMedia::class);
    }

    public function validatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'validated_by_user_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function kindLabel(): string
    {
        return self::KIND_LABELS[$this->kind] ?? $this->kind;
    }

    public function validationLabel(): string
    {
        return self::VALIDATION_LABELS[$this->validation_status] ?? $this->validation_status;
    }
}
