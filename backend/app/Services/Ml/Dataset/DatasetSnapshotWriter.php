<?php

namespace App\Services\Ml\Dataset;

use App\Support\Filesystem\ArtifactPublicationException;
use App\Support\Filesystem\AtomicDirectoryPublisher;
use RuntimeException;
use Throwable;

/**
 * Menulis artefak snapshot dataset ML-01 ke folder lokal privat (di luar Git):
 *   rows.csv, events.csv, schema.json, quality_report.json, evaluation_contract.json,
 *   manifest.json, manifest.sha256
 *
 * Isi data (semua berkas selain manifest) deterministik: data sumber + parameter yang sama
 * menghasilkan byte dan SHA-256 yang sama, dan dataset_version diturunkan dari hash isi itu.
 * Hanya manifest yang memuat waktu pembuatan dan identitas kode. Versi yang sudah ada tidak
 * pernah ditimpa; saat dipakai ulang, manifest.json diverifikasi terhadap manifest.sha256 dan
 * hash berkas yang tercatat di manifest harus cocok dengan berkas di disk dan isi yang dihitung.
 */
final class DatasetSnapshotWriter
{
    public function __construct(private readonly AtomicDirectoryPublisher $publisher = new AtomicDirectoryPublisher) {}

    public const ROW_COLUMNS_FIXED = ['section_id', 'section_key', 'penyulang', 'as_of_date', 'iso_week', 'month', 'feature_window_complete'];

    public const ROW_COLUMNS_LABEL = ['days_since_last_binatang', 'label', 'label_event_count', 'label_status'];

    public const EVENT_COLUMNS = ['event_id', 'event_date', 'penyulang', 'cause_class', 'section_id', 'section_resolution'];

    /** Potongan nama kolom yang tidak boleh ada di artefak (data pribadi/kredensial/bebas). */
    public const FORBIDDEN_COLUMN_FRAGMENTS = ['petugas', 'user', 'nama_', 'personnel', 'foto', 'photo', 'uraian', 'password', 'token', 'email', 'phone', 'telepon', 'keterangan'];

    /**
     * @param  array{rows: array<int, array<string, mixed>>, label_maturity: array<string, mixed>, summary: array<string, mixed>}  $built
     * @param  array{events: array<int, array<string, mixed>>, provenance: array<string, mixed>, source_quality: array<string, mixed>, data_through: ?string}  $source
     * @return array{dir: string, version: string, created: bool, manifest: array<string, mixed>}
     */
    public function write(string $baseDir, array $built, array $source, DatasetParameters $params, ?array $codeIdentity): array
    {
        $rowColumns = self::rowColumns($params);
        self::assertSafeColumns($rowColumns);
        self::assertSafeColumns(self::EVENT_COLUMNS);

        $files = [
            'rows.csv' => self::csv($rowColumns, $built['rows']),
            'events.csv' => self::csv(self::EVENT_COLUMNS, array_map(fn (array $e) => [
                'event_id' => $e['event_id'],
                'event_date' => $e['date'],
                'penyulang' => $e['penyulang'],
                'cause_class' => $e['cause'],
                'section_id' => $e['section_id'],
                'section_resolution' => $e['resolution'],
            ], $source['events'])),
            'schema.json' => self::json(self::schema($params, $rowColumns)),
            'evaluation_contract.json' => self::json((new TemporalEvaluationContract)->build($built['rows'], $params)),
        ];
        $quality = [
            'parameters' => $params->toArray(),
            'summary' => $built['summary'],
            'label_maturity' => $built['label_maturity'],
            'source_quality' => $source['source_quality'],
            'training_readiness' => self::trainingReadiness($built, $source),
        ];
        $files['quality_report.json'] = self::json($quality);

        $hashes = [];
        foreach ($files as $name => $content) {
            $hashes[$name] = hash('sha256', $content);
        }
        $contentSha = hash('sha256', implode("\n", array_map(fn (string $n) => $n.':'.$hashes[$n], array_keys($hashes))));
        $version = 'ml01-bsw-'.($source['data_through'] ?? 'nodata').'-'.substr($contentSha, 0, 12);

        $manifest = [
            'dataset_version' => $version,
            'snapshot_at' => now()->toIso8601String(),
            'schema_version' => DatasetParameters::SCHEMA_VERSION,
            'schema_sha256' => $hashes['schema.json'],
            'content_sha256' => $contentSha,
            'code_identity' => $codeIdentity,
            'dataset_kind' => DatasetParameters::DATASET_KIND,
            'point_in_time_valid' => false,
            'parameters' => $params->toArray(),
            'cut_off_definition' => [
                'as_of_date' => 'Senin awal minggu (tanggal WIB). Satu baris = satu Section x satu as_of_date.',
                'features' => 'Hanya kejadian dengan TANGGAL KEJADIAN < as_of_date (ketat). Ini bukan jaminan bebas kebocoran: sumber tidak mencatat kapan penyebab dan Section kejadian diketahui, jadi informasi itu bisa belum tersedia secara operasional pada as_of_date.',
                'label' => '1 bila ada gangguan BINATANG terpetakan pada [as_of_date, as_of_date + horizon_days); 0 bila tidak ada kejadian atau hanya penyebab lain DAN tidak ada kejadian BINATANG/tanpa penyebab tak terpetakan pada penyulang yang sama; null bila belum matang (IMMATURE), ada kejadian tanpa penyebab (AMBIGUOUS), atau ada kejadian tak terpetakan yang mungkin milik Section ini (AMBIGUOUS_UNRESOLVED).',
                'label_maturity' => 'Bulan matang bila sudah berakhir pada data_through, memiliki minimal satu kejadian (bulan kosong = COVERAGE_UNKNOWN), dan porsi tanpa penyebab <= max_unlabeled_share; berurutan dari awal histori.',
                'evaluation' => 'Lihat evaluation_contract.json: rolling origin dengan purge sebesar horizon; split acak dilarang.',
                'data_through' => $source['data_through'],
            ],
            'source_provenance' => $source['provenance'],
            'files' => array_map(fn (string $name) => [
                'sha256' => $hashes[$name],
                'bytes' => strlen($files[$name]),
                'rows' => str_ends_with($name, '.csv') ? max(0, substr_count($files[$name], "\n") - 1) : null,
            ], array_combine(array_keys($files), array_keys($files))),
            'training_ready' => false,
            'note' => 'Artefak lokal privat. Bukan model dan bukan hasil evaluasi. Jangan dipakai untuk keputusan operasional.',
        ];

        $dir = rtrim($baseDir, '/\\').DIRECTORY_SEPARATOR.$version;
        if (is_dir($dir)) {
            return ['dir' => $dir, 'version' => $version, 'created' => false, 'manifest' => self::verifyExisting($dir, $version, $hashes, $contentSha)];
        }
        $manifestJson = self::json($manifest);

        $tmp = $dir.'.tmp-'.bin2hex(random_bytes(4));
        if (! mkdir($tmp, 0700, true)) {
            throw new RuntimeException('Folder sementara artefak dataset tidak dapat dibuat.');
        }
        try {
            foreach ($files + ['manifest.json' => $manifestJson, 'manifest.sha256' => hash('sha256', $manifestJson)."  manifest.json\n"] as $name => $content) {
                if (file_put_contents($tmp.DIRECTORY_SEPARATOR.$name, $content) !== strlen($content)) {
                    throw new RuntimeException("Gagal menulis {$name}.");
                }
            }
            // Verifikasi isi di disk sebelum publikasi; galat verifikasi terpisah dari galat filesystem.
            try {
                self::verifyExisting($tmp, $version, $hashes, $contentSha);
            } catch (RuntimeException) {
                throw new RuntimeException("Artefak dataset {$version} gagal diverifikasi (manifest/SHA-256) sebelum dipublikasikan; tidak ada versi yang dibuat.");
            }
            try {
                $this->publisher->publish($tmp, $dir, 'Artefak dataset');
            } catch (ArtifactPublicationException $e) {
                // Penulis lain memublikasikan versi yang sama lebih dulu: dipakai hanya bila rantai hash utuh.
                if ($e->reason === ArtifactPublicationException::DESTINATION_EXISTS && is_dir($dir)) {
                    return ['dir' => $dir, 'version' => $version, 'created' => false, 'manifest' => self::verifyExisting($dir, $version, $hashes, $contentSha)];
                }
                throw $e;
            }
        } catch (Throwable $e) {
            throw $e instanceof RuntimeException ? $e : new RuntimeException('Gagal menulis artefak: '.$e::class, 0, $e);
        } finally {
            if (is_dir($tmp)) {
                array_map('unlink', glob($tmp.DIRECTORY_SEPARATOR.'*') ?: []);
                @rmdir($tmp);
            }
        }

        return ['dir' => $dir, 'version' => $version, 'created' => true, 'manifest' => $manifest];
    }

    /**
     * Versi yang sudah ada hanya dipakai ulang bila seluruh rantai hash utuh: manifest.json cocok
     * dengan manifest.sha256, versi dan content_sha256 manifest cocok, dan setiap berkas di disk
     * cocok dengan hash di manifest maupun hash isi yang baru dihitung.
     *
     * @param  array<string, string>  $hashes
     * @return array<string, mixed>
     */
    private static function verifyExisting(string $dir, string $version, array $hashes, string $contentSha): array
    {
        $fail = fn (string $why) => throw new RuntimeException("Versi {$version} sudah ada tetapi {$why}; tidak ditimpa dan tidak dipakai.");
        $manifestPath = $dir.DIRECTORY_SEPARATOR.'manifest.json';
        $sidecarPath = $dir.DIRECTORY_SEPARATOR.'manifest.sha256';
        if (! is_file($manifestPath) || ! is_file($sidecarPath)) {
            $fail('manifest.json/manifest.sha256 tidak lengkap');
        }
        $recorded = strtok((string) file_get_contents($sidecarPath), " \n");
        if ($recorded === false || ! hash_equals($recorded, (string) hash_file('sha256', $manifestPath))) {
            $fail('manifest.json tidak cocok dengan manifest.sha256');
        }
        $manifest = json_decode((string) file_get_contents($manifestPath), true);
        if (! is_array($manifest) || ($manifest['dataset_version'] ?? null) !== $version || ($manifest['content_sha256'] ?? null) !== $contentSha) {
            $fail('versi/content_sha256 di manifest tidak cocok');
        }
        foreach ($hashes as $name => $hash) {
            $path = $dir.DIRECTORY_SEPARATOR.$name;
            if (($manifest['files'][$name]['sha256'] ?? null) !== $hash) {
                $fail("hash {$name} di manifest berbeda dengan isi yang dihitung");
            }
            if (! is_file($path) || hash_file('sha256', $path) !== $hash) {
                $fail("isi {$name} di disk berbeda");
            }
        }

        return $manifest;
    }

    /** @return array<int, string> */
    public static function rowColumns(DatasetParameters $params): array
    {
        $windows = $params->featureWindows;
        sort($windows);
        $features = [];
        foreach ($windows as $days) {
            $features[] = "binatang_{$days}d";
            $features[] = "all_causes_{$days}d";
        }

        return array_merge(self::ROW_COLUMNS_FIXED, $features, self::ROW_COLUMNS_LABEL);
    }

    /** @param  array<int, string>  $columns */
    public static function assertSafeColumns(array $columns): void
    {
        foreach ($columns as $column) {
            foreach (self::FORBIDDEN_COLUMN_FRAGMENTS as $fragment) {
                if (str_contains(strtolower($column), $fragment)) {
                    throw new RuntimeException("Kolom '{$column}' tidak boleh masuk artefak dataset.");
                }
            }
        }
    }

    /**
     * Fakta penghalang training. Tidak pernah menyatakan siap: keputusan ML-0 belum ada di sistem.
     *
     * @return array{training_ready: bool, blockers: array<int, array{code: string, detail: string}>}
     */
    private static function trainingReadiness(array $built, array $source): array
    {
        $blockers = [['code' => 'ML0_NOT_APPROVED', 'detail' => 'Target, grain, horizon, metrik, dan ambang lulus belum disahkan (ML-0).']];

        $matureMonths = count(array_filter($built['label_maturity']['months'] ?? [], fn (array $m) => $m['mature']));
        if ($matureMonths < 12) {
            $blockers[] = ['code' => 'SHORT_MATURE_HISTORY', 'detail' => "Hanya {$matureMonths} bulan berlabel matang; belum mencakup satu siklus musiman penuh (12 bulan)."];
        }
        $runs = $source['provenance']['apkuk_sync_runs']['runs'] ?? 0;
        $blockers[] = ['code' => 'NO_AS_OF_HISTORY', 'detail' => "Sumber tidak menyimpan versi per tanggal (apkuk_sync_runs: {$runs} run). Fitur hanya dari tanggal kejadian gangguan; status/kebutuhan APKUK tidak dapat direkonstruksi per as_of_date."];
        $blockers[] = ['code' => 'SECTION_JOIN_UNVALIDATED', 'detail' => 'Section kejadian diturunkan dari keypoint_pusat (pemutus yang bekerja). Interpretasi ini perlu disahkan.'];
        $blockers[] = ['code' => 'NO_POINT_IN_TIME_AVAILABILITY', 'detail' => 'Tidak ada tanggal kapan penyebab/Section kejadian diketahui (created_at = waktu muat). Dataset hanya RETROSPECTIVE_RESEARCH; evaluasi tidak mewakili kinerja operasional.'];
        $blockers[] = ['code' => 'COVERAGE_UNVERIFIED', 'detail' => 'Kelengkapan pencatatan gangguan per periode tidak terbukti (last_synced_at bukan bukti cakupan).'];

        return ['training_ready' => false, 'blockers' => $blockers];
    }

    /** @return array<string, mixed> */
    private static function schema(DatasetParameters $params, array $rowColumns): array
    {
        $describe = [
            'section_id' => ['string', 'Kunci Section ternormalisasi + "|" + penyulang kanonik (SectionPoskoMap).'],
            'section_key' => ['string', 'Nama Section ternormalisasi.'],
            'penyulang' => ['string', 'Penyulang kanonik (PenyulangName).'],
            'as_of_date' => ['date', 'Cut-off baris: Senin awal minggu, WIB.'],
            'iso_week' => ['string', 'Minggu ISO as_of_date.'],
            'month' => ['int', 'Bulan as_of_date (musiman).'],
            'feature_window_complete' => ['bool', 'Jendela fitur terpanjang seluruhnya di dalam histori.'],
            'days_since_last_binatang' => ['int|null', 'Hari sejak BINATANG terakhir sebelum as_of_date; null bila belum pernah.'],
            'label' => ['int|null', '1/0 target; null bila IMMATURE/AMBIGUOUS/AMBIGUOUS_UNRESOLVED.'],
            'label_event_count' => ['int|null', 'Jumlah BINATANG pada jendela label (bila matang).'],
            'label_status' => ['string', 'MATURE | IMMATURE | AMBIGUOUS | AMBIGUOUS_UNRESOLVED.'],
        ];
        foreach ($params->featureWindows as $days) {
            $describe["binatang_{$days}d"] = ['int', "Jumlah gangguan BINATANG pada [as_of_date-{$days}h, as_of_date)."];
            $describe["all_causes_{$days}d"] = ['int', "Jumlah gangguan semua penyebab (termasuk tanpa penyebab) pada [as_of_date-{$days}h, as_of_date)."];
        }

        return [
            'schema_version' => DatasetParameters::SCHEMA_VERSION,
            'rows.csv' => array_map(fn (string $c) => ['name' => $c, 'type' => $describe[$c][0], 'description' => $describe[$c][1]], $rowColumns),
            'events.csv' => [
                ['name' => 'event_id', 'type' => 'string', 'description' => 'id_gangguan sumber PLN.'],
                ['name' => 'event_date', 'type' => 'date', 'description' => 'tanggal_kejadian.'],
                ['name' => 'penyulang', 'type' => 'string', 'description' => 'Penyulang kanonik.'],
                ['name' => 'cause_class', 'type' => 'string', 'description' => 'BINATANG | OTHER | UNLABELED (penyebab kosong).'],
                ['name' => 'section_id', 'type' => 'string|null', 'description' => 'Section hasil pencocokan; null bila tidak terpetakan.'],
                ['name' => 'section_resolution', 'type' => 'string', 'description' => 'Metode/alasan pencocokan Section.'],
            ],
        ];
    }

    /** @param  array<int, string>  $columns */
    private static function csv(array $columns, array $rows): string
    {
        $out = fopen('php://temp', 'r+');
        fputcsv($out, $columns, ',', '"', '');
        foreach ($rows as $row) {
            fputcsv($out, array_map(fn (string $c) => match (true) {
                ! array_key_exists($c, $row) => throw new RuntimeException("Kolom {$c} tidak ada pada baris."),
                $row[$c] === null => '',
                is_bool($row[$c]) => $row[$c] ? '1' : '0',
                default => (string) $row[$c],
            }, $columns), ',', '"', '');
        }
        rewind($out);
        $content = (string) stream_get_contents($out);
        fclose($out);

        return str_replace("\r\n", "\n", $content);
    }

    private static function json(array $data): string
    {
        return json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
    }
}
