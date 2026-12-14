<?php

namespace App\Models;

use App\Services\ShiftService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Laporan gangguan internal (WP-06). Terpisah dari `gangguans` (riwayat SPS, sumber LEGACY_SPS).
 *
 * - Status pemulihan (BELUM_PULIH/PULIH) terpisah dari status validasi TL (MENUNGGU/PERLU_KOREKSI/
 *   DISETUJUI/DITOLAK): disetujui ≠ pulih, dan "diterima server" ≠ "tervalidasi".
 * - Durasi tidak disimpan; dihitung dari waktu kejadian dan waktu pulih.
 * - Nomor APKT opsional, tidak pernah dikarang; kesamaan dengan riwayat SPS hanya ditandai untuk TL.
 */
class IncidentReport extends Model
{
    use HasUuids;

    public const SOURCE_INTERNAL = 'INTERNAL';

    public const SOURCE_LEGACY_SPS = 'LEGACY_SPS';

    public const CHANNEL_MOBILE = 'MOBILE';

    public const CHANNEL_ADMIN = 'ADMIN';

    public const RECOVERY_BELUM = 'BELUM_PULIH';

    public const RECOVERY_PULIH = 'PULIH';

    public const RECOVERY_LABELS = [
        self::RECOVERY_BELUM => 'Belum pulih',
        self::RECOVERY_PULIH => 'Sudah pulih',
    ];

    public const VALIDATION_MENUNGGU = 'MENUNGGU';

    public const VALIDATION_PERLU_KOREKSI = 'PERLU_KOREKSI';

    public const VALIDATION_DISETUJUI = 'DISETUJUI';

    public const VALIDATION_DITOLAK = 'DITOLAK';

    public const VALIDATION_LABELS = [
        self::VALIDATION_MENUNGGU => 'Menunggu validasi TL',
        self::VALIDATION_PERLU_KOREKSI => 'Perlu koreksi',
        self::VALIDATION_DISETUJUI => 'Tervalidasi TL',
        self::VALIDATION_DITOLAK => 'Ditolak',
    ];

    public const SECTION_FROM_TL = 'TL';

    public const SECTION_FROM_KEYPOINT = 'KEYPOINT';

    protected $fillable = [
        'code', 'source', 'entry_channel', 'posko_id', 'field_team_id', 'penyulang_id', 'section_name', 'section_source',
        'no_tiang', 'keypoint_id', 'asset_label', 'latitude', 'longitude', 'gps_accuracy_m',
        'occurred_at', 'recovered_at', 'recovery_status', 'cause_code', 'cause_note', 'description', 'actions_taken',
        'apkt_number', 'validation_status', 'validation_note', 'validated_by_user_id', 'validated_at',
        'linked_gangguan_id', 'follow_up_work_order_id', 'reported_by_user_id', 'client_request_id', 'received_at',
    ];

    protected function casts(): array
    {
        return [
            'occurred_at' => 'datetime',
            'recovered_at' => 'datetime',
            'validated_at' => 'datetime',
            'received_at' => 'datetime',
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
            'gps_accuracy_m' => 'decimal:2',
        ];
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

    public function keypoint(): BelongsTo
    {
        return $this->belongsTo(Keypoint::class);
    }

    public function reportedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_by_user_id');
    }

    public function validatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'validated_by_user_id');
    }

    public function followUpWorkOrder(): BelongsTo
    {
        return $this->belongsTo(WorkOrder::class, 'follow_up_work_order_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(IncidentReportEvent::class)->orderBy('created_at');
    }

    public function media(): HasMany
    {
        return $this->hasMany(IncidentReportMedia::class)->orderBy('created_at');
    }

    /** Durasi padam (menit) hanya dari waktu kejadian dan waktu pulih; null bila belum pulih. */
    public function durationMinutes(): ?int
    {
        if ($this->occurred_at === null || $this->recovered_at === null) {
            return null;
        }

        return (int) floor($this->occurred_at->diffInSeconds($this->recovered_at, false) / 60);
    }

    public function durationLabel(): ?string
    {
        $minutes = $this->durationMinutes();
        if ($minutes === null) {
            return null;
        }

        return $minutes >= 60 ? intdiv($minutes, 60).' jam '.($minutes % 60).' menit' : $minutes.' menit';
    }

    public function isValidated(): bool
    {
        return $this->validation_status === self::VALIDATION_DISETUJUI;
    }

    public function recoveryLabel(): string
    {
        return self::RECOVERY_LABELS[$this->recovery_status] ?? (string) $this->recovery_status;
    }

    public function validationLabel(): string
    {
        return self::VALIDATION_LABELS[$this->validation_status] ?? (string) $this->validation_status;
    }

    /** Waktu terbaca dalam WIB, tanpa ISO mentah. */
    public static function wib(?\DateTimeInterface $at): ?string
    {
        return $at === null ? null : CarbonImmutable::instance($at)->setTimezone(ShiftService::TIMEZONE)->format('d/m/Y H:i').' WIB';
    }
}
