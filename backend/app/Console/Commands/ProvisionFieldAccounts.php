<?php

namespace App\Console\Commands;

use App\Models\FieldTeam;
use App\Models\User;
use App\Services\Admin\UserAccountService;
use App\Support\CredentialFile;
use App\Support\LocalOperationalDatabase;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Preview (default) / create ONE team account for every active POSKO/ROW/HARSUS/INSPEKSI team that
 * has no active account with the matching role. Reuses existing FieldTeam rows (never creates teams
 * or personnel) and UserAccountService::create (role/team validation + audit log). Existing users are
 * never modified. All-or-nothing: one failure rolls back every account. Temporary passwords are
 * written only to an owner-only, git-ignored credential file (CredentialFile), never printed.
 */
class ProvisionFieldAccounts extends Command
{
    public const ROLES = [User::ROLE_POSKO, User::ROLE_ROW, User::ROLE_HARSUS, User::ROLE_INSPEKSI];

    protected $signature = 'field-accounts:provision
        {--apply : Buat akun (tanpa ini hanya pratinjau)}
        {--actor= : Username ADMIN aktif sebagai pelaku audit}
        {--team=* : Batasi ke kode tim tertentu}
        {--email-domain=ulp-sribhawono.invalid : Domain email akun (email wajib unik)}';

    protected $description = 'Pratinjau/buat akun login tim lapangan untuk tim existing yang belum punya akun.';

    public function handle(UserAccountService $accounts): int
    {
        // Identitas database diperiksa sebelum query apa pun (konfigurasi, lalu laporan server).
        $this->table(['Identitas', 'Nilai'], collect(LocalOperationalDatabase::identity())->map(fn ($v, $k) => [$k, $v])->values()->all());
        if (($reason = LocalOperationalDatabase::verify()) !== null) {
            $this->error('Ditolak sebelum membaca data: '.$reason);

            return self::FAILURE;
        }
        $plan = $this->plan();

        $this->table(['Tim', 'Role', 'Nama akun', 'Username', 'Email', 'Status'], collect($plan)->map(fn ($p) => [
            $p['team']->code, $p['team']->role, $p['name'], $p['username'] ?? '-', $p['email'] ?? '-', $p['status'],
        ])->all());
        $todo = collect($plan)->where('status', 'AKAN DIBUAT')->values();
        $this->line("Akun yang akan dibuat bila --apply: {$todo->count()}. Akun existing tidak diubah. Password sementara tidak ditampilkan.");

        if (! $this->option('apply')) {
            $this->info('Mode pratinjau: tidak ada yang ditulis.');

            return self::SUCCESS;
        }
        $actor = User::query()->where('username', (string) $this->option('actor'))->where('role', User::ROLE_ADMIN)->where('is_active', true)->first();
        if ($actor === null) {
            $this->error('--actor harus username ADMIN yang aktif.');

            return self::FAILURE;
        }
        if ($todo->isEmpty()) {
            $this->info('Tidak ada akun yang perlu dibuat.');

            return self::SUCCESS;
        }

        // Password dibuat dan berkas kredensial (akses hanya akun OS ini) ditulis lebih dulu: bila
        // berkas gagal, database tidak disentuh; bila satu akun gagal, SEMUA dibatalkan dan berkas dihapus.
        $items = $todo->map(fn (array $item) => $item + ['password' => self::temporaryPassword()]);
        try {
            $file = CredentialFile::write((string) config('provisioning.credentials_dir'), 'field-accounts', array_merge(
                ['team_code,role,username,temporary_password'],
                $items->map(fn (array $i) => implode(',', [$i['team']->code, $i['team']->role, $i['username'], $i['password']]))->all(),
            ));
        } catch (Throwable $e) {
            $this->error('Dibatalkan, tidak ada akun dibuat: '.$e->getMessage());

            return self::FAILURE;
        }

        $current = null;
        try {
            DB::transaction(function () use ($items, $accounts, $actor, &$current): void {
                foreach ($items as $item) {
                    $current = $item['team']->code;
                    $accounts->create($actor, [
                        'name' => $item['name'], 'username' => $item['username'], 'email' => $item['email'],
                        'role' => $item['team']->role, 'field_team_id' => $item['team']->id, 'password' => $item['password'], 'is_active' => true,
                    ]);
                }
            });
        } catch (Throwable $e) {
            @unlink($file);
            $detail = $e instanceof ValidationException ? collect($e->errors())->flatten()->implode(' ') : $e->getMessage();
            $this->error("GAGAL pada tim {$current}: {$detail}");
            $this->error('Seluruh pembuatan akun dibatalkan (0 akun dibuat); berkas kredensial dihapus.');

            return self::FAILURE;
        }

        $this->info("Selesai: {$items->count()} dari {$items->count()} akun dibuat.");
        $this->line("Password sementara: {$file}");
        $this->line('Berkas hanya dapat dibaca akun Windows ini dan di-ignore Git. Bagikan lewat jalur privat, lalu hapus; minta Admin reset password setelah serah terima.');

        return self::SUCCESS;
    }

    /** @return array<int, array{team: FieldTeam, name: string, username: ?string, email: ?string, status: string}> */
    private function plan(): array
    {
        $only = collect($this->option('team'))->map(fn ($c) => mb_strtoupper(trim((string) $c)))->filter();
        $teams = FieldTeam::query()->where('is_active', true)->whereIn('role', self::ROLES)
            ->when($only->isNotEmpty(), fn ($q) => $q->whereIn('code', $only->all()))
            ->withCount(['users as matching_account_count' => fn ($q) => $q->where('is_active', true)->whereColumn('users.role', 'field_teams.role')])
            ->orderBy('role')->orderBy('code')->get();
        $takenUsernames = User::query()->pluck('username')->map(fn ($u) => mb_strtolower((string) $u))->flip();
        $takenEmails = User::query()->pluck('email')->map(fn ($e) => mb_strtolower((string) $e))->flip();
        $domain = ltrim((string) $this->option('email-domain'), '@');

        $plan = [];
        foreach ($teams as $team) {
            if ($team->matching_account_count > 0) {
                $plan[] = ['team' => $team, 'name' => $team->name, 'username' => null, 'email' => null, 'status' => 'SUDAH ADA AKUN — dilewati'];

                continue;
            }
            $base = Str::limit(preg_replace('/[^a-z0-9_]+/', '_', mb_strtolower($team->code)), 46, '');
            $username = $base;
            for ($i = 2; $takenUsernames->has($username) || $takenEmails->has("{$username}@{$domain}"); $i++) {
                $username = "{$base}_{$i}";
            }
            $takenUsernames[$username] = true;
            $takenEmails["{$username}@{$domain}"] = true;
            $plan[] = ['team' => $team, 'name' => $team->name, 'username' => $username, 'email' => "{$username}@{$domain}", 'status' => 'AKAN DIBUAT'];
        }

        return $plan;
    }

    /** 16 chars, always letters + digits (meets the Admin password rule), cryptographically random. */
    public static function temporaryPassword(): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
        do {
            $value = '';
            for ($i = 0; $i < 16; $i++) {
                $value .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
        } while (! preg_match('/[A-Za-z]/', $value) || ! preg_match('/\d/', $value));

        return $value;
    }
}
