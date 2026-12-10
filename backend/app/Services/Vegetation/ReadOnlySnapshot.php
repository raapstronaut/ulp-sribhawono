<?php

namespace App\Services\Vegetation;

use Illuminate\Database\Connection;
use RuntimeException;

/**
 * Runs a batch read inside one consistent, never-committed snapshot.
 *
 * - No open transaction: BEGIN, then (PostgreSQL) REPEATABLE READ + READ ONLY as
 *   the first statement, always rolled back, also when the setup itself fails.
 * - Open transaction (e.g. RowPlanningReadOnlyPreview): on PostgreSQL it must
 *   already be READ ONLY with REPEATABLE READ/SERIALIZABLE, otherwise refused.
 *   The work then runs in a savepoint that is always rolled back; the caller
 *   still owns the outer transaction.
 * - SQLite: one transaction already reads a single consistent snapshot.
 */
final class ReadOnlySnapshot
{
    /**
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    public static function run(Connection $db, callable $work): mixed
    {
        $pgsql = $db->getDriverName() === 'pgsql';

        if ($db->transactionLevel() === 0) {
            $db->beginTransaction();
            try {
                if ($pgsql) {
                    $db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
                }

                return $work();
            } finally {
                $db->rollBack();
            }
        }

        if ($pgsql) {
            $state = $db->selectOne("SELECT current_setting('transaction_read_only') AS read_only,
                current_setting('transaction_isolation') AS isolation");
            if ($state === null || $state->read_only !== 'on'
                || ! in_array($state->isolation, ['repeatable read', 'serializable'], true)) {
                throw new RuntimeException('Preview read-only ditolak: transaksi PostgreSQL berjalan tidak READ ONLY dengan snapshot konsisten.');
            }
        }

        // Savepoint inside the caller's transaction: anything done by $work is undone
        // even on drivers that cannot enforce READ ONLY (SQLite tests).
        $db->beginTransaction();
        try {
            return $work();
        } finally {
            $db->rollBack();
        }
    }
}
