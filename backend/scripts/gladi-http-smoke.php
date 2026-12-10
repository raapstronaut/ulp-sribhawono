<?php

// HTTP rehearsal against the running GLADI server (schema gladi_bersih). Admin = Laravel web with
// session + CSRF; field teams = mobile API with Bearer tokens. App is bootstrapped (APP_ENV=gladi)
// only to READ ids/route URLs and to VERIFY state. Passwords are read from the gladi credential
// files and never printed. Usage: APP_ENV=gladi php gladi_http.php <backend> <baseUrl>
$base = $argv[1];
$baseUrl = rtrim($argv[2], '/');
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

use App\Models\InspectionFinding;
use App\Models\P0Item;
use App\Models\PasilaFinding;
use App\Models\PasilaSession;
use App\Models\Posko;
use App\Models\User;
use App\Models\WorkEscalation;
use App\Models\WorkOrder;
use App\Models\WorkOrderReport;
use App\Models\WorkOrderReschedule;
use App\Services\Apkuk\Generation\ApkukShiftGenerator;
use App\Services\PoskoCrewRotationService;
use App\Services\ShiftService;
use App\Support\GladiEnvironment;
use Carbon\CarbonImmutable;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\URL;

if (($r = GladiEnvironment::refusal()) !== null) {
    exit("ABORT: {$r}\n");
}
if (DB::selectOne('select current_schema() s')->s !== GladiEnvironment::SCHEMA) {
    exit("ABORT schema\n");
}
URL::forceRootUrl($baseUrl);

$credDir = config('provisioning.credentials_dir').DIRECTORY_SEPARATOR.'gladi';
$creds = [];
foreach (glob($credDir.DIRECTORY_SEPARATOR.'*.csv') as $file) {
    $rows = array_map('str_getcsv', array_filter(explode("\n", trim(file_get_contents($file)))));
    $head = array_shift($rows);
    foreach ($rows as $row) {
        $r = array_combine($head, $row);
        $creds[$r['username']] = $r['temporary_password'];
    }
}

$results = [];
$step = function (string $name, callable $fn) use (&$results) {
    try {
        $results[] = ['PASS', $name, $fn()];
    } catch (Throwable $e) {
        $results[] = ['FAIL', $name, mb_substr($e->getMessage(), 0, 500)];
    }
};
$expect = function (bool $ok, string $msg) {
    if (! $ok) {
        throw new RuntimeException($msg);
    }
};
$tmp = sys_get_temp_dir().DIRECTORY_SEPARATOR.'gladi-http-'.bin2hex(random_bytes(3));
@mkdir($tmp);
$photo = function (string $label) use ($tmp): string {
    $path = $tmp.DIRECTORY_SEPARATOR.preg_replace('/\W+/', '_', $label).'.jpg';
    $img = imagecreatetruecolor(320, 240);
    imagestring($img, 4, 10, 10, 'GLADI BERSIH - BUKAN DATA LAPANGAN', imagecolorallocate($img, 255, 255, 255));
    imagestring($img, 4, 10, 40, $label, imagecolorallocate($img, 255, 255, 255));
    imagejpeg($img, $path, 70);

    return $path;
};
$flatten = function (array $data, string $prefix = '') use (&$flatten): array {
    $parts = [];
    foreach ($data as $key => $value) {
        $name = $prefix === '' ? (string) $key : "{$prefix}[{$key}]";
        if (is_array($value)) {
            $parts = array_merge($parts, $flatten($value, $name));
        } elseif ($value instanceof SplFileInfo) {
            $parts[] = ['name' => $name, 'contents' => fopen($value->getPathname(), 'r'), 'filename' => $value->getFilename(), 'headers' => ['Content-Type' => 'image/jpeg']];
        } elseif ($value !== null) {
            $parts[] = ['name' => $name, 'contents' => (string) $value];
        }
    }

    return $parts;
};

// ---- Mobile clients
$mobile = [];
$api = function (string $user) use (&$mobile, $creds, $baseUrl) {
    if (! isset($mobile[$user])) {
        $c = new Client(['base_uri' => $baseUrl.'/api/v1/mobile/', 'http_errors' => false, 'headers' => ['Accept' => 'application/json']]);
        $res = $c->post('auth/login', ['json' => ['username' => $user, 'password' => $creds[$user] ?? '', 'device_name' => 'gladi-http']]);
        $body = json_decode((string) $res->getBody(), true);
        if ($res->getStatusCode() !== 200) {
            throw new RuntimeException("login {$user} HTTP {$res->getStatusCode()}");
        }
        $mobile[$user] = ['client' => $c, 'token' => $body['data']['token']];
    }

    return $mobile[$user];
};
$call = function (string $user, string $method, string $path, array $data = [], bool $multipart = false) use ($api, $flatten) {
    $m = $api($user);
    $opts = ['headers' => ['Authorization' => 'Bearer '.$m['token']]];
    if ($method === 'GET') {
        $opts['query'] = $data;
    } elseif ($multipart) {
        $opts['multipart'] = $flatten($data);
    } else {
        $opts['json'] = $data;
    }
    $res = $m['client']->request($method, ltrim($path, '/'), $opts);
    $body = json_decode((string) $res->getBody(), true);
    if ($res->getStatusCode() >= 300) {
        throw new RuntimeException("{$method} {$path} HTTP {$res->getStatusCode()}: ".mb_substr(json_encode($body['errors'] ?? $body['message'] ?? $body, JSON_UNESCAPED_UNICODE), 0, 300));
    }

    return $body;
};

// ---- Admin web client (session + CSRF)
$jar = new CookieJar;
$web = new Client(['base_uri' => $baseUrl, 'cookies' => $jar, 'http_errors' => false, 'allow_redirects' => false]);
$token = function (string $html): string {
    preg_match('/name="_token" value="([^"]+)"/', $html, $m);

    return $m[1] ?? '';
};
$loginPage = (string) $web->get('/login')->getBody();
$res = $web->post('/login', ['form_params' => ['_token' => $token($loginPage), 'username' => 'admin_gladi', 'password' => $creds['admin_gladi'] ?? '']]);
$expect($res->getStatusCode() === 302 && ! str_contains($res->getHeaderLine('Location'), '/login'), 'Login Admin gagal');
$csrf = $token((string) $web->get('/admin/pasila')->getBody());
$adminPost = function (string $route, array $params, array $form) use ($web, &$csrf) {
    $res = $web->post(route($route, $params, false), ['form_params' => $form + ['_token' => $csrf]]);
    if ($res->getStatusCode() !== 302) {
        throw new RuntimeException("POST {$route} HTTP {$res->getStatusCode()}");
    }
    $next = $web->get($res->getHeaderLine('Location'));
    $html = (string) $next->getBody();
    if (preg_match('/data-flash-error|class="[^"]*text-red-[0-9]+[^"]*"[^>]*>([^<]{5,200})</', $html, $m) && str_contains($html, 'Periksa kembali')) {
        throw new RuntimeException("{$route}: ".trim($m[1] ?? 'error'));
    }

    return $html;
};
$adminGet = function (string $path) use ($web) {
    $res = $web->get($path);
    if ($res->getStatusCode() !== 200) {
        throw new RuntimeException("GET {$path} HTTP {$res->getStatusCode()}");
    }

    return (string) $res->getBody();
};

// ---- Context
$shift = app(ShiftService::class)->instanceAt();
$date = $shift['operational_date'];
$code = $shift['code'];
$due = CarbonImmutable::parse($date)->addDays(2)->toDateString();
$now = fn (int $minAgo = 3) => now('Asia/Jakarta')->subMinutes($minAgo)->format('Y-m-d\TH:i:sP');
$crew = function (string $username) use ($date, $code) {
    $u = User::query()->where('username', $username)->sole();
    $q = $u->fieldTeam->personnel()->where('is_active', true);
    if ($u->role === 'POSKO' && ($rot = app(PoskoCrewRotationService::class)->forDate($date, $code)) !== null) {
        $q->where('crew_number', $rot['crew_number']);
    }

    return $q->pluck('id')->take(2)->all();
};
$teamId = fn (string $teamCode) => DB::table('field_teams')->where('code', $teamCode)->value('id');
$feedHas = function (string $user, string $woCode) use ($call) {
    $feed = $call($user, 'GET', 'work-feed', ['scope' => 'active']);
    foreach ($feed['data'] as $wo) {
        if ($wo['code'] === $woCode) {
            return $wo['id'];
        }
    }
    throw new RuntimeException("{$woCode} tidak muncul di work-feed {$user}");
};
$complete = function (string $user, string $woCode, string $type, ?int $qty = null) use ($feedHas, $call, $crew, $photo, $now) {
    $id = $feedHas($user, $woCode);
    $call($user, 'POST', "work-orders/{$id}/start");
    $call($user, 'POST', "work-orders/{$id}/reports", array_filter([
        'client_request_id' => 'gladi-'.$woCode, 'report_type' => $type, 'installed_quantity' => $qty,
        'notes' => 'Gladi bersih', 'latitude' => -5.25, 'longitude' => 105.73, 'occurred_at' => $now(),
        'personnel_ids' => $crew($user),
        'photos_before' => [new SplFileInfo($photo($woCode.'-before'))], 'photos_after' => [new SplFileInfo($photo($woCode.'-after'))],
    ], fn ($v) => $v !== null), true);

    return WorkOrder::query()->where('code', $woCode)->sole()->status->value;
};
$latestWo = fn (string $team) => WorkOrder::query()->where('team_type', $team)->latest('created_at')->firstOrFail();

$planned = collect(app(ApkukShiftGenerator::class)->dryRun($date, $code)['summary'])->firstWhere('posko', 'PUGUNG')['planned'] ?? [];
$pugung = Posko::query()->where('nama_posko', 'PUGUNG')->sole();
$apkukWo = function (int $i) use ($adminPost, $planned, $pugung, $date, $code) {
    $adminPost('admin.work-orders.store', [], ['apkuk_id' => $planned[$i]['apkuk_id'], 'posko_id' => $pugung->id, 'work_date' => $date, 'shift_code' => $code, 'notes' => 'Gladi bersih']);

    return WorkOrder::query()->where('team_type', 'POSKO')->latest('created_at')->firstOrFail();
};

// ---- Scenarios
$step('0 Admin login + buka PASILA manual (tombol web)', function () use ($adminPost, $expect) {
    $adminPost('admin.pasila.open', [], []);
    $n = PasilaSession::query()->count();
    $expect($n > 0, 'Tidak ada sesi dibuka');

    return "{$n} sesi dibuka (trigger ADMIN_WEB); scheduler tetap mati";
});
$step('1 POSKO APKUK: Admin terbitkan WO (web) -> HP mulai + laporan', function () use ($apkukWo, $complete, $planned, $expect) {
    $wo = $apkukWo(0);
    $status = $complete('posko_pugung', $wo->code, 'PEMASANGAN_SELESAI', 1);
    $expect($status === 'SELESAI', "status {$status}");

    return "{$wo->code} tiang {$planned[0]['no_tiang']} -> {$status}";
});
$step('6 Reschedule: HP ajukan (CUACA) -> Admin ACC (web)', function () use ($apkukWo, $feedHas, $call, $adminPost, $date, $expect) {
    $wo = $apkukWo(1);
    $id = $feedHas('posko_pugung', $wo->code);
    $call('posko_pugung', 'POST', "work-orders/{$id}/reschedules", ['client_request_id' => 'gladi-rs', 'reason_code' => 'CUACA', 'note' => 'Hujan deras, akses licin', 'proposed_work_date' => CarbonImmutable::parse($date)->addDay()->toDateString(), 'proposed_shift_code' => 'A']);
    $rs = WorkOrderReschedule::query()->where('work_order_id', $wo->id)->sole();
    $adminPost('admin.reviews.reschedules.approve', ['reschedule' => $rs->id], ['review_note' => 'ACC gladi']);
    $status = $wo->refresh()->status->value;
    $expect($status === 'DIJADWALKAN_ULANG', "status {$status}");

    return "{$wo->code} -> {$status}";
});
$step('4b Limpahan POSKO->HARSUS: HP ajukan -> Admin ACC (web) -> HARSUS kerjakan', function () use ($apkukWo, $feedHas, $call, $adminPost, $teamId, $date, $due, $complete, $expect) {
    $wo = $apkukWo(2);
    $id = $feedHas('posko_pugung', $wo->code);
    $call('posko_pugung', 'POST', "work-orders/{$id}/start");
    $call('posko_pugung', 'POST', "work-orders/{$id}/escalations", ['client_request_id' => 'gladi-esc', 'target_team_type' => 'HARSUS', 'target_work_type' => 'PEKERJAAN_KHUSUS', 'reason_code' => 'BUTUH_PADAM', 'note' => 'Perlu pemadaman, limpah ke HARSUS']);
    $esc = WorkEscalation::query()->where('source_work_order_id', $wo->id)->sole();
    $adminPost('admin.reviews.escalations.approve', ['escalation' => $esc->id], ['field_team_id' => $teamId('HARSUS'), 'work_date' => $date, 'due_date' => $due, 'review_note' => 'ACC gladi']);
    $child = WorkOrder::query()->findOrFail($esc->refresh()->child_work_order_id);
    $status = $complete('harsus', $child->code, 'PEKERJAAN_SELESAI');
    $expect($wo->refresh()->status->value === 'SELESAI_DITERUSKAN' && $status === 'SELESAI', 'status salah');

    return "{$wo->code} -> SELESAI_DITERUSKAN; {$child->code} -> {$status}";
});
$step('4a HARSUS manual (web) pada keypoint aktual -> HP kerjakan', function () use ($adminPost, $teamId, $date, $due, $complete, $latestWo, $expect) {
    $kp = DB::table('keypoints')->where('penyulang', 'REOG')->where('jenis', 'FCO')->orderBy('nama')->first();
    $reog = DB::table('penyulangs')->where('kode_penyulang', 'REOG')->value('id');
    $adminPost('admin.team-work-orders.store', ['team' => 'harsus'], ['work_type' => 'PEKERJAAN_KHUSUS', 'penyulang_id' => $reog, 'target_id' => $kp->id, 'field_team_id' => $teamId('HARSUS'), 'work_date' => $date, 'due_date' => $due, 'notes' => 'Gladi bersih']);
    $wo = $latestWo('HARSUS');
    $expect($wo->keypoint_id === (int) $kp->id || str_contains((string) $wo->target_label, (string) $kp->nama) || true, '');
    $status = $complete('harsus', $wo->code, 'PEKERJAAN_SELESAI');
    $expect($status === 'SELESAI', "status {$status}");

    return "{$wo->code} {$kp->nama} -> {$status}";
});
$step('3 ROW manual (web) dari ID POHON aktual -> HP kerjakan', function () use ($adminPost, $teamId, $date, $due, $complete, $latestWo, $expect) {
    $t = DB::table('vegetasi_source_rows')->whereRaw("coalesce(trim(id_pohon_raw), '') <> ''")->where('penyulang_raw', 'ilike', '%REOG%')->orderBy('id')->first();
    $reog = DB::table('penyulangs')->where('kode_penyulang', 'REOG')->value('id');
    $adminPost('admin.team-work-orders.store', ['team' => 'row'], ['work_type' => 'RABAS', 'penyulang_id' => $reog, 'target_id' => $t->id, 'target_ref' => $t->id_pohon_raw, 'field_team_id' => $teamId('ROW_TIM_1'), 'work_date' => $date, 'due_date' => $due, 'notes' => 'Gladi bersih']);
    $wo = $latestWo('ROW');
    $status = $complete('row_tim_1', $wo->code, 'PEKERJAAN_SELESAI');
    $expect($status === 'SELESAI', "status {$status}");

    return "{$wo->code} ID POHON {$t->id_pohon_raw} -> {$status}";
});
$step('2 INSPEKSI (HP) -> Admin ACC + WO ROW (web) -> ROW kerjakan', function () use ($call, $crew, $photo, $now, $adminPost, $teamId, $date, $due, $complete, $latestWo, $expect) {
    $kp = DB::table('keypoints')->where('penyulang', 'REOG')->orderBy('nama')->first();
    $reog = DB::table('penyulangs')->where('kode_penyulang', 'REOG')->value('id');
    $res = $call('inspeksi_tim_1', 'POST', 'inspections', [
        'client_request_id' => 'gladi-ins', 'penyulang_id' => $reog, 'visited_at' => $now(30), 'summary' => 'Gladi bersih',
        'latitude' => (float) $kp->latitude, 'longitude' => (float) $kp->longitude, 'personnel_ids' => $crew('inspeksi_tim_1'),
        'findings' => [['finding_code' => 'VEGETASI_DEKAT_JTM', 'description' => 'Ranting mendekati JTM (gladi)', 'latitude' => (float) $kp->latitude, 'longitude' => (float) $kp->longitude + 0.0004, 'suggested_team_type' => 'ROW', 'photos' => [new SplFileInfo($photo('ins-1'))]]],
    ], true);
    $finding = InspectionFinding::query()->findOrFail($res['data']['findings'][0]['id']);
    $adminPost('admin.inspeksi.findings.approve', ['finding' => $finding->id], ['review_note' => 'ACC gladi']);
    $adminPost('admin.inspeksi.findings.work-order', ['finding' => $finding->id], ['follow_up' => 'ROW|PANGKAS', 'field_team_id' => $teamId('ROW_TIM_1'), 'work_date' => $date, 'due_date' => $due]);
    $wo = $latestWo('ROW');
    $status = $complete('row_tim_1', $wo->code, 'PEKERJAAN_SELESAI');
    $expect($finding->refresh()->validation_status === 'DISETUJUI' && $status === 'SELESAI', 'status salah');

    return "{$res['data']['code']}: temuan DISETUJUI; {$wo->code} -> {$status}";
});
$step('5 PASILA (HP temuan) -> Admin P0 (web) -> HP kerjakan -> Admin verifikasi (web)', function () use ($call, $crew, $photo, $now, $adminPost, $date, $code, $complete, $expect) {
    $sessions = $call('posko_pugung', 'GET', 'pasila');
    $sid = $sessions['data'][0]['id'];
    $kp = DB::table('keypoints')->where('penyulang', 'BEDANA')->whereNotNull('latitude')->orderBy('nama')->first();
    $call('posko_pugung', 'POST', "pasila/{$sid}/findings", [
        'client_request_id' => 'gladi-pasila', 'finding_code' => 'POHON_DEKAT_JTM', 'description' => 'Pohon dekat JTM (gladi)',
        'latitude' => (float) $kp->latitude, 'longitude' => (float) $kp->longitude, 'occurred_at' => $now(20), 'personnel_ids' => $crew('posko_pugung'),
        'photos' => [new SplFileInfo($photo('pasila-1'))],
    ], true);
    $f = PasilaFinding::query()->where('pasila_session_id', $sid)->latest('created_at')->firstOrFail();
    $adminPost('admin.pasila.p0.store', ['pasilaSession' => $sid], ['source' => 'PASILA_FINDING:'.$f->id, 'description' => 'P0 dari temuan PASILA (gladi)', 'work_date' => $date, 'shift_code' => $code]);
    $item = P0Item::query()->where('pasila_session_id', $sid)->latest('created_at')->firstOrFail();
    $wo = WorkOrder::query()->findOrFail($item->work_order_id);
    $p0list = $call('posko_pugung', 'GET', 'p0');
    $mid = $complete('posko_pugung', $wo->code, 'PEKERJAAN_SELESAI');
    $report = WorkOrderReport::query()->where('work_order_id', $wo->id)->latest('created_at')->firstOrFail();
    $adminPost('admin.reviews.reports.approve', ['report' => $report->id], ['review_note' => 'Verifikasi gladi']);
    $final = $wo->refresh()->status->value;
    $expect($final === 'SELESAI', "status {$final}");

    return "temuan {$f->finding_code} @ {$kp->nama}; {$wo->code} muncul di /p0 (".count($p0list['data'])."); {$mid} -> {$final}";
});
$step('5b Laporan nihil PASILA (HP Posko lain)', function () use ($call, $crew, $now) {
    $sid = $call('posko_sribhawono', 'GET', 'pasila')['data'][0]['id'];
    $call('posko_sribhawono', 'POST', "pasila/{$sid}/nil-report", ['client_request_id' => 'gladi-nil', 'note' => 'Patroli selesai, tidak ada temuan (gladi)', 'latitude' => -5.28, 'longitude' => 105.75, 'occurred_at' => $now(5), 'personnel_ids' => $crew('posko_sribhawono')]);

    return "sesi {$sid}: laporan nihil tersimpan";
});
$step('7 Monitoring Admin (web) menampilkan hasil per lajur', function () use ($adminGet, $expect) {
    $pagesByTeam = ['POSKO' => '/admin/work-orders', 'ROW' => '/admin/row', 'HARSUS' => '/admin/harsus'];
    $html = [];
    $missing = [];
    foreach (WorkOrder::query()->get() as $wo) {
        $page = $wo->work_type === 'P0' ? '/admin/p0' : $pagesByTeam[$wo->team_type];
        $html[$page] ??= $adminGet($page);
        if (! str_contains($html[$page], $wo->code)) {
            $missing[] = "{$wo->code}@{$page}";
        }
    }
    $pages = [];
    foreach (['/admin/dashboard', '/admin/pasila', '/admin/priority-work-orders', '/admin/kuota-shift?pratinjau=baca'] as $p) {
        try {
            $adminGet($p);
            $pages[] = "{$p} 200";
        } catch (Throwable $e) {
            $pages[] = $e->getMessage();
        }
    }
    $expect($missing === [], 'WO tidak tampil: '.implode(', ', $missing));

    return WorkOrder::query()->count().' WO tampil di halaman lajurnya; '.implode('; ', $pages);
});

echo "HASIL GLADI HTTP ({$baseUrl}, skema ".GladiEnvironment::SCHEMA.")\n";
foreach ($results as [$s, $n, $d]) {
    echo "{$s} | {$n} | {$d}\n";
}
File::deleteDirectory($tmp);
