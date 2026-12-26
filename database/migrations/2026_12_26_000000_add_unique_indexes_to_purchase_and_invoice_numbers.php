<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Deduplicate any existing duplicate or empty purchase_no rows before adding UNIQUE index
        if (Schema::hasTable('purchases') && Schema::hasColumn('purchases', 'purchase_no')) {
            $dupPurchaseNos = DB::table('purchases')
                ->select('purchase_no')
                ->whereNotNull('purchase_no')
                ->groupBy('purchase_no')
                ->havingRaw('COUNT(*) > 1')
                ->pluck('purchase_no');

            $maxPurNum = (int) (DB::table('purchases')
                ->where('purchase_no', 'LIKE', 'PUR%')
                ->selectRaw("MAX(CAST(SUBSTRING(purchase_no, 4) AS UNSIGNED)) as max_num")
                ->value('max_num') ?? 0);

            foreach ($dupPurchaseNos as $dupNo) {
                $rows = DB::table('purchases')
                    ->where('purchase_no', $dupNo)
                    ->orderBy('id', 'asc')
                    ->get(['id', 'purchase_no']);

                // Keep the first row's number, renumber subsequent duplicates
                foreach ($rows->slice(1) as $row) {
                    $maxPurNum++;
                    $newNo = 'PUR' . str_pad((string) $maxPurNum, 5, '0', STR_PAD_LEFT);
                    while (DB::table('purchases')->where('purchase_no', $newNo)->exists()) {
                        $maxPurNum++;
                        $newNo = 'PUR' . str_pad((string) $maxPurNum, 5, '0', STR_PAD_LEFT);
                    }
                    DB::table('purchases')->where('id', $row->id)->update(['purchase_no' => $newNo]);
                }
            }

            $emptyPurchases = DB::table('purchases')->where('purchase_no', '')->get(['id']);
            foreach ($emptyPurchases as $row) {
                $maxPurNum++;
                $newNo = 'PUR' . str_pad((string) $maxPurNum, 5, '0', STR_PAD_LEFT);
                while (DB::table('purchases')->where('purchase_no', $newNo)->exists()) {
                    $maxPurNum++;
                    $newNo = 'PUR' . str_pad((string) $maxPurNum, 5, '0', STR_PAD_LEFT);
                }
                DB::table('purchases')->where('id', $row->id)->update(['purchase_no' => $newNo]);
            }

            $purIdx = DB::select("SHOW INDEX FROM purchases WHERE Key_name = 'purchases_purchase_no_unique'");
            if (empty($purIdx)) {
                Schema::table('purchases', function (Blueprint $table) {
                    $table->unique('purchase_no', 'purchases_purchase_no_unique');
                });
            }
        }

        // 2. Deduplicate any existing duplicate or empty invoice_no rows before adding UNIQUE index
        if (Schema::hasTable('invoices') && Schema::hasColumn('invoices', 'invoice_no')) {
            $dupInvoiceNos = DB::table('invoices')
                ->select('invoice_no')
                ->whereNotNull('invoice_no')
                ->groupBy('invoice_no')
                ->havingRaw('COUNT(*) > 1')
                ->pluck('invoice_no');

            $maxInvNum = (int) (DB::table('invoices')
                ->where('invoice_no', 'LIKE', 'INV-%')
                ->selectRaw("MAX(CAST(SUBSTRING(invoice_no, 5) AS UNSIGNED)) as max_num")
                ->value('max_num') ?? 0);

            foreach ($dupInvoiceNos as $dupNo) {
                $rows = DB::table('invoices')
                    ->where('invoice_no', $dupNo)
                    ->orderBy('id', 'asc')
                    ->get(['id', 'invoice_no']);

                foreach ($rows->slice(1) as $row) {
                    $maxInvNum++;
                    $newNo = 'INV-' . str_pad((string) $maxInvNum, 7, '0', STR_PAD_LEFT);
                    while (DB::table('invoices')->where('invoice_no', $newNo)->exists()) {
                        $maxInvNum++;
                        $newNo = 'INV-' . str_pad((string) $maxInvNum, 7, '0', STR_PAD_LEFT);
                    }
                    DB::table('invoices')->where('id', $row->id)->update(['invoice_no' => $newNo]);
                }
            }

            $emptyInvoices = DB::table('invoices')->where('invoice_no', '')->get(['id']);
            foreach ($emptyInvoices as $row) {
                $maxInvNum++;
                $newNo = 'INV-' . str_pad((string) $maxInvNum, 7, '0', STR_PAD_LEFT);
                while (DB::table('invoices')->where('invoice_no', $newNo)->exists()) {
                    $maxInvNum++;
                    $newNo = 'INV-' . str_pad((string) $maxInvNum, 7, '0', STR_PAD_LEFT);
                }
                DB::table('invoices')->where('id', $row->id)->update(['invoice_no' => $newNo]);
            }

            $invIdx = DB::select("SHOW INDEX FROM invoices WHERE Key_name = 'invoices_invoice_no_unique'");
            if (empty($invIdx)) {
                Schema::table('invoices', function (Blueprint $table) {
                    $table->unique('invoice_no', 'invoices_invoice_no_unique');
                });
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('purchases')) {
            $purIdx = DB::select("SHOW INDEX FROM purchases WHERE Key_name = 'purchases_purchase_no_unique'");
            if (!empty($purIdx)) {
                Schema::table('purchases', function (Blueprint $table) {
                    $table->dropUnique('purchases_purchase_no_unique');
                });
            }
        }

        if (Schema::hasTable('invoices')) {
            $invIdx = DB::select("SHOW INDEX FROM invoices WHERE Key_name = 'invoices_invoice_no_unique'");
            if (!empty($invIdx)) {
                Schema::table('invoices', function (Blueprint $table) {
                    $table->dropUnique('invoices_invoice_no_unique');
                });
            }
        }
    }
};
