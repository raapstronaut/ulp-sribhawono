<?php

namespace App\Services\Ml\Capture;

use App\Services\Apkuk\ApkukSectionService;
use App\Services\Apkuk\SectionPoskoMap;
use App\Services\Ml\Dataset\DatasetSourceReader;
use App\Support\PenyulangName;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Fondasi capture point-in-time (manual, baca saja). Menyimpan keadaan sumber seperti yang terlihat
 * pada satu snapshot transaksi database, agar fitur kelak dapat disusun hanya dari data yang benar-benar
 * tersedia pada suatu waktu. Sumber gangguans dan apkuks diperbarui di tempat (tanpa histori), sehingga
 * perubahan klasifikasi penyebab, Section, atau kebutuhan APKUK hanya dapat dibuktikan antar-capture.
 *
 * Waktu yang dibedakan:
 * - event_date / event_lepas_raw: waktu kejadian menurut sumber (bukan waktu data tersedia);
 * - observed_at: waktu transaksi snapshot dibaca (waktu nyata, tidak pernah tanggal historis rekaan);
 * - source_last_synced_at / source_updated_at: waktu sinkronisasi/ubah baris sumber di sistem ini;
 * - extracted_at: waktu artefak disusun.
 *
 * Capture hanya membuktikan ketersediaan sejak observed_at; tidak berlaku surut. Tidak ada scheduler;
 * tidak ada tabel baru; artefak ke storage privat (di luar Git) dengan manifest SHA-256.
 */
final class PointInTimeCapture
{
    /** Percobaan rename maksimum untuk kegagalan sementara (berkas sedang dibuka proses lain). */
    public const PUBLISH_ATTEMPTS = 5;

    /** Jeda awal antar-percobaan (ms), bertambah linear: 50, 100, 150, 200. */
    public const PUBLISH_BACKOFF_MS = 50;

    /** @var (\Closure(string, string): array{ok: bool, error: ?string})|null */
    private ?\Closure $renamer = null;

    /** @var (\Closure(int): void)|null */
    private ?\Closure $sleeper = null;

    public const VERSION = 'ml.pit.capture.v1';

    public const DIR = 'app/private/ml-captures';

    public const FILES = [
        'events.csv' => ['event_id', 'event_date', 'event_lepas_raw', 'penyulang', 'sumber_data', 'cause_normalized', 'cause_class', 'jenis_hewan_normalized', 'keypoint_key', 'section_id', 'section_resolution', 'source_last_synced_at', 'source_updated_at', 'row_created_at'],
        'apkuk.csv' => ['apkuk_id', 'source_id', 'report_date', 'penyulang', 'section_source', 'no_tiang', 'status', 'kurang_bh', 'terpasang_bh', 'source_missing_at', 'row_updated_at'],
        'sections.csv' => ['section_key', 'penyulang', 'posko', 'held_reason'],
    ];

    /** Kolom pembanding antar-capture per berkas; perubahan nilai dicatat sebagai perubahan. */
    private const TRACKED = [
        'events.csv' => ['key' => 'event_id', 'fields' => ['cause_class' => 'cause_class_changed', 'section_id' => 'section_changed', 'event_date' => 'event_date_changed']],
        'apkuk.csv' => ['key' => 'apkuk_id', 'fields' => ['status' => 'status_changed', 'kurang_bh' => 'kurang_bh_changed', 'section_source' => 'section_changed', 'source_missing_at' => 'source_missing_changed']],
        'sections.csv' => ['key' => null, 'fields' => ['posko' => 'posko_changed', 'held_reason' => 'held_reason_changed']],
    ];

    /**
     * Membaca sumber. Wajib dipanggil di dalam ReadOnlySnapshot (READ ONLY, REPEATABLE READ).
     * Minimisasi data: tanpa nama petugas, foto, uraian bebas, koordinat, atau tabel transaksi operasional.
     *
     * @return array{observed_at: string, rows: array<string, array<int, array<int, string>>>, sources: array<string, mixed>}
     */
    public function collect(SectionPoskoMap $map): array
    {
        $observedAt = $this->transactionTime();
        $reference = DatasetSourceReader::sectionIndex($map);

        $events = [];
        foreach (DB::table('gangguans')->orderBy('id_gangguan')->get(['id_gangguan', 'tanggal_kejadian', 'lepas', 'penyulang', 'sumber_data', 'penyebab', 'jenis_hewan', 'keypoint_pusat', 'last_synced_at', 'updated_at', 'created_at']) as $r) {
            $penyulang = PenyulangName::canonical($r->penyulang);
            [$sectionId, $how] = DatasetSourceReader::resolveSection($reference['index'], $reference['held'], $r->keypoint_pusat, $penyulang);
            $events[] = [
                (string) $r->id_gangguan, self::date($r->tanggal_kejadian), (string) $r->lepas, (string) $penyulang, (string) $r->sumber_data,
                ApkukSectionService::normalize($r->penyebab), DatasetSourceReader::causeClass($r->penyebab), ApkukSectionService::normalize($r->jenis_hewan),
                ApkukSectionService::normalize($r->keypoint_pusat), (string) $sectionId, $how,
                self::time($r->last_synced_at), self::time($r->updated_at), self::time($r->created_at),
            ];
        }

        $apkuk = [];
        foreach (DB::table('apkuks')->orderBy('id')->get(['id', 'source_id', 'tanggal', 'penyulang', 'section', 'no_tiang', 'status', 'kurang_bh', 'terpasang_bh', 'source_missing_at', 'updated_at']) as $r) {
            $apkuk[] = [
                (string) $r->id, (string) $r->source_id, self::date($r->tanggal), (string) PenyulangName::canonical($r->penyulang),
                ApkukSectionService::normalize($r->section), ApkukSectionService::normalize($r->no_tiang), ApkukSectionService::normalize($r->status),
                (string) $r->kurang_bh, (string) $r->terpasang_bh, self::time($r->source_missing_at), self::time($r->updated_at),
            ];
        }

        $sections = [];
        foreach ($map->entries() as $entry) {
            $sections[] = [$entry['key'], $entry['penyulang'], (string) ($entry['posko']?->kode_posko ?? ''), (string) ($entry['reason'] ?? '')];
        }
        usort($sections, fn (array $a, array $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        $lastRun = DB::table('apkuk_sync_runs')->where('snapshot_accepted', true)->orderByDesc('id')->first(['id', 'status', 'source_digest', 'started_at', 'finished_at']);

        return [
            'observed_at' => $observedAt,
            'rows' => ['events.csv' => $events, 'apkuk.csv' => $apkuk, 'sections.csv' => $sections],
            'sources' => [
                'gangguans' => [
                    'rows' => count($events),
                    'source_last_synced_at_max' => self::time(DB::table('gangguans')->max('last_synced_at')),
                    'source_updated_at_max' => self::time(DB::table('gangguans')->max('updated_at')),
                    'event_date_max' => $events === [] ? null : max(array_column($events, 1)),
                ],
                'apkuks' => [
                    'rows' => count($apkuk),
                    'source_updated_at_max' => self::time(DB::table('apkuks')->max('updated_at')),
                    'last_accepted_sync_run' => $lastRun === null ? null : [
                        'id' => (int) $lastRun->id, 'status' => $lastRun->status, 'source_digest' => $lastRun->source_digest,
                        'started_at' => self::time($lastRun->started_at), 'finished_at' => self::time($lastRun->finished_at),
                    ],
                ],
                'keypoints' => [
                    'rows' => DB::table('keypoints')->count(),
                    'source_last_synced_at_max' => self::time(DB::table('keypoints')->max('last_synced_at')),
                ],
                'section_reference' => [
                    'source' => 'section_pic_source_rows via SectionPoskoMap',
                    'entries' => count($sections),
                    'held_entries_by_reason' => $reference['held_by_reason'],
                    'source_updated_at_max' => self::time(DB::table('section_pic_source_rows')->max('updated_at')),
                ],
            ],
        ];
    }

    /**
     * Menyusun berkas dan manifest. Murni: tidak membaca database atau berkas.
     *
     * @param  array<string, mixed>  $collected  hasil collect()
     * @param  array{manifest: array<string, mixed>, rows: array<string, array<int, array<int, string>>>}|null  $previous  capture sebelumnya yang sudah terverifikasi
     * @param  array<string, mixed>  $codeIdentity
     * @return array{capture_id: string, files: array<string, string>, manifest: array<string, mixed>, diff: ?array<string, mixed>}
     */
    public function build(array $collected, ?array $previous, CarbonImmutable $extractedAt, array $codeIdentity = []): array
    {
        $files = [];
        $fileMeta = [];
        $rows = [];
        foreach (self::FILES as $name => $columns) {
            // Nilai disimpan dan dibandingkan dalam bentuk yang sama dengan isi berkas.
            $rows[$name] = array_map(fn (array $row) => array_map(self::cell(...), $row), $collected['rows'][$name]);
            $files[$name] = self::csv($columns, $rows[$name]);
            $fileMeta[$name] = ['sha256' => hash('sha256', $files[$name]), 'rows' => count($rows[$name]), 'columns' => $columns];
        }
        $contentSha = hash('sha256', implode("\n", array_map(fn (string $n) => $n.':'.$fileMeta[$n]['sha256'], array_keys($fileMeta))));
        $observed = CarbonImmutable::parse($collected['observed_at'])->utc();
        $captureId = 'pit-'.$observed->format('Ymd\THis\Z').'-'.substr($contentSha, 0, 12);

        $diff = $previous === null ? null : $this->diff($previous['rows'], $rows);

        $manifest = [
            'capture_version' => self::VERSION,
            'capture_id' => $captureId,
            'purpose' => 'POINT_IN_TIME_CAPTURE',
            'observed_at' => $observed->toIso8601String(),
            'extracted_at' => $extractedAt->utc()->toIso8601String(),
            'availability_proven_from' => $observed->toIso8601String(),
            'retroactive' => false,
            'time_semantics' => [
                'event_date' => 'tanggal_kejadian sumber; waktu kejadian, bukan waktu data tersedia.',
                'event_lepas_raw' => 'jam lepas mentah dari sumber, tidak ditafsirkan.',
                'observed_at' => 'Waktu transaksi snapshot database (UTC). Isi capture terbukti tersedia di sistem paling lambat pada waktu ini.',
                'source_last_synced_at' => 'Waktu sinkronisasi terakhir baris sumber; bukan bukti kelengkapan periode.',
                'source_updated_at' => 'Waktu baris terakhir berubah di sistem ini; sumber diperbarui di tempat tanpa histori.',
                'extracted_at' => 'Waktu artefak disusun.',
            ],
            'note' => 'Capture membuktikan ketersediaan hanya sejak observed_at, tidak berlaku surut. Perubahan klasifikasi penyebab, Section, dan kebutuhan APKUK hanya terlihat antar-capture.',
            'sources' => $collected['sources'],
            'files' => $fileMeta,
            'content_sha256' => $contentSha,
            'previous' => $previous === null ? null : [
                'capture_id' => $previous['manifest']['capture_id'],
                'observed_at' => $previous['manifest']['observed_at'],
                'content_sha256' => $previous['manifest']['content_sha256'],
                'verified' => true,
                'unchanged' => $previous['manifest']['content_sha256'] === $contentSha,
            ],
            'changes' => $diff === null ? null : array_map(fn (array $f) => array_map(fn ($v) => is_array($v) ? count($v) : $v, $f), $diff),
            'coverage' => $this->coverage($rows),
            'code_identity' => $codeIdentity,
            'training_ready' => false,
            'point_in_time_valid_from' => $observed->toIso8601String(),
            'operational_approved' => false,
        ];

        return ['capture_id' => $captureId, 'files' => $files, 'manifest' => $manifest, 'diff' => $diff];
    }

    /**
     * Menulis capture baru (direktori eksklusif) setelah memverifikasi capture sebelumnya.
     *
     * @param  array<string, mixed>  $collected
     * @param  array<string, mixed>  $codeIdentity
     * @return array{capture_id: string, dir: string, manifest: array<string, mixed>, publish_attempts: int}
     */
    public function write(string $storagePath, array $collected, CarbonImmutable $extractedAt, array $codeIdentity = []): array
    {
        $root = $storagePath.'/'.self::DIR;
        if (! is_dir($root) && ! mkdir($root, 0700, true) && ! is_dir($root)) {
            throw new RuntimeException('Folder capture tidak dapat dibuat.');
        }
        $previous = $this->latest($storagePath);
        $built = $this->build($collected, $previous, $extractedAt, $codeIdentity);
        $dir = $root.'/'.$built['capture_id'];
        if (file_exists($dir)) {
            throw new RuntimeException('Capture dengan ID yang sama sudah ada.');
        }
        // Atomik: seluruh berkas ditulis ke folder sementara (tidak cocok pola pit-*), diverifikasi,
        // lalu di-rename sekali. Kegagalan di tengah tidak pernah meninggalkan capture setengah jadi.
        $tmp = $root.'/.tmp-'.$built['capture_id'].'-'.bin2hex(random_bytes(4));
        if (! @mkdir($tmp, 0700)) {
            throw new RuntimeException('Folder sementara capture tidak dapat dibuat.');
        }
        try {
            foreach ($built['files'] as $name => $content) {
                self::put($tmp.'/'.$name, $content);
            }
            if ($built['diff'] !== null) {
                self::put($tmp.'/diff.json', json_encode($built['diff'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n");
            }
            $json = json_encode($built['manifest'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
            self::put($tmp.'/manifest.json', $json);
            self::put($tmp.'/manifest.sha256', hash('sha256', $json)."  manifest.json\n");
            if ($this->verify($tmp, $built['capture_id']) === null) {
                throw new RuntimeException('Capture gagal diverifikasi (manifest/SHA-256) sebelum dipublikasikan; tidak ada capture yang dibuat.');
            }
            $attempts = $this->publish($tmp, $dir);
        } finally {
            if (is_dir($tmp)) {
                array_map('unlink', glob($tmp.'/*') ?: []);
                @rmdir($tmp);
            }
        }

        return ['capture_id' => $built['capture_id'], 'dir' => $dir, 'manifest' => $built['manifest'], 'publish_attempts' => $attempts];
    }

    /**
     * Seam OS untuk uji: rename dan jeda dapat diganti. Produksi memakai rename() dan usleep().
     *
     * @param  \Closure(string, string): array{ok: bool, error: ?string}  $renamer
     * @param  \Closure(int): void  $sleeper  menerima milidetik
     */
    public function withFilesystem(\Closure $renamer, \Closure $sleeper): self
    {
        $clone = clone $this;
        $clone->renamer = $renamer;
        $clone->sleeper = $sleeper;

        return $clone;
    }

    /**
     * Publikasi atomik folder sementara yang sudah terverifikasi menjadi capture.
     *
     * - Tujuan yang sudah ada tidak pernah ditimpa (di POSIX rename() mengganti folder kosong).
     * - Hanya kegagalan yang aman diulang yang di-retry, terbatas PUBLISH_ATTEMPTS: Windows
     *   "Access is denied" (5) / "used by another process" (32) selagi folder sementara masih ada
     *   dan tujuan belum ada. Kegagalan lain, atau batas percobaan habis, tetap error (fail-closed).
     * - Pesan error memuat pesan OS dan nomor percobaan, tanpa isi berkas.
     */
    private function publish(string $tmp, string $dir): int
    {
        $rename = $this->renamer ?? static function (string $from, string $to): array {
            // Handler lokal: handler error Laravel menelan peringatan @rename sehingga
            // error_get_last() kosong; pesan OS (mis. "Access is denied (code: 5)") harus tertangkap.
            $message = null;
            set_error_handler(static function (int $level, string $text) use (&$message): bool {
                $message = $text;

                return true;
            });
            try {
                $ok = rename($from, $to);
            } finally {
                restore_error_handler();
            }

            return ['ok' => $ok, 'error' => $ok ? null : ($message ?? 'rename gagal tanpa pesan OS')];
        };
        $sleep = $this->sleeper ?? static fn (int $ms) => usleep($ms * 1000);

        for ($attempt = 1; ; $attempt++) {
            if (file_exists($dir)) {
                throw new RuntimeException('Capture tidak dipublikasikan: tujuan '.basename($dir).' sudah ada dan tidak ditimpa.');
            }
            $result = $rename($tmp, $dir);
            if ($result['ok']) {
                return $attempt;
            }
            $error = (string) $result['error'];
            if (file_exists($dir)) {
                throw new RuntimeException('Capture tidak dipublikasikan: tujuan '.basename($dir).' muncul saat rename, sudah ada dan tidak ditimpa.');
            }
            $transient = is_dir($tmp) && ! file_exists($dir) && self::isTransientRenameError($error);
            if (! $transient || $attempt >= self::PUBLISH_ATTEMPTS) {
                throw new RuntimeException(sprintf(
                    'Capture gagal dipindahkan (%s, percobaan %d/%d): %s; tidak ada capture yang dibuat.',
                    $transient ? 'sementara, batas percobaan habis' : 'permanen', $attempt, self::PUBLISH_ATTEMPTS, self::safeOsMessage($error, $tmp, $dir),
                ));
            }
            $sleep(self::PUBLISH_BACKOFF_MS * $attempt);
        }
    }

    public static function isTransientRenameError(string $error): bool
    {
        return preg_match('/\(code: (5|32)\)|Access is denied|being used by another process/i', $error) === 1;
    }

    /** Pesan OS tanpa path absolut (hanya nama folder). */
    private static function safeOsMessage(string $error, string $tmp, string $dir): string
    {
        return str_replace([$tmp, $dir, str_replace('/', '\\', $tmp), str_replace('/', '\\', $dir)], [basename($tmp), basename($dir), basename($tmp), basename($dir)], $error);
    }

    /**
     * Capture terakhir (urut capture_id = urut observed_at) yang lolos verifikasi hash. Capture
     * yang rusak tidak dipakai sebagai pembanding (fail-closed).
     *
     * @return array{manifest: array<string, mixed>, rows: array<string, array<int, array<int, string>>>}|null
     */
    public function latest(string $storagePath): ?array
    {
        $dirs = glob($storagePath.'/'.self::DIR.'/pit-*', GLOB_ONLYDIR) ?: [];
        rsort($dirs);
        foreach ($dirs as $dir) {
            $loaded = $this->verify($dir);
            if ($loaded !== null) {
                return $loaded;
            }
        }

        return null;
    }

    /** @return array{manifest: array<string, mixed>, rows: array<string, array<int, array<int, string>>>}|null */
    public function verify(string $dir, ?string $expectedId = null): ?array
    {
        $json = @file_get_contents($dir.'/manifest.json');
        $sha = @file_get_contents($dir.'/manifest.sha256');
        if ($json === false || $sha === false || strtok($sha, ' ') !== hash('sha256', $json)) {
            return null;
        }
        $manifest = json_decode($json, true);
        if (! is_array($manifest) || ($manifest['capture_version'] ?? null) !== self::VERSION || ($expectedId ?? basename($dir)) !== ($manifest['capture_id'] ?? null)) {
            return null;
        }
        $rows = [];
        foreach (self::FILES as $name => $columns) {
            $content = @file_get_contents($dir.'/'.$name);
            if ($content === false || hash('sha256', $content) !== ($manifest['files'][$name]['sha256'] ?? null)) {
                return null;
            }
            $parsed = self::parseCsv($content, $columns);
            if ($parsed === null) {
                return null;
            }
            $rows[$name] = $parsed;
        }

        return ['manifest' => $manifest, 'rows' => $rows];
    }

    /**
     * @param  array<string, array<int, array<int, string>>>  $before
     * @param  array<string, array<int, array<int, string>>>  $after
     * @return array<string, array<string, mixed>>
     */
    private function diff(array $before, array $after): array
    {
        $out = [];
        foreach (self::TRACKED as $name => $spec) {
            $columns = self::FILES[$name];
            $keyOf = fn (array $row) => $spec['key'] === null ? $row[0].'|'.$row[1] : $row[array_search($spec['key'], $columns, true)];
            $old = [];
            foreach ($before[$name] as $row) {
                $old[$keyOf($row)] = $row;
            }
            $new = [];
            foreach ($after[$name] as $row) {
                $new[$keyOf($row)] = $row;
            }
            $entry = ['added' => array_values(array_map('strval', array_keys(array_diff_key($new, $old)))), 'removed' => array_values(array_map('strval', array_keys(array_diff_key($old, $new))))];
            foreach ($spec['fields'] as $field => $label) {
                $entry[$label] = [];
            }
            foreach (array_intersect_key($new, $old) as $key => $row) {
                foreach ($spec['fields'] as $field => $label) {
                    $i = array_search($field, $columns, true);
                    if ($old[$key][$i] !== $row[$i]) {
                        $entry[$label][] = ['key' => (string) $key, 'from' => $old[$key][$i], 'to' => $row[$i]];
                    }
                }
            }
            $out[$name] = $entry;
        }

        return $out;
    }

    /**
     * @param  array<string, array<int, array<int, string>>>  $rows
     * @return array<string, mixed>
     */
    private function coverage(array $rows): array
    {
        $events = $rows['events.csv'];
        $byMonth = [];
        $resolution = [];
        $cause = [];
        $source = [];
        $neverSynced = 0;
        foreach ($events as $e) {
            $month = substr($e[1], 0, 7) ?: 'TANPA_TANGGAL';
            $byMonth[$month] = ($byMonth[$month] ?? 0) + 1;
            $resolution[$e[10]] = ($resolution[$e[10]] ?? 0) + 1;
            $cause[$e[6]] = ($cause[$e[6]] ?? 0) + 1;
            $source[$e[4]] = ($source[$e[4]] ?? 0) + 1;
            $neverSynced += $e[11] === '' ? 1 : 0;
        }
        ksort($byMonth);
        ksort($resolution);
        ksort($cause);
        ksort($source);
        $apkukActive = array_filter($rows['apkuk.csv'], fn (array $r) => $r[9] === '');

        return [
            'events_by_month' => $byMonth,
            'events_by_cause_class' => $cause,
            'events_by_source' => $source,
            'events_section_resolution' => $resolution,
            'events_without_last_synced_at' => $neverSynced,
            'apkuk_active_reports' => count($apkukActive),
            'apkuk_archived_reports' => count($rows['apkuk.csv']) - count($apkukActive),
            'section_entries_held' => count(array_filter($rows['sections.csv'], fn (array $r) => $r[3] !== '')),
            'note' => 'Bulan tanpa kejadian tidak membuktikan nol gangguan; kelengkapan sumber belum terverifikasi.',
        ];
    }

    private function transactionTime(): string
    {
        // PostgreSQL: waktu mulai transaksi snapshot (sama untuk seluruh bacaan di dalamnya).
        if (DB::connection()->getDriverName() === 'pgsql') {
            return CarbonImmutable::parse((string) DB::selectOne('select transaction_timestamp() as t')->t)->utc()->toIso8601String();
        }

        return CarbonImmutable::now()->utc()->toIso8601String();
    }

    private static function put(string $path, string $content): void
    {
        if (file_put_contents($path, $content) !== strlen($content)) {
            throw new RuntimeException('Berkas capture tidak tertulis lengkap.');
        }
    }

    private static function date(mixed $value): string
    {
        return $value === null ? '' : substr((string) $value, 0, 10);
    }

    private static function time(mixed $value): string
    {
        // Kolom timestamp tersimpan dalam UTC (timezone aplikasi), tanpa offset.
        return $value === null || $value === '' ? '' : CarbonImmutable::parse((string) $value, 'UTC')->utc()->toIso8601String();
    }

    /** Netralkan awalan formula spreadsheet (kecuali angka); nilai lain apa adanya. */
    private static function cell(string $value): string
    {
        return preg_match('/^[=+\-@\t\r]/', $value) === 1 && ! is_numeric($value) ? "'".$value : $value;
    }

    /**
     * @param  array<int, string>  $columns
     * @param  array<int, array<int, string>>  $rows
     */
    private static function csv(array $columns, array $rows): string
    {
        $handle = fopen('php://temp', 'r+');
        fputcsv($handle, $columns, ',', '"', '');
        foreach ($rows as $row) {
            fputcsv($handle, $row, ',', '"', '');
        }
        rewind($handle);
        $content = (string) stream_get_contents($handle);
        fclose($handle);

        return $content;
    }

    /**
     * @param  array<int, string>  $columns
     * @return array<int, array<int, string>>|null
     */
    private static function parseCsv(string $content, array $columns): ?array
    {
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $content);
        rewind($handle);
        $header = fgetcsv($handle, null, ',', '"', '');
        if ($header !== $columns) {
            fclose($handle);

            return null;
        }
        $rows = [];
        while (($row = fgetcsv($handle, null, ',', '"', '')) !== false) {
            $rows[] = array_map('strval', $row);
        }
        fclose($handle);

        return $rows;
    }
}
