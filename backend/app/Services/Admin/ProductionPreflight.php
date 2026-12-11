<?php

namespace App\Services\Admin;

use App\Services\Ops\Backup\DatabaseDumper;
use App\Services\Pasila\UnavailableP0CandidateStrategy;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Preflight kesiapan produksi yang BACA SAJA dan dijalankan manual (`ops:preflight`). Memakai
 * ServerHealthProbe untuk pemeriksaan proses server (temp unggah, batas unggah, disk media,
 * migration) dan menambah pemeriksaan konfigurasi. Satu-satunya efek samping adalah milik
 * ServerHealthProbe: file probe kosong dibuat lalu dihapus di folder temp unggah dan disk media.
 *
 * Status:
 * - PASS: sesuai harapan untuk lingkungan ini;
 * - FAIL: konfigurasi salah untuk lingkungan ini;
 * - UNVERIFIED: tidak dapat dibuktikan dari dalam aplikasi (mis. TLS di proxy, runner scheduler);
 * - NOT_APPLICABLE: syarat khusus produksi yang memang tidak berlaku di development (tetap dicatat).
 *
 * Konfigurasi yang valid bukan bukti layanan produksi tersedia. Keluaran tidak pernah memuat
 * secret, password, token, APP_KEY, atau URL database.
 */
final class ProductionPreflight
{
    public const PASS = 'PASS';

    public const FAIL = 'FAIL';

    public const UNVERIFIED = 'UNVERIFIED';

    public const NOT_APPLICABLE = 'NOT_APPLICABLE';

    /** Ekstensi yang dipakai aplikasi (PostgreSQL, unggahan berfoto, HTTP Google Sheets, XML/Blade). */
    public const REQUIRED_EXTENSIONS = ['pdo', 'pdo_pgsql', 'mbstring', 'openssl', 'fileinfo', 'ctype', 'tokenizer', 'xml', 'dom', 'curl', 'json'];

    /** Entri Vite yang dipakai layout (@vite di resources/views). */
    public const VITE_ENTRIES = ['resources/css/app.css', 'resources/js/app.js'];

    public function __construct(private readonly ServerHealthProbe $server, private readonly DatabaseDumper $dumper) {}

    /**
     * Setiap pemeriksaan memiliki scope: config (nilai konfigurasi), cli (proses PHP CLI yang
     * menjalankan preflight; proses web server dapat berbeda), service (layanan yang dihubungi),
     * external (di luar aplikasi, tidak dapat dibuktikan dari sini).
     *
     * @return array{environment: string, production: bool, production_ready: bool, summary: array<string, int>, checks: array<int, array{key: string, label: string, scope: string, status: string, detail: string}>}
     */
    public function run(): array
    {
        $env = (string) app()->environment();
        $prod = $env === 'production';
        $devOnly = fn (bool $ok, string $detail, string $prodRule) => [
            'status' => $ok ? self::PASS : ($prod ? self::FAIL : self::NOT_APPLICABLE),
            'detail' => $ok ? $detail : $detail.($prod ? '' : ' · wajib di produksi: '.$prodRule),
        ];

        $checks = [];
        $add = function (string $key, string $label, string $status, string $detail) use (&$checks): void {
            $checks[] = ['key' => $key, 'label' => $label, 'scope' => self::scope($key), 'status' => $status, 'detail' => $detail];
        };

        // Aplikasi
        $debug = (bool) config('app.debug');
        $r = $devOnly($prod && ! $debug, "APP_ENV={$env} · APP_DEBUG=".($debug ? 'true' : 'false'), 'APP_ENV=production dan APP_DEBUG=false');
        $add('app.env_debug', 'APP_ENV dan APP_DEBUG', $r['status'], $r['detail']);

        $add('app.key', 'APP_KEY', self::validKey((string) config('app.key'), (string) config('app.cipher')) ? self::PASS : self::FAIL,
            self::validKey((string) config('app.key'), (string) config('app.cipher')) ? 'tersedia dan sesuai cipher (nilai tidak ditampilkan)' : 'kosong atau tidak sesuai cipher');

        $url = (string) config('app.url');
        $scheme = (string) parse_url($url, PHP_URL_SCHEME);
        $host = (string) parse_url($url, PHP_URL_HOST);
        $localHost = $host === '' || in_array($host, ['localhost', '127.0.0.1', '::1'], true) || preg_match('/^(10|192\.168|172\.(1[6-9]|2\d|3[01]))\./', $host) === 1;
        if ($url === '' || $host === '') {
            $add('app.url', 'APP_URL', self::FAIL, 'APP_URL kosong atau tidak sah');
        } else {
            $r = $devOnly($scheme === 'https' && ! $localHost, 'skema '.$scheme.($localHost ? ' · host lokal/LAN' : ' · host publik'), 'https dengan host publik');
            $add('app.url', 'APP_URL dan HTTPS', $r['status'], $r['detail']);
        }
        $add('app.tls_termination', 'TLS di depan aplikasi', self::UNVERIFIED, 'sertifikat dan terminasi TLS berada di luar aplikasi; harus diverifikasi di host');
        $proxies = trim((string) config('app.trusted_proxies', '*'));
        $add('app.trusted_proxies', 'Trusted proxies', $proxies === '*' ? self::UNVERIFIED : self::PASS, self::trustedProxiesLabel()
            .($proxies === '*' ? ' · aman hanya bila aplikasi tidak dapat diakses langsung selain lewat proxy; di produksi isi TRUSTED_PROXIES dengan IP proxy' : ''));

        // Database
        $driver = (string) config('database.default');
        try {
            DB::connection()->getPdo();
            DB::select('select 1');
            $add('db.connectivity', 'Koneksi database', self::PASS, "terhubung · driver {$driver}");
        } catch (Throwable $e) {
            $add('db.connectivity', 'Koneksi database', self::FAIL, class_basename($e).' (rincian tidak ditampilkan)');
        }
        $r = $devOnly($driver === 'pgsql', "driver {$driver}", 'pgsql');
        $add('db.driver', 'Driver database', $driver === 'pgsql' ? self::PASS : $r['status'], $r['detail']);
        if ($driver === 'pgsql') {
            $ssl = (string) config('database.connections.pgsql.sslmode');
            $r = $devOnly(in_array($ssl, ['require', 'verify-ca', 'verify-full'], true), "sslmode {$ssl}", 'sslmode require/verify-full bila database di luar host aplikasi');
            $add('db.ssl', 'TLS koneksi database', $r['status'] === self::FAIL ? self::UNVERIFIED : $r['status'], $r['detail'].($r['status'] === self::FAIL ? ' · tidak wajib bila database di host yang sama' : ''));
        }
        $m = $this->server->migrations();
        $add('db.migrations', 'Status migration', $m['ok'] ? self::PASS : self::FAIL,
            $m['error'] ?? ($m['ok'] ? 'semua migration sudah dijalankan' : count($m['pending']).' belum dijalankan (tidak dijalankan oleh preflight)'));

        // PHP dan unggahan
        $missing = array_values(array_filter(self::REQUIRED_EXTENSIONS, fn (string $ext) => ! extension_loaded($ext)));
        $add('php.extensions', 'Ekstensi PHP', $missing === [] ? self::PASS : self::FAIL,
            'PHP '.PHP_VERSION.($missing === [] ? ' · semua ekstensi wajib ada' : ' · tidak ada: '.implode(', ', $missing)));
        $limits = $this->server->uploadLimits();
        $add('php.upload_limits', 'Batas unggah PHP', $limits['ok'] ? self::PASS : self::FAIL,
            sprintf('proses '.PHP_SAPI.' ini: per file %d MB · per kirim %s · maks %d file (minimum kontrak 2 MB, 8 MB, 2 file; proses web server dapat berbeda, lihat Dashboard)', intdiv($limits['file_bytes'], 1048576), $limits['post_bytes'] === 0 ? 'tanpa batas' : intdiv($limits['post_bytes'], 1048576).' MB', $limits['max_files']));
        $temp = $this->server->uploadTemp();
        $add('php.upload_temp', 'Folder sementara unggah', $temp['ok'] ? self::PASS : self::FAIL, 'proses '.PHP_SAPI.' ini: '.($temp['ok'] ? 'dapat ditulisi' : 'tidak dapat ditulisi atau file_uploads nonaktif'));
        $add('php.http_server', 'Proses PHP web server', self::UNVERIFIED, 'pemeriksaan PHP di atas berasal dari proses '.PHP_SAPI.'; nilai proses web server hanya terlihat di Dashboard Admin → Kesiapan konfigurasi (dibuka lewat HTTP)');

        // Penyimpanan media
        $media = $this->server->mediaStorage();
        $add('storage.media', 'Disk media privat', $media['ok'] ? self::PASS : self::FAIL, "disk {$media['disk']}".($media['driver'] ? " ({$media['driver']})" : '').($media['error'] ? ' · '.$media['error'] : ' dapat ditulisi'));
        $public = (bool) (config('filesystems.disks.'.$media['disk'].'.visibility') === 'public' || ($media['disk'] === 'public'));
        $add('storage.media_private', 'Media tidak publik', $public ? self::FAIL : self::PASS, $public ? 'disk media berstatus publik' : 'disk media tidak dipublikasikan langsung');
        $durable = $media['driver'] !== 'local';
        $add('storage.media_durability', 'Ketahanan media', $durable ? self::UNVERIFIED : ($prod ? self::UNVERIFIED : self::NOT_APPLICABLE),
            $durable ? 'disk objek; retensi dan backup harus diverifikasi di penyedia' : 'disk lokal: wajib volume persisten dan backup di produksi');

        // Sesi
        $sessionDriver = (string) config('session.driver');
        $secure = (bool) config('session.secure');
        $sameSite = (string) config('session.same_site');
        $sessionTableMissing = $sessionDriver === 'database' && ! self::tableExists((string) (config('session.table') ?: 'sessions'));
        $add('session.driver', 'Driver sesi', match (true) {
            $sessionTableMissing => self::FAIL,
            in_array($sessionDriver, ['database', 'redis', 'file'], true) => self::PASS,
            default => $prod ? self::FAIL : self::NOT_APPLICABLE,
        }, "driver {$sessionDriver}".($sessionTableMissing ? ' · tabel sesi tidak ada (login Admin akan gagal)' : ''));
        $r = $devOnly($secure && (bool) config('session.http_only') && in_array($sameSite, ['lax', 'strict'], true),
            'secure='.($secure ? 'true' : 'false').' · http_only='.((bool) config('session.http_only') ? 'true' : 'false').' · same_site='.$sameSite, 'SESSION_SECURE_COOKIE=true, http_only, same_site lax/strict');
        $add('session.cookie', 'Cookie sesi', $r['status'], $r['detail']);

        // Cache dan antrean
        $cache = (string) config('cache.default');
        $cacheOk = $cache !== 'array' && ($cache !== 'database' || self::tableExists((string) config('cache.stores.database.table', 'cache')));
        $add('cache.store', 'Cache', $cacheOk ? self::PASS : self::FAIL, "store {$cache}".($cacheOk ? '' : ' · tidak persisten atau tabel cache tidak ada'));
        $queue = (string) config('queue.default');
        $queueTable = $queue !== 'database' || self::tableExists((string) config('queue.connections.database.table', 'jobs'));
        $add('queue.connection', 'Antrean', $queueTable ? self::UNVERIFIED : self::FAIL,
            "koneksi {$queue}".($queueTable ? ' · aplikasi saat ini tidak mengirim job antrean; worker tidak diperlukan selama itu' : ' · tabel jobs tidak ada'));

        // Scheduler
        $events = collect(app(Schedule::class)->events())->map(fn ($e) => preg_replace('/^.*artisan["\']?\s+/', '', (string) $e->command))->filter()->values()->all();
        $add('scheduler.definitions', 'Jadwal terdefinisi', self::PASS, count($events).' jadwal: '.implode(', ', $events));
        $add('scheduler.runner', 'Runner scheduler', self::UNVERIFIED, 'tidak ada heartbeat; lihat ops:sync-status untuk bukti sinkronisasi terakhir');

        // Aset build
        $vite = self::viteManifest(public_path('build'));
        $hot = is_file(public_path('hot'));
        $add('assets.build', 'Aset Vite', $vite['ok'] && ! ($hot && $prod) ? self::PASS : self::FAIL,
            $vite['detail'].($hot ? ' · public/hot ada (mode dev server Vite'.($prod ? '; hapus di produksi)' : ')') : ''));

        // Alat backup
        $tool = $this->dumper->inspect();
        $add('backup.pg_dump', 'Alat backup database', $tool['ready'] ? self::PASS : self::FAIL, $tool['detail']);

        // Pengaman aktivasi
        foreach ([
            'apkuk.generator.enabled' => 'Generator APKUK SYSTEM',
            'pasila.opener.enabled' => 'Pembuka PASILA otomatis',
        ] as $key => $label) {
            $on = (bool) config($key);
            $add('guard.'.$key, $label, $on ? self::UNVERIFIED : self::PASS, $on ? 'AKTIF · persetujuan aktivasi harus diverifikasi manual' : 'nonaktif (sesuai keadaan sebelum persetujuan)');
        }
        $p0 = (string) config('pasila.p0_strategy');
        $add('guard.p0_strategy', 'Strategi P0 SYSTEM', $p0 === UnavailableP0CandidateStrategy::class ? self::PASS : self::UNVERIFIED, class_basename($p0));

        // Logging
        $level = (string) config('logging.channels.'.config('logging.default').'.level', config('logging.channels.single.level', 'debug'));
        $r = $devOnly(! in_array($level, ['debug'], true), 'channel '.config('logging.default').' · level '.$level, 'LOG_LEVEL minimal info');
        $add('logging.level', 'Level log', $r['status'], $r['detail']);

        $summary = array_count_values(array_column($checks, 'status')) + [self::PASS => 0, self::FAIL => 0, self::UNVERIFIED => 0, self::NOT_APPLICABLE => 0];

        // Siap produksi hanya bila dijalankan di produksi tanpa FAIL dan tanpa UNVERIFIED yang belum
        // dibuktikan manual. Exit code 0 (tanpa FAIL) BUKAN berarti siap produksi.
        $ready = $prod && $summary[self::FAIL] === 0 && $summary[self::UNVERIFIED] === 0;

        return ['environment' => $env, 'production' => $prod, 'production_ready' => $ready, 'summary' => $summary, 'checks' => $checks];
    }

    private static function scope(string $key): string
    {
        return match (true) {
            str_starts_with($key, 'php.') => 'cli',
            in_array($key, ['app.tls_termination', 'scheduler.runner'], true) => 'external',
            str_starts_with($key, 'db.'), str_starts_with($key, 'storage.'), $key === 'backup.pg_dump' => 'service',
            default => 'config',
        };
    }

    /**
     * Manifest Vite harus JSON sah, memuat entri yang dipakai layout, dan semua berkas yang dirujuk
     * (file, css, assets) harus ada.
     *
     * @return array{ok: bool, detail: string}
     */
    public static function viteManifest(string $buildDir): array
    {
        $file = $buildDir.'/manifest.json';
        if (! is_file($file)) {
            return ['ok' => false, 'detail' => 'public/build/manifest.json tidak ada (jalankan npm run build)'];
        }
        $assets = json_decode((string) file_get_contents($file), true);
        if (! is_array($assets) || $assets === []) {
            return ['ok' => false, 'detail' => 'manifest.json tidak sah atau kosong'];
        }
        $missingEntries = array_values(array_diff(self::VITE_ENTRIES, array_keys($assets)));
        $files = [];
        foreach ($assets as $chunk) {
            if (! is_array($chunk) || ! is_string($chunk['file'] ?? null)) {
                return ['ok' => false, 'detail' => 'manifest.json memuat entri tidak sah'];
            }
            $files = array_merge($files, [$chunk['file']], (array) ($chunk['css'] ?? []), (array) ($chunk['assets'] ?? []));
        }
        $missingFiles = array_filter(array_unique($files), fn ($f) => ! is_string($f) || str_contains($f, '..') || ! is_file($buildDir.'/'.$f));
        $ok = $missingEntries === [] && $missingFiles === [];

        return ['ok' => $ok, 'detail' => count($assets).' entri manifest'
            .($missingEntries ? ' · entri layout tidak ada: '.implode(', ', $missingEntries) : '')
            .($missingFiles ? ' · berkas hilang: '.count($missingFiles) : '')];
    }

    private static function validKey(string $key, string $cipher): bool
    {
        if ($key === '') {
            return false;
        }
        $raw = str_starts_with($key, 'base64:') ? base64_decode(substr($key, 7), true) : $key;

        return $raw !== false && strlen($raw) === (str_contains(strtolower($cipher), '128') ? 16 : 32);
    }

    private static function trustedProxiesLabel(): string
    {
        $value = trim((string) config('app.trusted_proxies', '*'));

        return match (true) {
            $value === '*' => 'semua (*): header X-Forwarded-* dipercaya dari klien mana pun',
            $value === '' => 'tidak ada',
            default => count(array_filter(array_map('trim', explode(',', $value)))).' alamat/rentang',
        };
    }

    private static function tableExists(string $table): bool
    {
        try {
            return Schema::hasTable($table);
        } catch (Throwable) {
            return false;
        }
    }
}
