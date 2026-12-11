<?php

namespace Tests\Feature\Ml;

use App\Services\Ml\Dataset\CodeIdentity;
use App\Services\Ml\Dataset\DatasetParameters;
use App\Services\Ml\Dataset\DatasetSnapshotWriter;
use App\Services\Ml\Dataset\MlDatasetEnvironment;
use App\Services\Ml\Dataset\SectionWeekDatasetBuilder;
use App\Support\Filesystem\ArtifactPublicationException;
use App\Support\Filesystem\AtomicDirectoryPublisher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Tests\Feature\Operations\OperationsTestCase;

/**
 * Command ml:dataset-snapshot end to end di SQLite: sumber diminimalkan, data simulasi dan nama
 * petugas tidak masuk artefak, isi deterministik, versi tidak pernah ditimpa, database tidak berubah.
 */
class MlDatasetSnapshotTest extends OperationsTestCase
{
    private string $storage;

    protected function setUp(): void
    {
        parent::setUp();

        $this->storage = sys_get_temp_dir().DIRECTORY_SEPARATOR.'ulp-ml-test-'.uniqid();
        mkdir($this->storage.'/app/private', 0700, true);
        $this->app->useStoragePath($this->storage);

        DB::table('section_pic_source_rows')->insert([
            'penyulang_raw' => 'REOG', 'pemutus_raw' => 'RECLOSER A', 'posko_pic_raw' => 'PUGUNG',
            'source_row_number' => 2, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $events = [
            ['G-1', '2026-01-03', 'BINATANG', 'RECLOSER A', 'REOG', 'PLN_PUSAT'],
            ['G-2', '2026-02-11', 'PETIR', 'RECLOSER A', 'REOG', 'PLN_PUSAT'],
            ['G-3', '2026-03-17', 'BINATANG', 'Recloser  a', 'REOG', 'PLN_PUSAT'],   // spasi/kapital dinormalisasi
            ['G-4', '2026-03-20', 'BINATANG', 'RECLOSER X', 'REOG', 'PLN_PUSAT'],    // Section tidak dikenal
            ['G-5', '2026-03-21', 'BINATANG', 'RECLOSER A', 'ZAPIN', 'PLN_PUSAT'],   // penyulang tidak cocok
            ['SIM-1', '2026-02-20', 'BINATANG', 'RECLOSER A', 'REOG', 'UJI INTEGRASI'], // bukan sumber sah
            ['G-6', '2026-04-05', '', 'RECLOSER A', 'REOG', 'PLN_PUSAT'],             // April tidak matang
        ];
        foreach ($events as [$id, $date, $cause, $keypoint, $penyulang, $source]) {
            DB::table('gangguans')->insert([
                'id_gangguan' => $id, 'tanggal_kejadian' => $date, 'penyebab' => $cause, 'keypoint_pusat' => $keypoint,
                'penyulang' => $penyulang, 'sumber_data' => $source, 'no_tiang' => 'F.REOG.000001',
                'uraian_penyebab' => 'Uraian bebas Pak Rahasia', 'foto_gangguan_url' => 'https://foto.example/rahasia.jpg',
                'last_synced_at' => '2026-04-30 10:00:00', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $this->apkuk(['petugas' => 'Budi Rahasia Petugas']);
    }

    protected function tearDown(): void
    {
        $this->deleteTree($this->storage);
        parent::tearDown();
    }

    private function deleteTree(string $dir): void
    {
        foreach (glob($dir.'/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $path) {
            is_dir($path) ? $this->deleteTree($path) : unlink($path);
        }
        @rmdir($dir);
    }

    private function artifactDir(): string
    {
        $dirs = glob($this->storage.'/app/private/ml-datasets/ml01-bsw-*', GLOB_ONLYDIR) ?: [];
        $this->assertCount(1, $dirs);

        return $dirs[0];
    }

    public function test_snapshot_is_written_with_manifest_hashes_and_without_sensitive_or_simulated_data(): void
    {
        $before = [DB::table('gangguans')->count(), DB::table('apkuks')->count(), DB::table('work_orders')->count()];

        $this->artisan('ml:dataset-snapshot')->assertSuccessful()->expectsOutputToContain('Artefak dibuat: ml01-bsw-2026-04-30-');

        $dir = $this->artifactDir();
        $this->assertSame(['evaluation_contract.json', 'events.csv', 'manifest.json', 'manifest.sha256', 'quality_report.json', 'rows.csv', 'schema.json'], array_values(array_diff(scandir($dir), ['.', '..'])));
        $manifest = json_decode(file_get_contents($dir.'/manifest.json'), true);
        foreach (['rows.csv', 'events.csv', 'schema.json', 'quality_report.json', 'evaluation_contract.json'] as $file) {
            $this->assertSame(hash_file('sha256', $dir.'/'.$file), $manifest['files'][$file]['sha256'], $file);
        }
        $this->assertSame($manifest['schema_sha256'], $manifest['files']['schema.json']['sha256']);
        $this->assertFalse($manifest['training_ready']);
        $this->assertSame(DatasetParameters::SCHEMA_VERSION, $manifest['schema_version']);
        $this->assertSame('2026-04-30', $manifest['cut_off_definition']['data_through']);

        // Tidak ada data pribadi, teks bebas, foto, atau sumber simulasi di artefak mana pun.
        $all = implode("\n", array_map(fn ($f) => file_get_contents($dir.'/'.$f), ['rows.csv', 'events.csv', 'schema.json', 'quality_report.json', 'manifest.json']));
        foreach (['Rahasia', 'Budi', 'foto.example', 'SIM-1', 'Uraian bebas'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $all);
        }
        $this->assertSame(['UJI INTEGRASI' => 1], json_decode(file_get_contents($dir.'/quality_report.json'), true)['source_quality']['excluded']['source_not_allowed']);

        $events = array_map('str_getcsv', file($dir.'/events.csv', FILE_IGNORE_NEW_LINES));
        $resolution = array_column(array_slice($events, 1), 5, 0);
        $this->assertSame([
            'G-1' => 'RESOLVED_KEYPOINT_PUSAT', 'G-2' => 'RESOLVED_KEYPOINT_PUSAT', 'G-3' => 'RESOLVED_KEYPOINT_PUSAT',
            'G-4' => 'UNKNOWN_SECTION', 'G-5' => 'PENYULANG_MISMATCH', 'G-6' => 'RESOLVED_KEYPOINT_PUSAT',
        ], $resolution);

        $quality = json_decode(file_get_contents($dir.'/quality_report.json'), true);
        $this->assertSame('2026-03-31', $quality['label_maturity']['mature_through']);
        $this->assertContains('ML0_NOT_APPROVED', array_column($quality['training_readiness']['blockers'], 'code'));
        $this->assertSame($before, [DB::table('gangguans')->count(), DB::table('apkuks')->count(), DB::table('work_orders')->count()]);
    }

    public function test_rerun_on_same_data_is_byte_identical_and_never_overwrites(): void
    {
        $this->artisan('ml:dataset-snapshot')->assertSuccessful();
        $dir = $this->artifactDir();
        $rows = hash_file('sha256', $dir.'/rows.csv');

        $this->artisan('ml:dataset-snapshot')->assertSuccessful()->expectsOutputToContain('Versi identik sudah ada');
        $this->assertSame($rows, hash_file('sha256', $this->artifactDir().'/rows.csv'));

        // Isi yang diubah diam-diam terdeteksi: versi yang sama tidak boleh berisi data berbeda.
        file_put_contents($dir.'/rows.csv', "dirusak\n");
        $this->artisan('ml:dataset-snapshot')->assertFailed();
        $this->assertSame("dirusak\n", file_get_contents($dir.'/rows.csv'));
    }

    public function test_new_source_data_produces_a_new_version(): void
    {
        $this->artisan('ml:dataset-snapshot')->assertSuccessful();
        DB::table('gangguans')->where('id_gangguan', 'G-2')->update(['penyebab' => 'BINATANG']);
        $this->artisan('ml:dataset-snapshot')->assertSuccessful()->expectsOutputToContain('Artefak dibuat');

        $this->assertCount(2, glob($this->storage.'/app/private/ml-datasets/ml01-bsw-*', GLOB_ONLYDIR));
    }

    public function test_dry_run_writes_nothing(): void
    {
        $this->artisan('ml:dataset-snapshot --dry-run')->assertSuccessful()->expectsOutputToContain('Dry-run');
        $this->assertDirectoryDoesNotExist($this->storage.'/app/private/ml-datasets');
    }

    public function test_refuses_outside_local_database_guard(): void
    {
        config(['database.connections.sqlite.database' => $this->storage.'/lain.sqlite']);
        $this->artisan('ml:dataset-snapshot --dry-run')->assertFailed()->expectsOutputToContain('Ditolak');
    }

    public function test_forbidden_columns_are_refused_by_the_writer(): void
    {
        $this->expectException(RuntimeException::class);
        DatasetSnapshotWriter::assertSafeColumns(['section_id', 'nama_petugas']);
    }

    public function test_writer_leaves_no_temporary_directory_and_rows_header_matches_schema(): void
    {
        $params = new DatasetParameters;
        $source = [
            'events' => [['event_id' => 'E1', 'date' => '2026-01-05', 'cause' => 'BINATANG', 'section_id' => 'S|REOG', 'penyulang' => 'REOG', 'resolution' => 'RESOLVED_KEYPOINT_PUSAT']],
            'provenance' => ['apkuk_sync_runs' => ['runs' => 0]], 'source_quality' => [], 'data_through' => '2026-02-28',
        ];
        $built = (new SectionWeekDatasetBuilder)->build($source['events'], [['section_id' => 'S|REOG', 'section_key' => 'S', 'penyulang' => 'REOG']], '2026-02-28', $params);
        $base = $this->storage.'/app/private/ml-datasets';

        $result = (new DatasetSnapshotWriter)->write($base, $built, $source, $params, ['git_head' => null]);

        $this->assertSame([basename($result['dir'])], array_values(array_diff(scandir($base), ['.', '..'])));
        $header = str_getcsv(strtok(file_get_contents($result['dir'].'/rows.csv'), "\n"));
        $schema = json_decode(file_get_contents($result['dir'].'/schema.json'), true);
        $this->assertSame(array_column($schema['rows.csv'], 'name'), $header);
        $this->assertSame(DatasetSnapshotWriter::rowColumns($params), $header);
    }

    public function test_writer_reuses_a_concurrently_published_valid_version_and_fails_closed_otherwise(): void
    {
        $params = new DatasetParameters;
        $source = [
            'events' => [['event_id' => 'E1', 'date' => '2026-01-05', 'cause' => 'BINATANG', 'section_id' => 'S|REOG', 'penyulang' => 'REOG', 'resolution' => 'RESOLVED_KEYPOINT_PUSAT']],
            'provenance' => ['apkuk_sync_runs' => ['runs' => 0]], 'source_quality' => [], 'data_through' => '2026-02-28',
        ];
        $built = (new SectionWeekDatasetBuilder)->build($source['events'], [['section_id' => 'S|REOG', 'section_key' => 'S', 'penyulang' => 'REOG']], '2026-02-28', $params);
        $base = $this->storage.'/app/private/ml-datasets';

        // Penulis lain memublikasikan versi yang sama tepat saat rename: hasil valid dipakai, tidak ditimpa.
        $racing = new AtomicDirectoryPublisher(function (string $from, string $to): array {
            File::copyDirectory($from, $to);

            return ['ok' => false, 'error' => 'Access is denied (code: 5)'];
        }, fn (int $ms) => null);
        $result = (new DatasetSnapshotWriter($racing))->write($base, $built, $source, $params, ['git_head' => null]);
        $this->assertFalse($result['created']);
        $this->assertSame([basename($result['dir'])], array_values(array_diff(scandir($base), ['.', '..'])));

        // Galat permanen: gagal tertutup, tanpa folder baru maupun folder sementara.
        File::deleteDirectory($result['dir']);
        $broken = new AtomicDirectoryPublisher(fn (string $from, string $to) => ['ok' => false, 'error' => 'No such file or directory (code: 2)'], fn (int $ms) => null);
        try {
            (new DatasetSnapshotWriter($broken))->write($base, $built, $source, $params, ['git_head' => null]);
            $this->fail('Harus gagal.');
        } catch (ArtifactPublicationException $e) {
            $this->assertSame(ArtifactPublicationException::PERMANENT, $e->reason);
        }
        $this->assertSame([], array_values(array_diff(scandir($base), ['.', '..'])));
    }

    private function addEvent(string $id, string $date, string $cause, string $keypoint, string $penyulang = 'REOG'): void
    {
        DB::table('gangguans')->insert([
            'id_gangguan' => $id, 'tanggal_kejadian' => $date, 'penyebab' => $cause, 'keypoint_pusat' => $keypoint,
            'penyulang' => $penyulang, 'sumber_data' => 'PLN_PUSAT', 'no_tiang' => null,
            'last_synced_at' => '2026-04-30 10:00:00', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function sectionRow(string $penyulang, string $section, string $posko, int $row): void
    {
        DB::table('section_pic_source_rows')->insert([
            'penyulang_raw' => $penyulang, 'pemutus_raw' => $section, 'posko_pic_raw' => $posko,
            'source_row_number' => $row, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    // --- Temuan A: dataset retrospektif, bukan point-in-time --------------------------------

    public function test_manifest_declares_retrospective_dataset_and_never_claims_point_in_time_validity(): void
    {
        $this->artisan('ml:dataset-snapshot')->assertSuccessful()->expectsOutputToContain('RETROSPECTIVE_RESEARCH');

        $dir = $this->artifactDir();
        $manifest = json_decode(file_get_contents($dir.'/manifest.json'), true);
        $quality = json_decode(file_get_contents($dir.'/quality_report.json'), true);

        $this->assertSame('RETROSPECTIVE_RESEARCH', $manifest['dataset_kind']);
        $this->assertFalse($manifest['point_in_time_valid']);
        $this->assertStringContainsString('bukan jaminan bebas kebocoran', $manifest['cut_off_definition']['features']);
        $this->assertFalse($quality['source_quality']['availability']['point_in_time_valid']);
        $this->assertSame(6, array_sum(array_intersect_key($quality['source_quality']['availability'], array_flip(['recorded_after_event_date', 'recorded_on_or_before_event_date', 'record_time_missing']))));
        $this->assertFalse($quality['source_quality']['coverage']['verified']);
        $codes = array_column($quality['training_readiness']['blockers'], 'code');
        foreach (['NO_POINT_IN_TIME_AVAILABILITY', 'COVERAGE_UNVERIFIED', 'ML0_NOT_APPROVED'] as $code) {
            $this->assertContains($code, $codes);
        }
        $this->assertFalse($quality['training_readiness']['training_ready']);
        $this->assertFalse(json_decode(file_get_contents($dir.'/evaluation_contract.json'), true)['random_split_allowed']);
    }

    // --- Temuan E: identitas kode dan rantai hash manifest -----------------------------------

    public function test_manifest_records_extractor_source_hashes_and_dirty_state_not_just_git_head(): void
    {
        $this->artisan('ml:dataset-snapshot')->assertSuccessful();
        $identity = json_decode(file_get_contents($this->artifactDir().'/manifest.json'), true)['code_identity'];

        $this->assertSame(CodeIdentity::SOURCE_FILES, array_keys($identity['extractor_source_files']));
        $this->assertSame(hash_file('sha256', base_path('app/Services/Ml/Dataset/SectionWeekDatasetBuilder.php')), $identity['extractor_source_files']['app/Services/Ml/Dataset/SectionWeekDatasetBuilder.php']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $identity['extractor_sources_sha256']);
        $this->assertTrue($identity['extractor_dirty'] === null || is_bool($identity['extractor_dirty']));
        $this->assertTrue($identity['git_head'] === null || preg_match('/^[0-9a-f]{40}$/', $identity['git_head']) === 1);
        $this->assertArrayNotHasKey('code_version', json_decode(file_get_contents($this->artifactDir().'/manifest.json'), true));
    }

    public function test_reuse_verifies_manifest_against_its_sidecar_and_recorded_hashes(): void
    {
        $this->artisan('ml:dataset-snapshot')->assertSuccessful();
        $dir = $this->artifactDir();
        $this->assertSame(hash_file('sha256', $dir.'/manifest.json').'  manifest.json', trim(file_get_contents($dir.'/manifest.sha256')));
        $original = file_get_contents($dir.'/manifest.json');

        // Manifest diubah (mis. hash berkas dipalsukan) → sidecar tidak cocok → ditolak.
        $tampered = json_decode($original, true);
        $tampered['files']['rows.csv']['sha256'] = str_repeat('0', 64);
        file_put_contents($dir.'/manifest.json', json_encode($tampered));
        $this->artisan('ml:dataset-snapshot')->assertFailed()->expectsOutputToContain('manifest.sha256');

        // Manifest dan sidecar sama-sama diganti secara konsisten → hash berkas tetap dicek ulang.
        file_put_contents($dir.'/manifest.sha256', hash_file('sha256', $dir.'/manifest.json')."  manifest.json\n");
        $this->artisan('ml:dataset-snapshot')->assertFailed()->expectsOutputToContain('rows.csv');

        // Sidecar hilang → ditolak.
        file_put_contents($dir.'/manifest.json', $original);
        unlink($dir.'/manifest.sha256');
        $this->artisan('ml:dataset-snapshot')->assertFailed()->expectsOutputToContain('tidak lengkap');
    }

    // --- Temuan F: guard lingkungan ketat ---------------------------------------------------

    public function test_extractor_refuses_gladi_demo_and_other_environments(): void
    {
        $this->assertNull(MlDatasetEnvironment::refusal());

        foreach (['gladi', 'demo', 'production', 'staging'] as $env) {
            $this->app['env'] = $env;
            $this->assertNotNull(MlDatasetEnvironment::refusal(), $env);
            $this->artisan('ml:dataset-snapshot --dry-run')->assertFailed()->expectsOutputToContain('Ditolak');
        }
        $this->app['env'] = 'testing';
    }

    public function test_extractor_refuses_local_env_when_connection_is_not_the_approved_main_database(): void
    {
        $this->app['env'] = 'local';
        try {
            // APP_ENV=local tetapi koneksi SQLite (bukan PostgreSQL utama) → ditolak.
            $this->assertStringContainsString('ulp_sribhawono_dev', (string) MlDatasetEnvironment::refusal());
        } finally {
            $this->app['env'] = 'testing';
        }
    }

    // --- Temuan G: kepemilikan Section kanonik ----------------------------------------------

    public function test_held_ambiguous_and_alias_sections_are_never_counted_as_valid(): void
    {
        $this->sectionRow('REOG', 'RECLOSER M', 'PUGUNG', 3);
        $this->sectionRow('REOG', 'RECLOSER M', 'SRIBHAWONO', 4);   // dua Posko PIC → POSKO_AMBIGU
        $this->sectionRow('REOG', 'RECLOSER N', 'POSKO ASING', 5);  // Posko tidak dikenal
        config(['section_aliases.aliases' => [
            ['penyulang' => 'REOG', 'alias' => 'RCL A', 'canonical' => 'RECLOSER A', 'status' => 'USULAN', 'provenance' => ['uji'], 'approval' => null],
        ]]);
        $this->addEvent('G-7', '2026-03-10', 'BINATANG', 'RECLOSER M');
        $this->addEvent('G-8', '2026-03-11', 'BINATANG', 'RECLOSER N');
        $this->addEvent('G-9', '2026-03-12', 'BINATANG', 'RCL A');

        $this->artisan('ml:dataset-snapshot')->assertSuccessful();
        $dir = $this->artifactDir();

        $events = array_column(array_slice(array_map('str_getcsv', file($dir.'/events.csv', FILE_IGNORE_NEW_LINES)), 1), null, 0);
        $this->assertSame('SECTION_REFERENCE_NOT_VERIFIED', $events['G-7'][5]);
        $this->assertSame('SECTION_REFERENCE_NOT_VERIFIED', $events['G-8'][5]);
        $this->assertSame('UNKNOWN_SECTION', $events['G-9'][5]);     // alias USULAN tidak dipakai
        foreach (['G-7', 'G-8', 'G-9'] as $id) {
            $this->assertSame('', $events[$id][4], $id);
        }

        $rows = array_slice(array_map('str_getcsv', file($dir.'/rows.csv', FILE_IGNORE_NEW_LINES)), 1);
        $this->assertSame(['RECLOSER A|REOG'], array_values(array_unique(array_column($rows, 0))));
        $quality = json_decode(file_get_contents($dir.'/quality_report.json'), true);
        $this->assertSame(['POSKO_AMBIGU' => 1, 'POSKO_TIDAK_DIKENAL' => 1], json_decode(file_get_contents($dir.'/manifest.json'), true)['source_provenance']['section_reference']['held_entries_by_reason']);

        // Kejadian tak terpetakan dicatat per penyulang (dipakai builder untuk AMBIGUOUS_UNRESOLVED).
        $this->assertSame(['REOG' => 4], $quality['summary']['unresolved_binatang_or_unlabeled_events_by_penyulang']);
    }
}
