<?php

namespace App\Console\Commands;

use App\Models\ReferenceCode;
use App\Models\User;
use App\Support\CredentialFile;
use App\Support\GladiEnvironment;
use App\Support\LocalOperationalDatabase;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Builds the isolated REHEARSAL (gladi bersih) environment inside schema "gladi_bersih" of the local
 * dev database: full migrations (vegetation-reference migration excluded), a copy of the real SPS and
 * master rows from schema public (read only), rehearsal accounts and the PROPOSED reference codes.
 * WOs, findings and reports created during the rehearsal live only in that schema; public is never
 * written. Run: php artisan gladi:prepare --env=gladi [--fresh]
 */
class PrepareGladiEnvironment extends Command
{
    /** Real SPS/master tables copied from public (column intersection, read only). */
    public const COPY_TABLES = [
        'penyulangs', 'poskos', 'posko_penyulang', 'posko_external_identifiers', 'field_teams', 'field_personnel',
        'keypoints', 'apkuks', 'apkuk_section_overrides', 'vegetasi_source_rows', 'section_pic_source_rows',
        'asset_source_rows', 'jtm_source_rows',
    ];

    private const EXCLUDED_MIGRATIONS = ['create_vegetation_reference_tables'];

    protected $signature = 'gladi:prepare
        {--fresh : Hapus lalu bangun ulang skema gladi_bersih (hanya skema itu)}
        {--admin=admin_gladi : Username Admin gladi}';

    protected $description = 'Siapkan lingkungan gladi bersih terisolasi (skema gladi_bersih) dari salinan data SPS aktual.';

    public function handle(): int
    {
        $schema = GladiEnvironment::SCHEMA;
        if (($reason = GladiEnvironment::refusal()) !== null) {
            $this->error('Ditolak: '.$reason.' Jalankan dengan --env=gladi dan .env.gladi yang benar.');

            return self::FAILURE;
        }
        $db = DB::connection();
        $exists = (int) $db->selectOne('select count(*) as n from information_schema.schemata where schema_name = ?', [$schema])->n > 0;
        if (($reason = LocalOperationalDatabase::serverRefusal($exists ? $schema : null)) !== null && $exists) {
            $this->error('Ditolak: '.$reason);

            return self::FAILURE;
        }
        $server = $db->selectOne("select current_database() as db, host(inet_server_addr()) as addr, current_setting('port') as port, current_setting('neon.tenant_id', true) as neon");
        if ($server->db !== LocalOperationalDatabase::DATABASE || filled($server->neon) || (string) $server->port !== LocalOperationalDatabase::PORT
            || ($server->addr !== null && ! in_array($server->addr, ['127.0.0.1', '::1'], true))) {
            $this->error('Ditolak: identitas server PostgreSQL tidak sesuai.');

            return self::FAILURE;
        }

        if ($exists) {
            $tables = (int) $db->selectOne('select count(*) as n from information_schema.tables where table_schema = ?', [$schema])->n;
            if ($tables > 0 && ! $this->option('fresh')) {
                $this->error("Skema {$schema} sudah berisi {$tables} tabel. Gunakan --fresh untuk membangun ulang (hanya skema gladi).");

                return self::FAILURE;
            }
            $db->statement('drop schema "'.GladiEnvironment::SCHEMA.'" cascade');
        }
        $db->statement('create schema "'.GladiEnvironment::SCHEMA.'"');
        DB::purge();
        $db = DB::connection();
        if (($reason = LocalOperationalDatabase::serverRefusal($schema)) !== null) {
            $this->error('Dibatalkan sebelum migrasi: '.$reason);

            return self::FAILURE;
        }

        $migrations = array_values(array_filter(glob(database_path('migrations/*.php')) ?: [], fn (string $file) => ! str_contains($file, self::EXCLUDED_MIGRATIONS[0])));
        $this->call('migrate', ['--path' => $migrations, '--realpath' => true, '--force' => true]);

        $copied = [];
        $present = array_values(array_filter(self::COPY_TABLES, fn (string $t) => (int) $db->selectOne("select count(*) as n from information_schema.tables where table_schema in (?, 'public') and table_name = ?", [$schema, $t])->n === 2));
        $db->statement('truncate '.implode(', ', array_map(fn (string $t) => "\"{$schema}\".\"{$t}\"", $present)).' cascade');
        foreach ($present as $table) {
            $columns = collect($db->select('select a.column_name from information_schema.columns a join information_schema.columns b on b.table_name = a.table_name and b.column_name = a.column_name and b.table_schema = ? where a.table_schema = ? and a.table_name = ? order by a.ordinal_position', ['public', $schema, $table]))
                ->pluck('column_name')->map(fn (string $c) => '"'.$c.'"')->implode(', ');
            $copied[$table] = $db->affectingStatement("insert into \"{$schema}\".\"{$table}\" ({$columns}) select {$columns} from public.\"{$table}\"");
            $sequence = $db->selectOne("select pg_get_serial_sequence(format('%I.%I', table_schema, table_name), column_name) as s from information_schema.columns where table_schema = ? and table_name = ? and column_name = 'id'", [$schema, $table])?->s;
            if ($sequence !== null) {
                $db->statement("select setval('{$sequence}', coalesce((select max(id) from \"{$schema}\".\"{$table}\"), 0) + 1, false)");
            }
        }
        $this->table(['Tabel disalin dari public (baca-saja)', 'Baris'], collect($copied)->map(fn ($n, $t) => [$t, $n])->values()->all());

        // Kode USULAN dipakai hanya di gladi agar alur dapat diperagakan; bukan persetujuan PLN.
        $codes = 0;
        foreach ((array) config('reference_code_catalog') as $category => $entries) {
            foreach ($entries as $entry) {
                ReferenceCode::query()->create(['category' => $category, 'code' => $entry['code'], 'label' => $entry['label'], 'role_scope' => $entry['role_scope'], 'is_active' => true]);
                $codes++;
            }
        }

        $username = (string) $this->option('admin');
        $password = ProvisionFieldAccounts::temporaryPassword();
        $dir = (string) config('provisioning.credentials_dir').DIRECTORY_SEPARATOR.'gladi';
        try {
            $file = CredentialFile::write($dir, 'gladi-admin', ['username,temporary_password', "{$username},{$password}"]);
        } catch (Throwable $e) {
            $this->error('Gagal menulis berkas kredensial Admin gladi: '.$e->getMessage());

            return self::FAILURE;
        }
        $admin = new User(['name' => 'ADMIN GLADI', 'username' => $username, 'email' => "{$username}@gladi.invalid", 'password' => $password]);
        $admin->forceFill(['role' => User::ROLE_ADMIN, 'is_active' => true])->save();

        config(['provisioning.credentials_dir' => $dir]);
        $status = $this->call('field-accounts:provision', ['--apply' => true, '--actor' => $username, '--email-domain' => 'gladi.invalid']);
        if ($status !== self::SUCCESS) {
            $this->error('Akun tim gladi gagal dibuat; jalankan ulang dengan --fresh.');

            return self::FAILURE;
        }

        $disk = (string) config('filesystems.media_disk');
        if ($disk === 'gladi') {
            File::cleanDirectory(Storage::disk('gladi')->path(''));
        }

        $this->info("Gladi siap di skema {$schema}: {$codes} kode USULAN (khusus gladi), Admin {$username}, akun tim per tim aktif.");
        $this->line("Kredensial Admin gladi: {$file}");
        $this->line("Kredensial tim gladi: {$dir}");
        $this->line('Schema public tidak ditulis. Hapus seluruh gladi: php artisan gladi:prepare --env=gladi --fresh (bangun ulang) atau DROP SCHEMA gladi_bersih CASCADE.');

        return self::SUCCESS;
    }
}
