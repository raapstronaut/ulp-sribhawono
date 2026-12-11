<?php

namespace Tests\Feature\Support;

use App\Support\Filesystem\ArtifactPublicationException;
use App\Support\Filesystem\AtomicDirectoryPublisher;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Publikasi atomik bersama (capture PIT, backup, dataset ML) dengan folder sintetis. Galat OS
 * disimulasikan lewat seam rename; penyebab galat sementara tidak ditebak.
 */
class AtomicDirectoryPublisherTest extends TestCase
{
    private string $root;

    /** @var array<int, int> */
    private array $sleeps = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'adp-'.uniqid();
        File::ensureDirectoryExists($this->root.'/.tmp-a');
        file_put_contents($this->root.'/.tmp-a/isi.txt', 'artefak');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    /** @param  array<int, string|null>  $steps  null = rename nyata; string = galat OS */
    private function publisher(array $steps): AtomicDirectoryPublisher
    {
        return new AtomicDirectoryPublisher(function (string $from, string $to) use (&$steps): array {
            $step = array_shift($steps);
            if ($step === null) {
                return ['ok' => rename($from, $to), 'error' => null];
            }

            return ['ok' => false, 'error' => $step];
        }, function (int $ms): void {
            $this->sleeps[] = $ms;
        });
    }

    public function test_transient_windows_error_is_retried_with_bounded_backoff(): void
    {
        $attempts = $this->publisher(['rename('.$this->root.'/.tmp-a,'.$this->root.'/final): Access is denied (code: 5)', 'The process cannot access the file because it is being used by another process (code: 32)', null])
            ->publish($this->root.'/.tmp-a', $this->root.'/final', 'Artefak');

        $this->assertSame(3, $attempts);
        $this->assertSame([50, 100], $this->sleeps);
        $this->assertSame('artefak', file_get_contents($this->root.'/final/isi.txt'));
        $this->assertDirectoryDoesNotExist($this->root.'/.tmp-a');
    }

    public function test_exhausted_transient_error_fails_closed_without_absolute_paths(): void
    {
        $error = 'rename('.$this->root.'/.tmp-a,'.$this->root.'/final): Access is denied (code: 5)';
        try {
            $this->publisher(array_fill(0, 9, $error))->publish($this->root.'/.tmp-a', $this->root.'/final', 'Artefak');
            $this->fail('Harus gagal.');
        } catch (ArtifactPublicationException $e) {
            $this->assertSame(ArtifactPublicationException::TRANSIENT_EXHAUSTED, $e->reason);
            $this->assertSame(AtomicDirectoryPublisher::ATTEMPTS, $e->attempts);
            $this->assertStringContainsString('percobaan 5/5', $e->getMessage());
            $this->assertStringNotContainsString($this->root, $e->getMessage());
        }
        $this->assertSame([50, 100, 150, 200], $this->sleeps);
        $this->assertDirectoryDoesNotExist($this->root.'/final');
        $this->assertDirectoryExists($this->root.'/.tmp-a', 'Pembersihan folder sementara adalah tugas pemanggil.');
    }

    public function test_permanent_error_and_vanished_temporary_folder_are_not_retried(): void
    {
        foreach (['No such file or directory (code: 2)', 'Permission denied'] as $error) {
            try {
                $this->publisher([$error])->publish($this->root.'/.tmp-a', $this->root.'/final', 'Artefak');
                $this->fail('Harus gagal.');
            } catch (ArtifactPublicationException $e) {
                $this->assertSame([ArtifactPublicationException::PERMANENT, 1], [$e->reason, $e->attempts]);
            }
        }
        File::deleteDirectory($this->root.'/.tmp-a');
        try {
            $this->publisher(['Access is denied (code: 5)'])->publish($this->root.'/.tmp-a', $this->root.'/final', 'Artefak');
            $this->fail('Harus gagal.');
        } catch (ArtifactPublicationException $e) {
            $this->assertSame(ArtifactPublicationException::PERMANENT, $e->reason, 'Folder sementara hilang: tidak aman diulang.');
        }
        $this->assertSame([], $this->sleeps);
    }

    public function test_existing_or_concurrently_created_destination_is_never_overwritten(): void
    {
        File::ensureDirectoryExists($this->root.'/final');
        file_put_contents($this->root.'/final/valid.txt', 'artefak valid');
        try {
            $this->publisher([null])->publish($this->root.'/.tmp-a', $this->root.'/final', 'Artefak');
            $this->fail('Harus gagal.');
        } catch (ArtifactPublicationException $e) {
            $this->assertSame([ArtifactPublicationException::DESTINATION_EXISTS, 0], [$e->reason, $e->attempts]);
        }
        $this->assertSame('artefak valid', file_get_contents($this->root.'/final/valid.txt'));

        $racing = new AtomicDirectoryPublisher(function (string $from, string $to): array {
            File::ensureDirectoryExists($this->root.'/final2');

            return ['ok' => false, 'error' => 'Access is denied (code: 5)'];
        }, fn (int $ms) => null);
        try {
            $racing->publish($this->root.'/.tmp-a', $this->root.'/final2', 'Artefak');
            $this->fail('Harus gagal.');
        } catch (ArtifactPublicationException $e) {
            $this->assertSame(ArtifactPublicationException::DESTINATION_EXISTS, $e->reason);
            $this->assertStringContainsString('muncul saat rename', $e->getMessage());
        }
        $this->assertFileExists($this->root.'/.tmp-a/isi.txt');
    }

    public function test_real_rename_publishes_and_reports_one_attempt(): void
    {
        $this->assertSame(1, (new AtomicDirectoryPublisher)->publish($this->root.'/.tmp-a', $this->root.'/final', 'Artefak'));
        $this->assertFileExists($this->root.'/final/isi.txt');
    }
}
