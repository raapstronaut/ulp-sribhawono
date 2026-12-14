<?php

namespace App\Services\MasterData;

use App\Models\AuditLog;
use App\Models\SectionAliasDecision;
use App\Models\User;
use App\Services\Apkuk\ApkukSectionService;
use App\Services\Audit\AuditLogger;
use App\Support\DataIndependenceSchema;
use App\Support\PenyulangName;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * WP-07 C3 — keputusan eksplisit TL atas alias Section yang terdaftar di config/section_aliases.php.
 *
 * - Hanya alias yang terdaftar (tidak ada alias bebas / fuzzy). Rujukan dokumen wajib.
 * - Keputusan append-only; keputusan terakhir per (penyulang, alias, target) berlaku. REVOKED
 *   mengembalikan alias ke status config.
 * - Snapshot dampak (dari simulasi Kualitas Data) disimpan bersama keputusan.
 * - Keputusan hanya memengaruhi pemetaan kandidat BARU oleh generator. WO aktif tidak dipindah;
 *   kandidat APKUK tertahan tetap tertahan sampai generator berjalan dengan alias aktif.
 */
class SectionAliasDecisionService
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** @param array<string, mixed>|null $impact */
    public function decide(User $admin, string $penyulang, string $alias, string $canonical, string $decision, string $reference, ?string $note, ?array $impact): SectionAliasDecision
    {
        DataIndependenceSchema::assertAvailable();
        if (! in_array($decision, [SectionAliasDecision::APPROVED, SectionAliasDecision::REJECTED, SectionAliasDecision::REVOKED], true)) {
            throw ValidationException::withMessages(['decision' => 'Keputusan tidak dikenal.']);
        }
        $reference = trim($reference);
        if (mb_strlen($reference) < 3) {
            throw ValidationException::withMessages(['reference' => 'Rujukan keputusan (nomor dokumen/konfirmasi) wajib diisi.']);
        }
        $entry = self::configEntry($penyulang, $alias, $canonical)
            ?? throw ValidationException::withMessages(['alias' => 'Alias tidak terdaftar di config/section_aliases.php; alias baru harus diusulkan lewat config dengan bukti.']);
        $current = self::latest()[self::key($entry['penyulang'], $entry['alias'], $entry['canonical'])] ?? null;
        if ($decision === SectionAliasDecision::REVOKED && $current === null) {
            throw ValidationException::withMessages(['decision' => 'Belum ada keputusan yang dapat dicabut.']);
        }
        if ($current !== null && $current->decision === $decision) {
            throw ValidationException::withMessages(['decision' => 'Keputusan ini sudah berlaku.']);
        }

        return DB::transaction(function () use ($admin, $entry, $decision, $reference, $note, $impact, $current): SectionAliasDecision {
            $row = SectionAliasDecision::create([
                'penyulang' => $entry['penyulang'],
                'alias' => $entry['alias'],
                'canonical' => $entry['canonical'],
                'decision' => $decision,
                'reference' => $reference,
                'note' => filled($note) ? trim((string) $note) : null,
                'impact' => $impact,
                'decided_by_user_id' => $admin->getKey(),
            ]);
            $this->audit->record('section_alias', $row->getKey(), $entry['penyulang'].' · '.$entry['alias'].' → '.$entry['canonical'],
                $decision === SectionAliasDecision::APPROVED ? AuditLog::ACTION_APPROVED : ($decision === SectionAliasDecision::REJECTED ? AuditLog::ACTION_REJECTED : AuditLog::ACTION_REVOKED),
                ['decision' => $current?->decision], ['decision' => $decision, 'reference' => $reference, 'impact' => $impact], $admin, $note);

            return $row;
        });
    }

    /**
     * Keputusan terakhir per alias. Kunci: "PENYULANG|ALIAS_KEY|CANONICAL_KEY". Kosong bila skema belum ada.
     *
     * @return array<string, SectionAliasDecision>
     */
    public static function latest(): array
    {
        if (! DataIndependenceSchema::ready()) {
            return [];
        }
        $latest = [];
        foreach (SectionAliasDecision::query()->with('decidedBy:id,name')->orderBy('created_at')->orderBy('id')->get() as $row) {
            $latest[self::key($row->penyulang, $row->alias, $row->canonical)] = $row;
        }

        return $latest;
    }

    public static function key(string $penyulang, string $alias, string $canonical): string
    {
        return PenyulangName::canonical($penyulang).'|'.ApkukSectionService::normalize($alias).'|'.ApkukSectionService::normalize($canonical);
    }

    /** @return array{penyulang: string, alias: string, canonical: string}|null */
    private static function configEntry(string $penyulang, string $alias, string $canonical): ?array
    {
        $wanted = self::key($penyulang, $alias, $canonical);
        foreach ((array) config('section_aliases.aliases', []) as $raw) {
            if (self::key((string) ($raw['penyulang'] ?? ''), (string) ($raw['alias'] ?? ''), (string) ($raw['canonical'] ?? '')) === $wanted) {
                return ['penyulang' => PenyulangName::canonical((string) $raw['penyulang']), 'alias' => (string) $raw['alias'], 'canonical' => (string) $raw['canonical']];
            }
        }

        return null;
    }
}
