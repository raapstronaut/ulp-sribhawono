<?php

namespace App\Console\Commands;

use App\Models\ReferenceCode;
use App\Models\User;
use App\Services\Admin\MasterDataService;
use App\Support\LocalOperationalDatabase;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Preview (default) / apply operational reference codes from config/reference_code_catalog.php.
 * Apply writes ONLY catalog entries named in --approve=CATEGORY:CODE, through MasterDataService
 * (same validation + audit log as Master Data). Existing codes are never changed.
 */
class ProvisionReferenceCodes extends Command
{
    protected $signature = 'reference-codes:provision
        {--approve=* : Kode yang disetujui PLN, format KATEGORI:KODE (boleh dipisah koma)}
        {--apply : Tulis kode yang disetujui (tanpa ini hanya pratinjau)}
        {--actor= : Username ADMIN aktif sebagai pelaku audit}';

    protected $description = 'Pratinjau/isi kode referensi operasional yang disetujui (idempoten, tidak mengubah kode yang sudah ada).';

    public function handle(MasterDataService $masterData): int
    {
        // Identitas database diperiksa sebelum query apa pun (konfigurasi, lalu laporan server).
        $this->table(['Identitas', 'Nilai'], collect(LocalOperationalDatabase::identity())->map(fn ($v, $k) => [$k, $v])->values()->all());
        if (($reason = LocalOperationalDatabase::verify()) !== null) {
            $this->error('Ditolak sebelum membaca data: '.$reason);

            return self::FAILURE;
        }
        $approved = collect($this->option('approve'))
            ->flatMap(fn ($value) => explode(',', (string) $value))
            ->map(fn ($value) => mb_strtoupper(trim($value)))->filter()->unique()->values();

        $catalog = collect((array) config('reference_code_catalog', []))
            ->flatMap(fn (array $entries, string $category) => collect($entries)->map(fn (array $entry) => $entry + ['category' => $category]));
        $unknown = $approved->reject(fn ($key) => $catalog->contains(fn ($e) => $key === $e['category'].':'.$e['code']));
        if ($unknown->isNotEmpty()) {
            $this->error('Tidak ada di katalog: '.$unknown->implode(', ').'. Tambahkan ke config/reference_code_catalog.php setelah disetujui PLN.');

            return self::FAILURE;
        }

        $existing = ReferenceCode::query()->get()->keyBy(fn (ReferenceCode $c) => $c->category.':'.$c->code);
        $rows = $catalog->map(function (array $e) use ($existing, $approved) {
            $key = $e['category'].':'.$e['code'];
            $current = $existing->get($key);
            $state = match (true) {
                $current === null => 'BARU',
                ! $current->is_active => 'ADA (nonaktif) — tidak diubah',
                $current->label !== $e['label'] || $current->role_scope !== $e['role_scope'] => 'ADA (berbeda) — tidak diubah',
                default => 'ADA (sama)',
            };

            return $e + ['key' => $key, 'state' => $state, 'approved' => $approved->contains($key)];
        });

        $this->table(['Kategori', 'Kode', 'Label', 'role_scope', 'Status katalog', 'Di database', 'Disetujui'], $rows->map(fn ($r) => [
            $r['category'], $r['code'], $r['label'], $r['role_scope'] ?? 'semua', $r['status'], $r['state'], $r['approved'] ? 'ya' : '-',
        ])->all());

        $toWrite = $rows->filter(fn ($r) => $r['approved'] && $r['state'] === 'BARU');
        $this->line(sprintf('Akan ditulis bila --apply: %d kode (disetujui dan belum ada). Tanpa --approve tidak ada yang ditulis.', $toWrite->count()));

        if (! $this->option('apply')) {
            $this->info('Mode pratinjau: tidak ada yang ditulis.');

            return self::SUCCESS;
        }
        if ($approved->isEmpty()) {
            $this->error('--apply membutuhkan --approve=KATEGORI:KODE yang disetujui PLN.');

            return self::FAILURE;
        }
        $actor = User::query()->where('username', (string) $this->option('actor'))->where('role', User::ROLE_ADMIN)->where('is_active', true)->first();
        if ($actor === null) {
            $this->error('--actor harus username ADMIN yang aktif.');

            return self::FAILURE;
        }

        if ($toWrite->isEmpty()) {
            $this->info('Tidak ada kode baru untuk ditulis; kode yang sudah ada tidak diubah.');

            return self::SUCCESS;
        }

        // Semua atau tidak sama sekali: satu kegagalan membatalkan seluruh penulisan.
        $current = null;
        try {
            DB::transaction(function () use ($toWrite, $masterData, $actor, &$current): void {
                foreach ($toWrite as $row) {
                    $current = $row['key'];
                    $masterData->saveReferenceCode($actor, null, [
                        'category' => $row['category'], 'code' => $row['code'], 'label' => $row['label'],
                        'role_scope' => $row['role_scope'], 'is_active' => true, 'sort_order' => 0,
                    ], 'Provisioning kode referensi disetujui ('.$row['status'].')');
                }
            });
        } catch (Throwable $e) {
            $detail = $e instanceof ValidationException ? collect($e->errors())->flatten()->implode(' ') : $e->getMessage();
            $this->error("GAGAL pada {$current}: {$detail}");
            $this->error('Seluruh penulisan dibatalkan (0 kode ditulis).');

            return self::FAILURE;
        }
        $this->info("Selesai: {$toWrite->count()} dari {$toWrite->count()} kode ditulis; kode yang sudah ada tidak diubah.");

        return self::SUCCESS;
    }
}
