<?php

namespace App\Support\Demo;

use App\Models\FieldPersonnel;
use App\Models\FieldTeam;
use App\Models\Inspection;
use App\Models\InspectionFinding;
use App\Models\PasilaSession;
use App\Models\Penyulang;
use App\Models\Posko;
use App\Models\ReferenceCode;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\WorkOrderReport;
use App\Services\ApkukWorkOrderService;
use App\Services\Pasila\PasilaFindingService;
use App\Services\Pasila\PasilaShiftOpener;
use App\Services\PoskoCrewRotationService;
use App\Services\ShiftService;
use App\Services\Work\FieldActor;
use App\Services\Work\TeamWorkOrderCreator;
use App\Services\Work\WorkOrderExecutionService;
use App\Services\Work\WorkOrderReviewService;
use App\Support\DemoEnvironment;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Synthetic, clearly labelled DEMO data for the isolated demo database only.
 * Master data is upserted by DEMO codes (re-runnable without duplicates). Work
 * orders are created once, through the real services (same validation, guards
 * and lifecycle as production), so monitoring shows genuine statuses.
 */
final class OperationalDemoSeeder
{
    public const MARKER = '[DEMO]';

    public const ACCOUNTS = [
        'demo_admin' => ['role' => User::ROLE_ADMIN, 'team' => null, 'name' => 'DEMO Admin ULP'],
        'demo_posko' => ['role' => User::ROLE_POSKO, 'team' => 'DEMO-POSKO-PUGUNG', 'name' => 'DEMO Akun POSKO Pugung'],
        'demo_posko_sbw' => ['role' => User::ROLE_POSKO, 'team' => 'DEMO-POSKO-SBW', 'name' => 'DEMO Akun POSKO Sribhawono'],
        'demo_row' => ['role' => User::ROLE_ROW, 'team' => 'DEMO-ROW-1', 'name' => 'DEMO Akun ROW'],
        'demo_harsus' => ['role' => User::ROLE_HARSUS, 'team' => 'DEMO-HARSUS-1', 'name' => 'DEMO Akun HARSUS'],
        'demo_inspeksi' => ['role' => User::ROLE_INSPEKSI, 'team' => 'DEMO-INSPEKSI-1', 'name' => 'DEMO Akun INSPEKSI'],
    ];

    /** @var array<int, string> */
    private array $log = [];

    /** @var array<int, string> */
    private array $warnings = [];

    private string $photoDir;

    public function __construct(private readonly bool $resetPasswords = false) {}

    /** @return array{log: array<int, string>, warnings: array<int, string>} */
    public function run(): array
    {
        DemoEnvironment::assertIsolated();
        $password = (string) config('demo.password');
        if (mb_strlen($password) < 12) {
            throw new \RuntimeException('DEMO_PASSWORD di .env.demo wajib diisi (minimal 12 karakter). Password tidak dicetak.');
        }
        $this->photoDir = storage_path('app/demo-seed-photos');

        $this->referenceCodes();
        [$pugung, $sbw] = [$this->posko('DEMO PUGUNG'), $this->posko('DEMO SRIBHAWONO')];
        [$reog, $bedana] = [$this->penyulang('DEMO REOG'), $this->penyulang('DEMO BEDANA')];
        $this->sections();
        $teams = $this->teams($pugung, $sbw);
        $users = $this->accounts($teams, $password);
        $this->apkuks();
        $keypoints = $this->keypoints();
        $trees = $this->trees();
        $this->inspections($teams['DEMO-INSPEKSI-1'], $users['demo_inspeksi'], $reog, $keypoints);

        if (WorkOrder::query()->where('notes', 'like', self::MARKER.'%')->exists()) {
            $this->log[] = 'WO demo sudah ada; tidak dibuat ulang (pakai --rebuild untuk data baru).';
        } else {
            $this->workOrders($users, $teams, $pugung, $reog, $keypoints, $trees);
        }
        $this->pasila();

        return ['log' => $this->log, 'warnings' => $this->warnings];
    }

    private function referenceCodes(): void
    {
        foreach ([
            [ReferenceCode::CATEGORY_RESCHEDULE_REASON, 'CUACA', 'Cuaca buruk'],
            [ReferenceCode::CATEGORY_RESCHEDULE_REASON, 'AKSES_JALAN', 'Akses jalan tidak dapat dilalui'],
            [ReferenceCode::CATEGORY_ESCALATION_REASON, 'BUTUH_PADAM', 'Membutuhkan pemadaman'],
            [ReferenceCode::CATEGORY_ESCALATION_REASON, 'BUTUH_ALAT_BERAT', 'Membutuhkan alat/tim khusus'],
            [ReferenceCode::CATEGORY_INSPECTION_FINDING, 'POHON_DEKAT', 'Pohon dekat jaringan'],
            [ReferenceCode::CATEGORY_INSPECTION_FINDING, 'ISOLATOR_RETAK', 'Isolator retak'],
            [ReferenceCode::CATEGORY_PASILA_FINDING, 'POHON_DEKAT_JTM', 'Pohon dekat JTM'],
            [ReferenceCode::CATEGORY_PASILA_FINDING, 'LAYANG_LAYANG', 'Layang-layang tersangkut'],
        ] as $i => [$category, $code, $label]) {
            ReferenceCode::query()->firstOrCreate(['category' => $category, 'code' => $code], ['label' => $label, 'is_active' => true, 'sort_order' => $i]);
        }
        $this->log[] = 'Kode referensi demo siap.';
    }

    private function posko(string $name): Posko
    {
        return Posko::query()->firstOrCreate(['kode_posko' => $name], ['nama_posko' => $name, 'is_active' => true]);
    }

    private function penyulang(string $name): Penyulang
    {
        return Penyulang::query()->firstOrCreate(['kode_penyulang' => $name], ['nama_penyulang' => $name, 'is_active' => true]);
    }

    private function sections(): void
    {
        foreach ([['DEMO REOG', 'LBS DEMO GUNUNG MAS', 'DEMO PUGUNG'], ['DEMO BEDANA', 'LBS DEMO BEDANA', 'DEMO PUGUNG'], ['DEMO REOG', 'REC DEMO BRAJA', 'DEMO SRIBHAWONO']] as $i => [$p, $s, $k]) {
            if (! DB::table('section_pic_source_rows')->where('pemutus_raw', $s)->exists()) {
                DB::table('section_pic_source_rows')->insert(['penyulang_raw' => $p, 'pemutus_raw' => $s, 'posko_pic_raw' => $k,
                    'source_row_number' => 9000 + $i, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        $this->log[] = 'Peta Section → POSKO demo siap (3 section).';
    }

    /** @return array<string, FieldTeam> */
    private function teams(Posko $pugung, Posko $sbw): array
    {
        $teams = [];
        foreach ([
            ['DEMO-POSKO-PUGUNG', 'DEMO Tim POSKO Pugung', 'POSKO', $pugung->id, 4],
            ['DEMO-POSKO-SBW', 'DEMO Tim POSKO Sribhawono', 'POSKO', $sbw->id, 4],
            ['DEMO-ROW-1', 'DEMO Tim ROW 1', 'ROW', null, 0],
            ['DEMO-HARSUS-1', 'DEMO Tim HARSUS 1', 'HARSUS', null, 0],
            ['DEMO-INSPEKSI-1', 'DEMO Tim INSPEKSI 1', 'INSPEKSI', null, 0],
        ] as [$code, $name, $role, $poskoId, $crews]) {
            $team = FieldTeam::query()->firstOrCreate(['code' => $code], ['name' => $name, 'role' => $role, 'posko_id' => $poskoId, 'is_active' => true]);
            // POSKO: 4 regu bergilir (crew 1–4), 2 petugas per regu. Tim lain: 3 petugas.
            $slots = $crews > 0 ? array_merge(...array_map(fn ($c) => [[$c, 'A'], [$c, 'B']], range(1, $crews))) : [[null, 'A'], [null, 'B'], [null, 'C']];
            foreach ($slots as [$crew, $suffix]) {
                $codeP = $code.'-'.($crew ? 'R'.$crew : 'P').$suffix;
                FieldPersonnel::query()->firstOrCreate(['personnel_code' => $codeP], [
                    'field_team_id' => $team->id, 'name' => 'DEMO Petugas '.$codeP, 'crew_number' => $crew, 'is_active' => true,
                ]);
            }
            $teams[$code] = $team;
        }
        $this->log[] = 'Tim demo: '.implode(', ', array_keys($teams)).' beserta petugas/regu.';

        return $teams;
    }

    /**
     * @param  array<string, FieldTeam>  $teams
     * @return array<string, User>
     */
    private function accounts(array $teams, string $password): array
    {
        $users = [];
        foreach (self::ACCOUNTS as $username => $spec) {
            $user = User::query()->where('username', $username)->first();
            $isNew = $user === null;
            $user ??= new User;
            $user->forceFill([
                'name' => $spec['name'], 'username' => $username, 'email' => $username.'@demo.invalid',
                'role' => $spec['role'], 'field_team_id' => $spec['team'] ? $teams[$spec['team']]->id : null, 'is_active' => true,
            ]);
            if ($isNew || $this->resetPasswords) {
                $user->password = Hash::make($password);
            }
            $user->save();
            $users[$username] = $user;
        }
        $this->log[] = 'Akun demo: '.implode(', ', array_keys($users)).($this->resetPasswords ? ' (password direset dari DEMO_PASSWORD)' : '').'.';

        return $users;
    }

    private function apkuks(): void
    {
        foreach (range(1, 10) as $i) {
            $sourceId = 'DEMO-APKUK-'.str_pad((string) $i, 3, '0', STR_PAD_LEFT);
            if (DB::table('apkuks')->where('source_id', $sourceId)->exists()) {
                continue;
            }
            [$feeder, $section] = $i <= 7 ? ['DEMO REOG', 'LBS DEMO GUNUNG MAS'] : ['DEMO BEDANA', 'LBS DEMO BEDANA'];
            DB::table('apkuks')->insert([
                'source_id' => $sourceId, 'legacy_key' => hash('sha256', 'demo|'.$sourceId), 'tanggal' => now('Asia/Jakarta')->subDays(10 + $i)->toDateString(),
                'penyulang' => $feeder, 'section' => $section, 'no_tiang' => 'DEMO.TIANG.'.str_pad((string) $i, 4, '0', STR_PAD_LEFT),
                'terpasang_bh' => 0, 'kurang_bh' => 2 + ($i % 3), 'status' => 'BELUM EKSEKUSI',
                'latitude' => -5.2 - $i / 1000, 'longitude' => 105.7 + $i / 1000, 'sumber_input' => 'DEMO_SINTETIS',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $this->log[] = 'Kandidat APKUK demo: 10 tiang.';
    }

    /** @return array<int, int> */
    private function keypoints(): array
    {
        $ids = [];
        foreach ([['FCO', 'DEMO FCO REOG 01'], ['LBS', 'DEMO LBS REOG 02'], ['RECLOSER', 'DEMO REC REOG 03']] as $i => [$jenis, $nama]) {
            $ids[] = DB::table('keypoints')->where('nama', $nama)->value('id') ?? DB::table('keypoints')->insertGetId([
                'penyulang' => 'DEMO REOG', 'jenis' => $jenis, 'nama' => $nama, 'latitude' => -5.21 - $i / 500, 'longitude' => 105.71 + $i / 500,
                'sumber_input' => 'DEMO_SINTETIS', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $this->log[] = 'Aset/keypoint demo: 3.';

        return $ids;
    }

    /** @return array<int, array{id: int, id_pohon: string}> */
    private function trees(): array
    {
        $trees = [];
        foreach (range(1, 6) as $i) {
            $idPohon = 'DEMO'.str_pad((string) $i, 4, '0', STR_PAD_LEFT);
            $id = DB::table('vegetasi_source_rows')->where('id_pohon_raw', $idPohon)->value('id') ?? DB::table('vegetasi_source_rows')->insertGetId([
                'id_pohon_raw' => $idPohon, 'nama_pohon_raw' => 'DEMO Pohon '.$i, 'penyulang_raw' => 'DEMO REOG', 'section_raw' => 'LBS DEMO GUNUNG MAS',
                'nama_tiang_raw' => 'DEMO.TIANG.'.str_pad((string) $i, 4, '0', STR_PAD_LEFT), 'id_tiang_raw' => 'DEMO-T-'.$i,
                'jenis_pohon_raw' => ['Akasia', 'Bambu', 'Mahoni'][$i % 3], 'kondisi_raw' => ['BAHAYA', 'WASPADA', 'AMAN'][$i % 3],
                'latitude_raw' => (string) (-5.23 - $i / 400), 'longitude_raw' => (string) (105.73 + $i / 400),
                'tanggal_periksa_raw' => now('Asia/Jakarta')->subDays(5)->format('Y-n-j'), 'keterangan_raw' => 'DATA SINTETIS DEMO',
                'source_row_number' => 9000 + $i, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $trees[] = ['id' => (int) $id, 'id_pohon' => $idPohon];
        }
        $this->log[] = 'Titik vegetasi demo (ID POHON DEMO0001–DEMO0006): 6.';

        return $trees;
    }

    /** @param array<int, int> $keypoints */
    private function inspections(FieldTeam $team, User $account, Penyulang $reog, array $keypoints): void
    {
        if (Inspection::query()->where('code', 'like', 'DEMO-INS-%')->exists()) {
            return;
        }
        $inspection = Inspection::create([
            'code' => 'DEMO-INS-001', 'field_team_id' => $team->id, 'penyulang_id' => $reog->id, 'section_name' => 'LBS DEMO GUNUNG MAS',
            'visited_at' => now()->subHours(3), 'has_finding' => true, 'summary' => self::MARKER.' Inspeksi rutin sintetis',
            'source' => Inspection::SOURCE_ADMIN, 'inspection_type' => Inspection::TYPE_REGULAR, 'submitted_by_user_id' => $account->id,
        ]);
        foreach ([
            ['POHON_DEKAT', 'Pohon condong mendekati JTM (menunggu validasi)', 'ROW', InspectionFinding::VALIDATION_MENUNGGU, null],
            ['ISOLATOR_RETAK', 'Isolator retak pada FCO (menunggu validasi)', 'HARSUS', InspectionFinding::VALIDATION_MENUNGGU, $keypoints[0]],
            ['POHON_DEKAT', 'Ranting bambu menyentuh JTM (sudah disetujui, siap rencana ROW)', 'ROW', InspectionFinding::VALIDATION_DISETUJUI, null],
        ] as $i => [$code, $desc, $team, $status, $keypoint]) {
            InspectionFinding::create([
                'inspection_id' => $inspection->id, 'finding_code' => $code, 'description' => self::MARKER.' '.$desc, 'keypoint_id' => $keypoint,
                'latitude' => -5.30 - $i / 300, 'longitude' => 105.80 + $i / 300, 'occurred_at' => now()->subHours(3),
                'suggested_team_type' => $team, 'validation_status' => $status, 'validated_at' => $status === InspectionFinding::VALIDATION_DISETUJUI ? now() : null,
            ]);
        }
        $this->log[] = 'Inspeksi demo DEMO-INS-001: 2 temuan menunggu validasi, 1 temuan ROW disetujui.';
    }

    /**
     * @param  array<string, User>  $users
     * @param  array<string, FieldTeam>  $teams
     * @param  array<int, int>  $keypoints
     * @param  array<int, array{id: int, id_pohon: string}>  $trees
     */
    private function workOrders(array $users, array $teams, Posko $pugung, Penyulang $reog, array $keypoints, array $trees): void
    {
        $admin = $users['demo_admin'];
        $shifts = app(ShiftService::class);
        $current = $shifts->current();
        $date = $shifts->operationalDate();
        $code = (string) $current['code'];
        $apkukIds = DB::table('apkuks')->where('source_id', 'like', 'DEMO-APKUK-%')->orderBy('source_id')->pluck('id')->all();
        $posko = FieldActor::mobile($users['demo_posko']);
        $poskoCrew = $this->crew($teams['DEMO-POSKO-PUGUNG'], $date, $code);

        // APKUK POSKO. PEMASANGAN_SELESAI needs no Admin verification (existing rule) -> SELESAI.
        // LIMPAHAN / RESCHEDULE leave requests in the Admin review queue.
        foreach (['DITUGASKAN', 'DIKERJAKAN', 'SELESAI', 'LIMPAHAN', 'RESCHEDULE'] as $i => $target) {
            $this->step("APKUK {$target}", function () use ($admin, $apkukIds, $i, $pugung, $date, $code, $target, $posko, $poskoCrew) {
                $wo = app(ApkukWorkOrderService::class)->createManual($admin, [
                    'apkuk_id' => $apkukIds[$i], 'posko_id' => $pugung->id, 'work_date' => $date, 'shift_code' => $code,
                    'notes' => self::MARKER." Contoh WO APKUK status {$target}",
                ]);
                $this->advance($wo, $target, $posko, $poskoCrew, WorkOrderReport::TYPE_PEMASANGAN_SELESAI, $admin);
            });
        }

        // ROW: tree targets keyed by ID POHON.
        $rowActor = FieldActor::mobile($users['demo_row']);
        $rowCrew = $teams['DEMO-ROW-1']->personnel()->pluck('id')->take(2)->all();
        foreach ([[WorkOrder::TYPE_RABAS, 'DITUGASKAN'], [WorkOrder::TYPE_PANGKAS, 'SELESAI']] as $i => [$type, $target]) {
            $this->step("ROW {$type} {$target}", function () use ($admin, $reog, $teams, $trees, $i, $type, $target, $date, $rowActor, $rowCrew) {
                $wo = app(TeamWorkOrderCreator::class)->createManual($admin, [
                    'team_type' => WorkOrder::TEAM_ROW, 'work_type' => $type, 'penyulang_id' => $reog->id, 'field_team_id' => $teams['DEMO-ROW-1']->id,
                    'section_name' => 'LBS DEMO GUNUNG MAS', 'vegetation_id' => $trees[$i]['id'], 'vegetation_id_pohon' => $trees[$i]['id_pohon'],
                    'work_date' => $date, 'due_date' => CarbonImmutable::parse($date)->addDays(2)->toDateString(),
                    'notes' => self::MARKER." Contoh WO ROW {$type} ID POHON {$trees[$i]['id_pohon']}",
                ]);
                $this->advance($wo, $target, $rowActor, $rowCrew, WorkOrderReport::TYPE_PEKERJAAN_SELESAI, $admin);
            });
        }

        // HARSUS: manual special work on a keypoint.
        $this->step('HARSUS DITUGASKAN', function () use ($admin, $reog, $teams, $keypoints, $date) {
            $wo = app(TeamWorkOrderCreator::class)->createManual($admin, [
                'team_type' => WorkOrder::TEAM_HARSUS, 'work_type' => WorkOrder::TYPE_PEKERJAAN_KHUSUS, 'penyulang_id' => $reog->id,
                'field_team_id' => $teams['DEMO-HARSUS-1']->id, 'section_name' => 'LBS DEMO GUNUNG MAS', 'keypoint_id' => $keypoints[1],
                'work_date' => $date, 'due_date' => CarbonImmutable::parse($date)->addDays(3)->toDateString(),
                'notes' => self::MARKER.' Contoh WO HARSUS pekerjaan khusus',
            ]);
            $this->log[] = "WO {$wo->code} dibuat ({$wo->team_type}/{$wo->work_type}).";
        });
    }

    /** @param array<int, string> $crew */
    private function advance(WorkOrder $wo, string $target, FieldActor $actor, array $crew, string $reportType, User $admin): void
    {
        $this->log[] = "WO {$wo->code} dibuat ({$wo->team_type}/{$wo->work_type}).";
        if ($target === 'DITUGASKAN') {
            return;
        }
        $exec = app(WorkOrderExecutionService::class);
        if ($target === 'RESCHEDULE') {
            $exec->requestReschedule($wo, $actor, [
                'client_request_id' => 'demo-rs-'.$wo->code, 'reason_code' => 'CUACA', 'note' => self::MARKER.' Hujan deras, akses licin',
                'proposed_work_date' => CarbonImmutable::parse($wo->work_date)->addDay()->toDateString(), 'proposed_shift_code' => 'A',
            ]);
            $this->log[] = "WO {$wo->code}: pengajuan reschedule menunggu ACC Admin.";

            return;
        }
        $wo = $exec->start($wo, $actor);
        if ($target === 'DIKERJAKAN') {
            return;
        }
        if ($target === 'LIMPAHAN') {
            $exec->requestEscalation($wo, $actor, [
                'client_request_id' => 'demo-esc-'.$wo->code, 'target_team_type' => WorkOrder::TEAM_HARSUS,
                'target_work_type' => WorkOrder::TYPE_PEKERJAAN_KHUSUS, 'reason_code' => 'BUTUH_PADAM', 'note' => self::MARKER.' Butuh pemadaman, limpah ke HARSUS',
            ]);
            $this->log[] = "WO {$wo->code}: pengajuan limpahan ke HARSUS menunggu ACC Admin.";

            return;
        }
        $data = [
            'client_request_id' => 'demo-'.$wo->code, 'report_type' => $reportType, 'installed_quantity' => 1,
            'notes' => self::MARKER.' Laporan sintetis untuk demonstrasi', 'latitude' => -5.21, 'longitude' => 105.72,
            'occurred_at' => now('Asia/Jakarta')->subMinutes(5)->format('Y-m-d\TH:i:sP'), 'personnel_ids' => $crew,
        ];
        $report = $exec->submitReport($wo, $actor, $data, [
            'before' => [$this->photo($wo->code, 'BEFORE')], 'after' => [$this->photo($wo->code, 'AFTER')],
        ]);
        $this->log[] = "WO {$wo->code}: laporan dikirim (verifikasi {$report->verification_status}, status WO {$wo->refresh()->status->value}).";
        if ($report->verification_status === WorkOrderReport::VERIFICATION_MENUNGGU) {
            app(WorkOrderReviewService::class)->approveReport($report, $admin, self::MARKER.' Disetujui untuk demo');
            $this->log[] = "WO {$wo->code}: laporan disetujui Admin.";
        }
    }

    /** @return array<int, string> */
    private function crew(FieldTeam $team, string $date, string $code): array
    {
        $rotation = app(PoskoCrewRotationService::class)->forDate($date, $code);
        $query = $team->personnel()->where('is_active', true);
        if ($rotation !== null) {
            $query->where('crew_number', $rotation['crew_number']);
        }

        return $query->pluck('id')->take(2)->all();
    }

    private function pasila(): void
    {
        $this->step('PASILA buka shift', function () {
            config(['pasila.opener.enabled' => true]); // runtime only, this process
            $result = app(PasilaShiftOpener::class)->openCurrent(PasilaSession::TRIGGER_CLI);
            $session = PasilaSession::query()->whereHas('posko', fn ($q) => $q->where('kode_posko', 'DEMO PUGUNG'))->latest('created_at')->first();
            $account = User::query()->where('username', 'demo_posko')->first();
            if ($session !== null && $account !== null && ! $session->findings()->exists()) {
                $date = (string) $session->shiftInstance->operational_date->toDateString();
                $crew = $this->crew($account->fieldTeam, $date, (string) $session->shiftInstance->shift_code);
                app(PasilaFindingService::class)->recordFinding($session, $account, [
                    'client_request_id' => 'demo-pasila-1', 'finding_code' => 'POHON_DEKAT_JTM',
                    'description' => self::MARKER.' Ranting bambu menyentuh JTM (temuan PASILA sintetis)',
                    'latitude' => -5.2001, 'longitude' => 105.7001,
                    'occurred_at' => now('Asia/Jakarta')->subMinutes(10)->format('Y-m-d\TH:i:sP'), 'personnel_ids' => $crew,
                ], [$this->photo($session->code, 'PASILA')]);
                $this->log[] = "Temuan PASILA sintetis dicatat pada {$session->code} (siap dijadikan P0 oleh Admin).";
            }
            $this->log[] = 'PASILA shift berjalan: '.($result['status'] ?? '-').'; sesi baru: '
                .implode(', ', array_map(fn ($s) => is_array($s) ? ($s['code'] ?? '?') : (string) ($s->code ?? '?'), (array) ($result['created'] ?? [])))
                .'; sudah ada: '.(is_countable($result['existing'] ?? null) ? count($result['existing']) : (int) ($result['existing'] ?? 0)).'.';
        });
    }

    private function step(string $label, callable $callback): void
    {
        try {
            DB::transaction(fn () => $callback());
        } catch (Throwable $e) {
            $message = $e instanceof ValidationException
                ? collect($e->errors())->flatten()->implode(' ') : $e->getMessage();
            $this->warnings[] = "{$label}: dilewati — {$message}";
        }
    }

    private function photo(string $woCode, string $kind): UploadedFile
    {
        if (! is_dir($this->photoDir)) {
            mkdir($this->photoDir, 0775, true);
        }
        $path = $this->photoDir.DIRECTORY_SEPARATOR."DEMO-SINTETIS-{$woCode}-{$kind}.jpg";
        $img = imagecreatetruecolor(640, 480);
        imagefill($img, 0, 0, $kind === 'BEFORE' ? imagecolorallocate($img, 120, 60, 40) : imagecolorallocate($img, 40, 110, 60));
        $white = imagecolorallocate($img, 255, 255, 255);
        foreach (['FOTO DEMO SINTETIS', 'BUKAN DATA LAPANGAN', "WO {$woCode}", "FOTO {$kind}", 'PLN ULP SRIBHAWONO - DEMO'] as $line => $text) {
            imagestring($img, 5, 40, 60 + $line * 60, $text, $white);
        }
        imagejpeg($img, $path, 80);
        imagedestroy($img);

        return new UploadedFile($path, basename($path), 'image/jpeg', null, true);
    }
}
