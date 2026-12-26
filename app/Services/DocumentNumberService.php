<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\Purchase;
use App\Models\ServiceInvoice;
use Illuminate\Support\Facades\DB;

class DocumentNumberService
{
    /**
     * Execute a callback while holding a MySQL session-level advisory lock.
     * Guarantees mutual exclusion across all concurrent PHP workers/users
     * regardless of Laravel's CACHE_DRIVER configuration.
     */
    public static function withLock(string $lockName, callable $callback, int $timeoutSeconds = 15)
    {
        $driver = DB::getDriverName();
        $acquired = false;

        if ($driver === 'mysql' || $driver === 'mariadb') {
            $dbName = DB::connection()->getDatabaseName() ?: 'app';
            $fullLockName = substr($dbName . '_' . $lockName, 0, 64);
            $res = DB::selectOne('SELECT GET_LOCK(?, ?) AS lck', [$fullLockName, $timeoutSeconds]);
            $acquired = (int) ($res->lck ?? 0) === 1;

            if (!$acquired) {
                throw new \RuntimeException("Could not acquire database lock [{$fullLockName}] within {$timeoutSeconds}s.");
            }

            try {
                return $callback();
            } finally {
                try {
                    DB::selectOne('SELECT RELEASE_LOCK(?) AS rel', [$fullLockName]);
                } catch (\Throwable $e) {
                    // Ignore release failure if connection dropped
                }
            }
        }

        return $callback();
    }

    /**
     * Generate the next unique regular Purchase No (PUR00001, PUR00002, ...).
     * Must be called inside withLock('purchase_no_lock', ...) for atomic safety.
     */
    public static function nextPurchaseNo(?string $preferred = null): string
    {
        $preferred = trim((string) $preferred);
        if (
            $preferred !== ''
            && preg_match('/^PUR\d+$/i', $preferred)
            && !Purchase::where('purchase_no', $preferred)->exists()
        ) {
            return $preferred;
        }

        $maxNum = (int) (DB::table('purchases')
            ->where('purchase_no', 'LIKE', 'PUR%')
            ->selectRaw("MAX(CAST(SUBSTRING(purchase_no, 4) AS UNSIGNED)) as max_num")
            ->value('max_num') ?? 0);

        $next = $maxNum + 1;
        $candidate = 'PUR' . str_pad((string) $next, 5, '0', STR_PAD_LEFT);

        while (Purchase::where('purchase_no', $candidate)->exists()) {
            $next++;
            $candidate = 'PUR' . str_pad((string) $next, 5, '0', STR_PAD_LEFT);
        }

        return $candidate;
    }

    /**
     * Generate the next unique Transfer Purchase No (TR-001, TR-002, ...).
     * Must be called inside withLock('purchase_no_lock', ...) for atomic safety.
     */
    public static function nextTransferPurchaseNo(): string
    {
        $maxNum = (int) (DB::table('purchases')
            ->where('purchase_no', 'LIKE', 'TR-%')
            ->selectRaw("MAX(CAST(SUBSTRING(purchase_no, 4) AS UNSIGNED)) as max_num")
            ->value('max_num') ?? 0);

        $next = $maxNum + 1;
        $candidate = 'TR-' . str_pad((string) $next, 3, '0', STR_PAD_LEFT);

        while (Purchase::where('purchase_no', $candidate)->exists()) {
            $next++;
            $candidate = 'TR-' . str_pad((string) $next, 3, '0', STR_PAD_LEFT);
        }

        return $candidate;
    }

    /**
     * Generate the next unique Invoice No (INV-0000001, INV-0000002, ...).
     * Must be called inside withLock('invoice_no_lock', ...) for atomic safety.
     */
    public static function nextInvoiceNo(?string $preferred = null): string
    {
        $preferred = trim((string) $preferred);
        if (
            $preferred !== ''
            && preg_match('/^INV-\d+$/i', $preferred)
            && !Invoice::where('invoice_no', $preferred)->exists()
        ) {
            return $preferred;
        }

        $maxNum = (int) (DB::table('invoices')
            ->where('invoice_no', 'LIKE', 'INV-%')
            ->selectRaw("MAX(CAST(SUBSTRING(invoice_no, 5) AS UNSIGNED)) as max_num")
            ->value('max_num') ?? 0);

        $next = $maxNum + 1;
        $candidate = 'INV-' . str_pad((string) $next, 7, '0', STR_PAD_LEFT);

        while (Invoice::where('invoice_no', $candidate)->exists()) {
            $next++;
            $candidate = 'INV-' . str_pad((string) $next, 7, '0', STR_PAD_LEFT);
        }

        return $candidate;
    }

    /**
     * Generate the next unique Service Invoice No (SINV-0000001, ...).
     */
    public static function nextServiceInvoiceNo(?int $branchId = null): string
    {
        $maxNum = (int) (DB::table('service_invoices')
            ->where('invoice_no', 'LIKE', 'SINV-%')
            ->when($branchId, fn($q) => $q->where('branch_id', $branchId))
            ->selectRaw("MAX(CAST(SUBSTRING(invoice_no, 6) AS UNSIGNED)) as max_num")
            ->value('max_num') ?? 0);

        $next = $maxNum + 1;
        $candidate = 'SINV-' . str_pad((string) $next, 7, '0', STR_PAD_LEFT);

        while (ServiceInvoice::where('invoice_no', $candidate)->exists()) {
            $next++;
            $candidate = 'SINV-' . str_pad((string) $next, 7, '0', STR_PAD_LEFT);
        }

        return $candidate;
    }
}
