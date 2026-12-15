<?php

namespace App\Services\Incident;

use App\Models\AuditLog;
use App\Models\FieldTeam;
use App\Models\IncidentReport;
use App\Models\IncidentReportEvent;
use App\Models\IncidentReportMedia;
use App\Models\Keypoint;
use App\Models\Penyulang;
use App\Models\Posko;
use App\Models\ReferenceCode;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\Audit\AuditLogger;
use App\Services\ShiftService;
use App\Services\Work\IdempotentSubmission;
use App\Services\Work\MediaStore;
use App\Services\Work\WorkflowConflictException;
use App\Support\FeatureAccessDenied;
use App\Support\IncidentReportSchema;
use App\Support\PenyulangName;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * WP-06 — laporan gangguan internal.
 *
 * - POSKO membuat laporan (sedang berlangsung atau sudah pulih) tanpa sesi PASILA/WO aktif;
 *   server menerima → status validasi MENUNGGU. "Diterima" ≠ "tervalidasi".
 * - TL (Admin) menyetujui, meminta koreksi, atau menolak dengan alasan. Validasi terpisah dari
 *   pemulihan. Tidak ada WO otomatis; TL dapat menautkan WO tindak lanjut yang dibuat lewat alur WO.
 * - Setiap perubahan tercatat di incident_report_events (sebelum/sesudah) dan audit log.
 * - Duplikat (APKT sama / penyulang + waktu berdekatan / riwayat SPS) hanya ditandai, tidak pernah
 *   digabung otomatis. Riwayat SPS (`gangguans`) tidak pernah diubah.
 *
 * Validasi TL adalah default development, bukan prosedur resmi PLN.
 */
class IncidentReportService
{
    private const FUTURE_TOLERANCE_MINUTES = 10;

    private const MAX_PHOTOS = 10;

    /** Field yang boleh dikoreksi (mobile hanya saat PERLU_KOREKSI; TL saat MENUNGGU/PERLU_KOREKSI). */
    public const CORRECTABLE = ['penyulang_id', 'no_tiang', 'keypoint_id', 'asset_label', 'latitude', 'longitude', 'occurred_at', 'recovered_at', 'cause_code', 'cause_note', 'description', 'actions_taken', 'apkt_number'];

    public function __construct(
        private readonly MediaStore $media,
        private readonly AuditLogger $audit,
    ) {}

    public static function enabled(): bool
    {
        return (bool) config('incident.reporting.enabled', false);
    }

    public function assertEnabled(): void
    {
        if (! self::enabled()) {
            throw new FeatureAccessDenied('Laporan gangguan internal belum diaktifkan di server (INCIDENT_REPORTING_DISABLED).', 'INCIDENT_REPORTING_DISABLED');
        }
    }

    public static function poskoTeam(User $account): FieldTeam
    {
        $team = $account->fieldTeam;
        if ($account->role !== User::ROLE_POSKO || $team === null || $team->role !== WorkOrder::TEAM_POSKO || $team->posko_id === null) {
            throw new FeatureAccessDenied('Hanya akun tim POSKO yang dapat membuat laporan gangguan lapangan.', 'INCIDENT_POSKO_ONLY');
        }

        return $team;
    }

    /**
     * Laporan dari aplikasi POSKO.
     *
     * @param  array<string, mixed>  $data
     * @param  array<int, UploadedFile>  $photos
     */
    public function createFromMobile(User $account, array $data, array $photos, string $captureSource = 'CAMERA'): IncidentReport
    {
        $this->assertEnabled();
        $team = self::poskoTeam($account);
        IncidentReportSchema::assertAvailable();

        return $this->create($account, $team, $team->posko, IncidentReport::CHANNEL_MOBILE, $data, $photos, $captureSource, null);
    }

    /**
     * Entri cadangan TL lewat Web Admin (mis. laporan telepon). Alasan wajib dan diaudit.
     *
     * @param  array<string, mixed>  $data
     * @param  array<int, UploadedFile>  $photos
     */
    public function createFromAdmin(User $admin, array $data, array $photos): IncidentReport
    {
        $this->assertEnabled();
        IncidentReportSchema::assertAvailable();
        $posko = Posko::query()->whereKey($data['posko_id'] ?? null)->where('is_active', true)->first();
        if ($posko === null) {
            throw ValidationException::withMessages(['posko_id' => 'Pilih POSKO aktif.']);
        }
        $reason = $this->text($data['admin_reason'] ?? null);
        if ($reason === null || mb_strlen($reason) < 5) {
            throw ValidationException::withMessages(['admin_reason' => 'Isi alasan entri lewat Web Admin (mis. laporan via telepon dari POSKO).']);
        }

        return $this->create($admin, null, $posko, IncidentReport::CHANNEL_ADMIN, $data, $photos, 'ADMIN_UPLOAD', $reason);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, UploadedFile>  $photos
     */
    private function create(User $actor, ?FieldTeam $team, Posko $posko, string $channel, array $data, array $photos, string $captureSource, ?string $adminReason): IncidentReport
    {
        $occurredAt = $this->time($data['occurred_at'] ?? null, 'occurred_at');
        $recoveredAt = $this->time($data['recovered_at'] ?? null, 'recovered_at');
        $photos = array_values(array_filter($photos, fn ($file) => $file instanceof UploadedFile));

        return IdempotentSubmission::run(
            IncidentReport::class,
            $data['client_request_id'] ?? null,
            $team !== null ? ['posko_id', $team->posko_id, 'POSKO lain'] : ['reported_by_user_id', $actor->getKey(), 'pengguna lain'],
            array_filter([
                'penyulang_id' => (string) ($data['penyulang_id'] ?? ''),
                'occurred_at' => $occurredAt === null ? null : fn (IncidentReport $r) => $r->occurred_at?->equalTo($occurredAt) ?? false,
                // Dibandingkan dengan isi saat diterima (event CREATED), bukan nilai terkini yang
                // mungkin sudah diperbarui lewat pemulihan/koreksi.
                'recovered_at' => fn (IncidentReport $r) => self::createdValue($r, 'recovered_at') === $recoveredAt?->utc()->toIso8601String(),
                'description' => IdempotentSubmission::text($data['description'] ?? null),
                'no_tiang' => IdempotentSubmission::text($data['no_tiang'] ?? null),
                'apkt_number' => IdempotentSubmission::text($data['apkt_number'] ?? null),
                'cause_code' => IdempotentSubmission::text($data['cause_code'] ?? null),
                'latitude' => IdempotentSubmission::decimal($data['latitude'] ?? null, 7),
                'longitude' => IdempotentSubmission::decimal($data['longitude'] ?? null, 7),
                'photos' => fn (IncidentReport $r) => IdempotentSubmission::sameList(
                    $r->media()->where('photo_type', IncidentReportMedia::TYPE_KEJADIAN)->pluck('sha256')->all(),
                    IdempotentSubmission::hashes($photos),
                ),
            ], fn ($value) => $value !== null),
            fn () => $this->createNow($actor, $team, $posko, $channel, $data, $photos, $captureSource, $adminReason, $occurredAt, $recoveredAt),
        );
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, UploadedFile>  $photos
     */
    private function createNow(User $actor, ?FieldTeam $team, Posko $posko, string $channel, array $data, array $photos, string $captureSource, ?string $adminReason, ?CarbonImmutable $occurredAt, ?CarbonImmutable $recoveredAt): IncidentReport
    {
        if ($occurredAt === null) {
            throw ValidationException::withMessages(['occurred_at' => 'Waktu kejadian gangguan wajib diisi.']);
        }
        $fields = $this->fields($data, $occurredAt, $recoveredAt);
        if (count($photos) > self::MAX_PHOTOS) {
            throw ValidationException::withMessages(['photos' => 'Maksimal '.self::MAX_PHOTOS.' foto.']);
        }

        $receivedAt = CarbonImmutable::now();
        $stored = [];
        try {
            foreach ($photos as $photo) {
                $stored[] = $this->media->store($photo, 'incidents/'.$receivedAt->format('Ym'));
            }

            return $this->withCodeRetry(fn () => DB::transaction(function () use ($actor, $team, $posko, $channel, $data, $fields, $stored, $captureSource, $adminReason, $receivedAt): IncidentReport {
                $report = IncidentReport::create($fields + [
                    'code' => $this->nextCode($receivedAt),
                    'source' => IncidentReport::SOURCE_INTERNAL,
                    'entry_channel' => $channel,
                    'posko_id' => $posko->getKey(),
                    'field_team_id' => $team?->getKey(),
                    'validation_status' => IncidentReport::VALIDATION_MENUNGGU,
                    'reported_by_user_id' => $actor->getKey(),
                    'client_request_id' => $data['client_request_id'] ?? null,
                    'received_at' => $receivedAt->utc(),
                ]);
                $event = $this->event($report, IncidentReportEvent::TYPE_CREATED, $actor, $team, $adminReason, null, $this->state($report));
                foreach ($stored as $file) {
                    $report->media()->create($file + [
                        'incident_report_event_id' => $event->getKey(),
                        'photo_type' => IncidentReportMedia::TYPE_KEJADIAN,
                        'capture_source' => $captureSource,
                        'uploaded_by_user_id' => $actor->getKey(),
                        'uploaded_at' => $receivedAt->utc(),
                    ]);
                }
                $this->audit->record('incident_report', $report->getKey(), $report->code, AuditLog::ACTION_CREATED, null, $this->state($report), $actor, $adminReason, $team);

                return $report;
            }));
        } catch (Throwable $e) {
            $this->media->discard($stored);
            throw $e;
        }
    }

    /**
     * Pembaruan pemulihan dari POSKO pemilik (laporan yang masih BELUM_PULIH).
     *
     * @param  array{recovered_at?: mixed, actions_taken?: mixed, client_request_id?: mixed}  $data
     * @param  array<int, UploadedFile>  $photos
     */
    public function updateRecovery(IncidentReport $report, User $account, array $data, array $photos): IncidentReport
    {
        $this->assertEnabled();
        $team = self::poskoTeam($account);
        IncidentReportSchema::assertAvailable();
        $recoveredAt = $this->time($data['recovered_at'] ?? null, 'recovered_at');
        if ($recoveredAt === null) {
            throw ValidationException::withMessages(['recovered_at' => 'Waktu pulih wajib diisi.']);
        }
        $key = $this->text($data['client_request_id'] ?? null);
        $photos = array_values(array_filter($photos, fn ($file) => $file instanceof UploadedFile));

        if ($key !== null && ($existing = IncidentReportEvent::query()->where('client_request_id', $key)->first()) !== null) {
            $same = $existing->incident_report_id === $report->getKey()
                && $existing->event_type === IncidentReportEvent::TYPE_RECOVERY
                && ($existing->after['recovered_at'] ?? null) === $recoveredAt->utc()->toIso8601String()
                && ($existing->after['actions_taken'] ?? null) === ($this->text($data['actions_taken'] ?? null) ?? $existing->before['actions_taken'] ?? null)
                && IdempotentSubmission::sameList($existing->media()->pluck('sha256')->all(), IdempotentSubmission::hashes($photos));
            if (! $same) {
                throw ValidationException::withMessages(['client_request_id' => 'client_request_id sudah dipakai untuk permintaan dengan isi berbeda. Gunakan ID baru untuk pengiriman baru.']);
            }

            return $report->fresh();
        }

        $stored = [];
        try {
            foreach ($photos as $photo) {
                $stored[] = $this->media->store($photo, 'incidents/'.now()->format('Ym'));
            }

            return DB::transaction(function () use ($report, $account, $team, $data, $recoveredAt, $key, $stored): IncidentReport {
                /** @var IncidentReport $locked */
                $locked = IncidentReport::query()->whereKey($report->getKey())->lockForUpdate()->firstOrFail();
                if ($locked->validation_status === IncidentReport::VALIDATION_DITOLAK) {
                    throw new WorkflowConflictException('Laporan sudah ditolak TL; pembaruan tidak diterima.', 'INCIDENT_CLOSED', $this->state($locked));
                }
                if ($locked->recovery_status === IncidentReport::RECOVERY_PULIH) {
                    throw new WorkflowConflictException('Laporan sudah tercatat pulih. Perubahan waktu pulih dilakukan lewat koreksi TL.', 'INCIDENT_ALREADY_RECOVERED', $this->state($locked));
                }
                if ($recoveredAt->lt(CarbonImmutable::instance($locked->occurred_at))) {
                    throw ValidationException::withMessages(['recovered_at' => 'Waktu pulih tidak boleh sebelum waktu kejadian.']);
                }
                $before = $this->state($locked);
                $changes = [
                    'recovered_at' => $recoveredAt->utc(),
                    'recovery_status' => IncidentReport::RECOVERY_PULIH,
                    'actions_taken' => $this->text($data['actions_taken'] ?? null) ?? $locked->actions_taken,
                ];
                $note = null;
                if ($locked->validation_status === IncidentReport::VALIDATION_DISETUJUI) {
                    // Data analitik berubah setelah validasi → validasi ulang oleh TL.
                    $changes += ['validation_status' => IncidentReport::VALIDATION_MENUNGGU, 'validated_at' => null, 'validated_by_user_id' => null];
                    $note = 'Data pemulihan masuk setelah validasi; laporan kembali menunggu validasi TL.';
                }
                $locked->forceFill($changes)->save();
                $event = $this->event($locked, IncidentReportEvent::TYPE_RECOVERY, $account, $team, $note, $before, $this->state($locked), $key);
                foreach ($stored as $file) {
                    $locked->media()->create($file + [
                        'incident_report_event_id' => $event->getKey(),
                        'photo_type' => IncidentReportMedia::TYPE_PEMULIHAN,
                        'capture_source' => 'CAMERA',
                        'uploaded_by_user_id' => $account->getKey(),
                        'uploaded_at' => now(),
                    ]);
                }
                $this->audit->record('incident_report', $locked->getKey(), $locked->code, AuditLog::ACTION_UPDATED, $before, $this->state($locked), $account, 'Pembaruan pemulihan', $team);

                return $locked;
            });
        } catch (UniqueConstraintViolationException $e) {
            $this->media->discard($stored);
            if ($key !== null && IncidentReportEvent::query()->where('client_request_id', $key)->exists()) {
                return $report->fresh();
            }
            throw $e;
        } catch (Throwable $e) {
            $this->media->discard($stored);
            throw $e;
        }
    }

    public function requestCorrection(IncidentReport $report, User $admin, string $note): IncidentReport
    {
        return $this->transition($report, $admin, [IncidentReport::VALIDATION_MENUNGGU], IncidentReport::VALIDATION_PERLU_KOREKSI, IncidentReportEvent::TYPE_CORRECTION_REQUESTED, $this->required($note, 'note', 'Tuliskan data yang perlu dikoreksi.'), AuditLog::ACTION_UPDATED);
    }

    /**
     * Validasi TL. Cegah hitung ganda tanpa menggabungkan otomatis:
     * - laporan internal lain yang sudah DISETUJUI dengan nomor APKT sama → ditolak (409); tolak
     *   salah satunya sebagai duplikat atau perbaiki nomornya;
     * - laporan internal tervalidasi pada penyulang + rentang waktu yang sama, atau riwayat SPS
     *   pada penyulang + tanggal yang sama yang belum ditautkan → TL wajib menautkan/menolak, atau
     *   mengonfirmasi eksplisit bahwa kejadiannya berbeda (tercatat di catatan validasi).
     */
    public function approve(IncidentReport $report, User $admin, ?string $note, bool $confirmDistinct = false): IncidentReport
    {
        IncidentReportSchema::assertAvailable();
        $note = $this->text($note);
        $blockers = $this->duplicateBlockers($report);
        if ($blockers['hard'] !== []) {
            throw new WorkflowConflictException('Nomor APKT sama dengan laporan internal yang sudah tervalidasi ('.implode(', ', $blockers['hard']).'). Tolak laporan ini sebagai duplikat atau perbaiki nomor APKT.', 'INCIDENT_DUPLICATE_APKT', ['duplicates' => $blockers['hard']]);
        }
        if ($blockers['soft'] !== []) {
            if (! $confirmDistinct) {
                throw new WorkflowConflictException('Ada kemungkinan kejadian yang sama ('.implode(', ', $blockers['soft']).'). Tautkan ke riwayat SPS, tolak sebagai duplikat, atau konfirmasi bahwa kejadiannya berbeda.', 'INCIDENT_POSSIBLE_DUPLICATE', ['possible_duplicates' => $blockers['soft']]);
            }
            $note = trim(($note ?? '').' [Dikonfirmasi TL berbeda dari: '.implode(', ', $blockers['soft']).']');
        }

        return $this->transition($report, $admin, [IncidentReport::VALIDATION_MENUNGGU], IncidentReport::VALIDATION_DISETUJUI, IncidentReportEvent::TYPE_APPROVED, $note, AuditLog::ACTION_APPROVED);
    }

    /** @return array{hard: array<int, string>, soft: array<int, string>} */
    public function duplicateBlockers(IncidentReport $report): array
    {
        $candidates = $this->possibleDuplicates($report);
        $hard = [];
        $soft = [];
        foreach ($candidates['internal'] as $other) {
            if ($other->validation_status !== IncidentReport::VALIDATION_DISETUJUI) {
                continue; // laporan yang belum tervalidasi tidak masuk angka; cukup ditandai di halaman detail
            }
            if ($report->apkt_number !== null && $other->apkt_number === $report->apkt_number) {
                $hard[] = $other->code;
            } else {
                $soft[] = $other->code;
            }
        }
        if ($report->linked_gangguan_id === null) {
            foreach ($candidates['legacy'] as $legacy) {
                // APKT = id_gangguan sudah dianggap tumpang tindih oleh IncidentReader (tidak terhitung ganda).
                if ($report->apkt_number === null || $legacy->id_gangguan !== $report->apkt_number) {
                    $soft[] = 'SPS '.$legacy->id_gangguan;
                }
            }
        }

        return ['hard' => array_values(array_unique($hard)), 'soft' => array_values(array_unique($soft))];
    }

    public function reject(IncidentReport $report, User $admin, string $reason): IncidentReport
    {
        return $this->transition($report, $admin, [IncidentReport::VALIDATION_MENUNGGU, IncidentReport::VALIDATION_PERLU_KOREKSI], IncidentReport::VALIDATION_DITOLAK, IncidentReportEvent::TYPE_REJECTED, $this->required($reason, 'reason', 'Alasan penolakan wajib diisi.'), AuditLog::ACTION_REJECTED);
    }

    /**
     * Koreksi data. TL: saat MENUNGGU/PERLU_KOREKSI (catatan wajib). POSKO pemilik: hanya saat
     * PERLU_KOREKSI. Hasil koreksi selalu kembali MENUNGGU validasi.
     *
     * @param  array<string, mixed>  $input
     * @param  array<int, UploadedFile>  $photos
     */
    public function correct(IncidentReport $report, User $actor, array $input, ?string $note, array $photos = [], ?string $clientRequestId = null): IncidentReport
    {
        IncidentReportSchema::assertAvailable();
        $isAdmin = $actor->role === User::ROLE_ADMIN;
        $team = $isAdmin ? null : self::poskoTeam($actor);
        if (! $isAdmin) {
            $this->assertEnabled();
        }
        $note = $isAdmin ? $this->required((string) $note, 'note', 'Catatan koreksi wajib diisi.') : $this->text($note);
        $input = array_intersect_key($input, array_flip(self::CORRECTABLE));
        $photos = array_values(array_filter($photos, fn ($file) => $file instanceof UploadedFile));

        if ($clientRequestId !== null && ($existing = IncidentReportEvent::query()->where('client_request_id', $clientRequestId)->first()) !== null) {
            if ($existing->incident_report_id !== $report->getKey() || $existing->event_type !== IncidentReportEvent::TYPE_CORRECTED) {
                throw ValidationException::withMessages(['client_request_id' => 'client_request_id sudah dipakai untuk permintaan lain.']);
            }
            if (! $this->sameCorrection($existing, $input, $note)) {
                throw ValidationException::withMessages(['client_request_id' => 'client_request_id sudah dipakai untuk koreksi dengan isi berbeda. Gunakan ID baru untuk koreksi baru.']);
            }

            return $report->fresh();
        }

        $stored = [];
        try {
            foreach ($photos as $photo) {
                $stored[] = $this->media->store($photo, 'incidents/'.now()->format('Ym'));
            }

            return DB::transaction(function () use ($report, $actor, $team, $isAdmin, $input, $note, $stored, $clientRequestId): IncidentReport {
                /** @var IncidentReport $locked */
                $locked = IncidentReport::query()->whereKey($report->getKey())->lockForUpdate()->firstOrFail();
                $allowed = $isAdmin ? [IncidentReport::VALIDATION_MENUNGGU, IncidentReport::VALIDATION_PERLU_KOREKSI] : [IncidentReport::VALIDATION_PERLU_KOREKSI];
                if (! in_array($locked->validation_status, $allowed, true)) {
                    throw new WorkflowConflictException('Laporan tidak dalam status yang dapat dikoreksi ('.$locked->validationLabel().').', 'INCIDENT_NOT_CORRECTABLE', $this->state($locked));
                }
                $merged = array_merge([
                    'penyulang_id' => $locked->penyulang_id,
                    'no_tiang' => $locked->no_tiang,
                    'keypoint_id' => $locked->keypoint_id,
                    'asset_label' => $locked->asset_label,
                    'latitude' => $locked->latitude,
                    'longitude' => $locked->longitude,
                    'cause_code' => $locked->cause_code,
                    'cause_note' => $locked->cause_note,
                    'description' => $locked->description,
                    'actions_taken' => $locked->actions_taken,
                    'apkt_number' => $locked->apkt_number,
                ], $input);
                $occurredAt = array_key_exists('occurred_at', $input) ? $this->time($input['occurred_at'], 'occurred_at') : CarbonImmutable::instance($locked->occurred_at);
                $recoveredAt = array_key_exists('recovered_at', $input) ? $this->time($input['recovered_at'], 'recovered_at') : ($locked->recovered_at ? CarbonImmutable::instance($locked->recovered_at) : null);
                if ($occurredAt === null) {
                    throw ValidationException::withMessages(['occurred_at' => 'Waktu kejadian gangguan wajib diisi.']);
                }
                $before = $this->state($locked);
                $locked->forceFill($this->fields($merged, $occurredAt, $recoveredAt) + [
                    'validation_status' => IncidentReport::VALIDATION_MENUNGGU,
                    'validation_note' => null,
                ])->save();
                $event = $this->event($locked, IncidentReportEvent::TYPE_CORRECTED, $actor, $team, $note, $before, $this->state($locked), $clientRequestId);
                foreach ($stored as $file) {
                    $locked->media()->create($file + [
                        'incident_report_event_id' => $event->getKey(),
                        'photo_type' => IncidentReportMedia::TYPE_KOREKSI,
                        'capture_source' => $isAdmin ? 'ADMIN_UPLOAD' : 'CAMERA',
                        'uploaded_by_user_id' => $actor->getKey(),
                        'uploaded_at' => now(),
                    ]);
                }
                $this->audit->record('incident_report', $locked->getKey(), $locked->code, AuditLog::ACTION_UPDATED, $before, $this->state($locked), $actor, $note, $team);

                return $locked;
            });
        } catch (Throwable $e) {
            $this->media->discard($stored);
            throw $e;
        }
    }

    /** TL menautkan laporan internal ke riwayat SPS (APKT) yang sama; kosong = lepas tautan. Tidak mengubah SPS. */
    public function linkLegacy(IncidentReport $report, User $admin, ?string $idGangguan, string $note): IncidentReport
    {
        IncidentReportSchema::assertAvailable();
        $idGangguan = $this->text($idGangguan);
        $note = $this->required($note, 'note', 'Catatan alasan penautan wajib diisi.');
        if ($idGangguan !== null && ! DB::table('gangguans')->where('id_gangguan', $idGangguan)->exists()) {
            throw ValidationException::withMessages(['linked_gangguan_id' => 'ID gangguan SPS tidak ditemukan di riwayat.']);
        }

        return $this->mutate($report, $admin, ['linked_gangguan_id' => $idGangguan], IncidentReportEvent::TYPE_LEGACY_LINKED, $note);
    }

    /** TL menautkan WO tindak lanjut yang dibuat lewat alur WO yang ada. Tidak membuat WO. */
    public function linkFollowUp(IncidentReport $report, User $admin, string $workOrderCode, ?string $note): IncidentReport
    {
        IncidentReportSchema::assertAvailable();
        $workOrder = WorkOrder::query()->where('code', trim($workOrderCode))->first();
        if ($workOrder === null) {
            throw ValidationException::withMessages(['work_order_code' => 'Kode WO tidak ditemukan.']);
        }
        if ($report->validation_status !== IncidentReport::VALIDATION_DISETUJUI) {
            throw new WorkflowConflictException('Tindak lanjut hanya untuk laporan yang sudah divalidasi TL.', 'INCIDENT_NOT_VALIDATED', $this->state($report));
        }

        return $this->mutate($report, $admin, ['follow_up_work_order_id' => $workOrder->getKey()], IncidentReportEvent::TYPE_FOLLOW_UP_LINKED, $this->text($note) ?? 'WO '.$workOrder->code);
    }

    /**
     * Penanda kemungkinan duplikat untuk ditinjau TL (tidak pernah digabung otomatis).
     *
     * @return array{internal: Collection<int, IncidentReport>, legacy: Collection<int, object>}
     */
    public function possibleDuplicates(IncidentReport $report): array
    {
        $window = max(1, (int) config('incident.duplicate_window_minutes', 120));
        $occurred = CarbonImmutable::instance($report->occurred_at);
        $internal = IncidentReport::query()
            ->whereKeyNot($report->getKey())
            ->where('validation_status', '!=', IncidentReport::VALIDATION_DITOLAK)
            ->where(function ($q) use ($report, $occurred, $window) {
                $q->where(fn ($inner) => $inner->where('penyulang_id', $report->penyulang_id)
                    ->whereBetween('occurred_at', [$occurred->subMinutes($window)->utc(), $occurred->addMinutes($window)->utc()]));
                if ($report->apkt_number !== null) {
                    $q->orWhere('apkt_number', $report->apkt_number);
                }
            })
            ->orderBy('occurred_at')->limit(20)->get();

        $legacy = collect();
        $penyulang = $report->penyulang;
        $localDate = $occurred->setTimezone(ShiftService::TIMEZONE)->toDateString();
        $legacyQuery = DB::table('gangguans')->select(['id_gangguan', 'tanggal_kejadian', 'penyulang', 'lepas', 'masuk', 'penyebab', 'no_tiang']);
        $legacyQuery->where(function ($q) use ($report, $penyulang, $localDate) {
            if ($penyulang !== null) {
                $q->where(fn ($inner) => $inner->whereDate('tanggal_kejadian', $localDate)
                    ->whereIn(DB::raw(PenyulangName::sqlNormalized('penyulang')), PenyulangName::sourceNames($penyulang)));
            }
            if ($report->apkt_number !== null) {
                $q->orWhere('id_gangguan', $report->apkt_number);
            }
        });
        if ($penyulang !== null || $report->apkt_number !== null) {
            $legacy = $legacyQuery->limit(20)->get();
        }

        return ['internal' => $internal, 'legacy' => $legacy];
    }

    // ------------------------------------------------------------------ internal

    private static function createdValue(IncidentReport $report, string $key): mixed
    {
        $after = $report->events()->where('event_type', IncidentReportEvent::TYPE_CREATED)->first()?->after;

        return is_array($after) ? ($after[$key] ?? null) : null;
    }

    /**
     * @param  array<int, string>  $from
     */
    private function transition(IncidentReport $report, User $admin, array $from, string $to, string $eventType, ?string $note, string $auditAction): IncidentReport
    {
        IncidentReportSchema::assertAvailable();

        return DB::transaction(function () use ($report, $admin, $from, $to, $eventType, $note, $auditAction): IncidentReport {
            /** @var IncidentReport $locked */
            $locked = IncidentReport::query()->whereKey($report->getKey())->lockForUpdate()->firstOrFail();
            if (! in_array($locked->validation_status, $from, true)) {
                throw new WorkflowConflictException('Status laporan sudah berubah ('.$locked->validationLabel().'). Muat ulang halaman.', 'INCIDENT_STATUS_CHANGED', $this->state($locked));
            }
            $before = $this->state($locked);
            $locked->forceFill([
                'validation_status' => $to,
                'validation_note' => $note,
                'validated_by_user_id' => $admin->getKey(),
                'validated_at' => now(),
            ])->save();
            $this->event($locked, $eventType, $admin, null, $note, $before, $this->state($locked));
            $this->audit->record('incident_report', $locked->getKey(), $locked->code, $auditAction, $before, $this->state($locked), $admin, $note);

            return $locked;
        });
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private function mutate(IncidentReport $report, User $admin, array $changes, string $eventType, ?string $note): IncidentReport
    {
        return DB::transaction(function () use ($report, $admin, $changes, $eventType, $note): IncidentReport {
            /** @var IncidentReport $locked */
            $locked = IncidentReport::query()->whereKey($report->getKey())->lockForUpdate()->firstOrFail();
            $before = $this->state($locked);
            $locked->forceFill($changes)->save();
            $this->event($locked, $eventType, $admin, null, $note, $before, $this->state($locked));
            $this->audit->record('incident_report', $locked->getKey(), $locked->code, AuditLog::ACTION_UPDATED, $before, $this->state($locked), $admin, $note);

            return $locked;
        });
    }

    /**
     * Field tersimpan yang sudah divalidasi (dipakai saat membuat dan mengoreksi).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function fields(array $data, CarbonImmutable $occurredAt, ?CarbonImmutable $recoveredAt): array
    {
        $penyulang = Penyulang::query()->whereKey($data['penyulang_id'] ?? null)->first();
        if ($penyulang === null || ! $penyulang->is_active) {
            throw ValidationException::withMessages(['penyulang_id' => 'Pilih penyulang aktif.']);
        }
        $now = CarbonImmutable::now();
        if ($occurredAt->gt($now->addMinutes(self::FUTURE_TOLERANCE_MINUTES))) {
            throw ValidationException::withMessages(['occurred_at' => 'Waktu kejadian tidak boleh di masa depan.']);
        }
        if ($recoveredAt !== null) {
            if ($recoveredAt->lt($occurredAt)) {
                throw ValidationException::withMessages(['recovered_at' => 'Waktu pulih tidak boleh sebelum waktu kejadian.']);
            }
            if ($recoveredAt->gt($now->addMinutes(self::FUTURE_TOLERANCE_MINUTES))) {
                throw ValidationException::withMessages(['recovered_at' => 'Waktu pulih tidak boleh di masa depan.']);
            }
        }
        $description = $this->text($data['description'] ?? null);
        if ($description === null || mb_strlen($description) < 5) {
            throw ValidationException::withMessages(['description' => 'Uraian gangguan wajib diisi (minimal 5 karakter).']);
        }
        $causeCode = $this->text($data['cause_code'] ?? null);
        if ($causeCode !== null && ! ReferenceCode::isValid(ReferenceCode::CATEGORY_INCIDENT_CAUSE, $causeCode)) {
            throw ValidationException::withMessages(['cause_code' => 'Kode penyebab tidak dikenal. Kosongkan bila penyebab belum diketahui.']);
        }
        $keypointId = filled($data['keypoint_id'] ?? null) ? (int) $data['keypoint_id'] : null;
        if ($keypointId !== null && ! Keypoint::query()->whereKey($keypointId)->exists()) {
            throw ValidationException::withMessages(['keypoint_id' => 'Keypoint tidak ditemukan.']);
        }
        $lat = $data['latitude'] ?? null;
        $lng = $data['longitude'] ?? null;
        if (filled($lat) xor filled($lng)) {
            throw ValidationException::withMessages(['latitude' => 'Koordinat harus berpasangan (lintang dan bujur).']);
        }

        return [
            'penyulang_id' => $penyulang->getKey(),
            'no_tiang' => $this->text($data['no_tiang'] ?? null),
            'keypoint_id' => $keypointId,
            'asset_label' => $this->text($data['asset_label'] ?? null),
            'latitude' => filled($lat) ? $lat : null,
            'longitude' => filled($lng) ? $lng : null,
            'gps_accuracy_m' => filled($data['gps_accuracy_m'] ?? null) ? $data['gps_accuracy_m'] : null,
            'occurred_at' => $occurredAt->utc(),
            'recovered_at' => $recoveredAt?->utc(),
            'recovery_status' => $recoveredAt === null ? IncidentReport::RECOVERY_BELUM : IncidentReport::RECOVERY_PULIH,
            'cause_code' => $causeCode,
            'cause_note' => $this->text($data['cause_note'] ?? null),
            'description' => $description,
            'actions_taken' => $this->text($data['actions_taken'] ?? null),
            'apkt_number' => $this->text($data['apkt_number'] ?? null),
        ];
    }

    private function event(IncidentReport $report, string $type, User $actor, ?FieldTeam $team, ?string $note, ?array $before, ?array $after, ?string $clientRequestId = null): IncidentReportEvent
    {
        return $report->events()->create([
            'event_type' => $type,
            'actor_user_id' => $actor->getKey(),
            'actor_team_id' => $team?->getKey(),
            'note' => $note,
            'before' => $before,
            'after' => $after,
            'client_request_id' => $clientRequestId,
        ]);
    }

    /** @return array<string, mixed> */
    /**
     * Retry koreksi dengan kunci yang sama harus membawa isi yang sama. Dibandingkan dengan
     * keadaan sesudah koreksi yang tercatat di event (bukan nilai terkini laporan).
     *
     * @param  array<string, mixed>  $input
     */
    private function sameCorrection(IncidentReportEvent $event, array $input, ?string $note): bool
    {
        if ($this->text($event->note) !== $this->text($note)) {
            return false;
        }
        $after = (array) $event->after;
        foreach ($input as $key => $value) {
            if (! array_key_exists($key, $after)) {
                continue;
            }
            $expected = $after[$key];
            $same = match ($key) {
                'occurred_at', 'recovered_at' => ($this->time($value, $key)?->utc()->toIso8601String()) === $expected,
                'keypoint_id' => (filled($value) ? (int) $value : null) === ($expected === null ? null : (int) $expected),
                default => $this->text(is_scalar($value) ? (string) $value : null) === $this->text($expected === null ? null : (string) $expected),
            };
            if (! $same) {
                return false;
            }
        }

        return true;
    }

    public function state(IncidentReport $report): array
    {
        return [
            'code' => $report->code,
            'penyulang_id' => $report->penyulang_id,
            'no_tiang' => $report->no_tiang,
            'keypoint_id' => $report->keypoint_id,
            'occurred_at' => $report->occurred_at?->copy()->utc()->toIso8601String(),
            'recovered_at' => $report->recovered_at?->copy()->utc()->toIso8601String(),
            'recovery_status' => $report->recovery_status,
            'cause_code' => $report->cause_code,
            'description' => $report->description,
            'actions_taken' => $report->actions_taken,
            'apkt_number' => $report->apkt_number,
            'validation_status' => $report->validation_status,
            'linked_gangguan_id' => $report->linked_gangguan_id,
            'follow_up_work_order_id' => $report->follow_up_work_order_id,
        ];
    }

    private function nextCode(CarbonImmutable $at): string
    {
        $prefix = 'GGI-'.$at->setTimezone(ShiftService::TIMEZONE)->format('Ymd').'-';
        $last = IncidentReport::query()->where('code', 'like', $prefix.'%')->orderByDesc('code')->value('code');
        $next = $last === null ? 1 : ((int) substr((string) $last, strlen($prefix))) + 1;

        return $prefix.str_pad((string) $next, 4, '0', STR_PAD_LEFT);
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function withCodeRetry(callable $callback): mixed
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return $callback();
            } catch (UniqueConstraintViolationException $e) {
                // Kunci client_request_id bentrok: biarkan IdempotentSubmission yang memutuskan replay.
                if ($attempt >= 3 || str_contains($e->getMessage(), 'client_request_id')) {
                    throw $e;
                }
            }
        }
    }

    private function time(mixed $value, string $field): ?CarbonImmutable
    {
        if (blank($value)) {
            return null;
        }
        try {
            return CarbonImmutable::parse((string) $value, ShiftService::TIMEZONE);
        } catch (Throwable) {
            throw ValidationException::withMessages([$field => 'Format waktu tidak dikenali.']);
        }
    }

    private function text(mixed $value): ?string
    {
        return IdempotentSubmission::text($value);
    }

    private function required(?string $value, string $field, string $message): string
    {
        $value = $this->text($value);
        if ($value === null || mb_strlen($value) < 3) {
            throw ValidationException::withMessages([$field => $message]);
        }

        return $value;
    }
}
