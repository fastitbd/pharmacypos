<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use App\Models\BranchProduct;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\ReturnItem;
use App\Models\ReturnPurchase;
use App\Models\BankTransaction;
use App\Models\Customer;
use App\Models\ReturnTbl;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Barryvdh\DomPDF\Facade\Pdf;

class DashboardController extends Controller
{
    public function index(Request $request)
    {
        $authUser = auth()->user();
        $userBranchId = $authUser->branch_id;
        $filterBranchId = session('branch_filter_id', null);
        $targetBranchId = ($userBranchId == 1) ? $filterBranchId : $userBranchId;
        $noFakeSale = !$authUser || (float) ($authUser->fake_sale_percentage ?? 0) <= 0;
        $today = date('Y-m-d');

        // 1. Purchase totals (single query)
        $purTotals = DB::table('purchases')
            ->when($targetBranchId, fn($q) => $q->where('branch_id', $targetBranchId))
            ->selectRaw('COALESCE(SUM(total_due), 0) as total_due, COALESCE(SUM(total_amount), 0) as total_amount')
            ->first();
        $data['total_pur_due'] = (float) ($purTotals->total_due ?? 0);
        $total_pur = (float) ($purTotals->total_amount ?? 0);

        // 2. Product & Customer counts
        $data['total_product'] = $targetBranchId
            ? BranchProduct::where('branch_id', $targetBranchId)->count()
            : Product::count();
        $data['total_customer'] = $targetBranchId
            ? Customer::where('branch_id', $targetBranchId)->count()
            : Customer::count();

        // 3. ReturnTbl totals (single query instead of 3)
        $retTblTotals = DB::table('return_tbls')
            ->when($targetBranchId, fn($q) => $q->where('branch_id', $targetBranchId))
            ->selectRaw('COALESCE(SUM(total_return), 0) as total_return, COALESCE(SUM(discount_amount), 0) as discount_amount')
            ->first();
        $data['total_return_amount'] = (float) ($retTblTotals->total_return ?? 0);
        $returnDis = (float) ($retTblTotals->discount_amount ?? 0);
        $returnAmu = $data['total_return_amount'];

        // 4. ReturnItem totals (single query instead of 2)
        $retItemTotals = DB::table('return_items')
            ->when($targetBranchId, fn($q) => $q->where('branch_id', $targetBranchId))
            ->selectRaw('COALESCE(SUM(subtotal), 0) as subtotal, COALESCE(SUM(pur_subtotal), 0) as pur_subtotal')
            ->first();
        $returnSale = (float) ($retItemTotals->subtotal ?? 0);
        $returnPur = (float) ($retItemTotals->pur_subtotal ?? 0);

        // 5. Invoice & InvoiceItem totals (consolidated when fake_sale_percentage <= 0)
        if ($noFakeSale) {
            $invTotals = DB::table('invoices')
                ->when($targetBranchId, fn($q) => $q->where('branch_id', $targetBranchId))
                ->selectRaw('
                    COUNT(*) as total_count,
                    COALESCE(SUM(total_due), 0) as total_due,
                    COALESCE(SUM(total_amount), 0) as total_amount,
                    COALESCE(SUM(discount_amount), 0) as discount_amount,
                    COALESCE(SUM(CASE WHEN date = ? THEN total_due ELSE 0 END), 0) as today_due
                ', [$today])
                ->first();
            $data['total_sale_due'] = (float) ($invTotals->total_due ?? 0);
            $total_inv = (float) ($invTotals->total_amount ?? 0);
            $data['inv_due'] = (float) ($invTotals->today_due ?? 0);
            $discount = (float) ($invTotals->discount_amount ?? 0);
            $data['total_invoice_count'] = (int) ($invTotals->total_count ?? 0);

            $invItemTotals = DB::table('invoice_items')
                ->when($targetBranchId, fn($q) => $q->where('branch_id', $targetBranchId))
                ->selectRaw('COALESCE(SUM(inv_subtotal), 0) as inv_subtotal, COALESCE(SUM(pur_subtotal), 0) as pur_subtotal')
                ->first();
            $saleCost = (float) ($invItemTotals->inv_subtotal ?? 0);
            $purchaseCost = (float) ($invItemTotals->pur_subtotal ?? 0);
        } else {
            $invBase = Invoice::when($targetBranchId, fn($q) => $q->where('branch_id', $targetBranchId));
            $invItemBase = InvoiceItem::when($targetBranchId, fn($q) => $q->where('branch_id', $targetBranchId));
            $data['total_sale_due'] = Invoice::getFakeSum((clone $invBase), 'total_due');
            $total_inv = Invoice::getFakeSum((clone $invBase), 'total_amount');
            $data['inv_due'] = Invoice::getFakeSum((clone $invBase)->where('date', $today), 'total_due');
            $discount = Invoice::getFakeSum((clone $invBase), 'discount_amount');
            $data['total_invoice_count'] = (clone $invBase)->count();
            $saleCost = InvoiceItem::getFakeSum((clone $invItemBase), 'inv_subtotal');
            $purchaseCost = InvoiceItem::getFakeSum((clone $invItemBase), 'pur_subtotal');
        }

        $data['total_pur_amount'] = $total_pur;
        $data['total_sale'] = $total_inv;

        $dis = $discount - $returnDis;
        $netSale = $saleCost - $returnSale;
        $netPur = $purchaseCost - $returnPur;
        $totalProfit = $netSale - $netPur;
        $profit = $totalProfit - $dis;
        $sale_amu = $total_inv - $profit;
        $branchIdForStock = $targetBranchId;

        $avail_stock = 0;
        $avail_stock_sale = 0;

        // 6. Stock Valuation (single SQL aggregate query when noFakeSale instead of N+1 product loop)
        if ($noFakeSale) {
            $stockVal = DB::table('purchase_items as pi')
                ->join('products as p', 'p.id', '=', 'pi.product_id')
                ->leftJoin('units as u', 'u.id', '=', 'p.unit_id')
                ->where('p.is_service', 0)
                ->where('pi.stock_qty', '>', 0)
                ->when($branchIdForStock, fn($q) => $q->where('pi.branch_id', $branchIdForStock))
                ->selectRaw('
                    COALESCE(SUM(pi.stock_qty * pi.rate), 0) as purchase_val,
                    COALESCE(SUM(pi.stock_qty * (COALESCE(p.selling_price, 0) / CASE WHEN COALESCE(u.related_value, 1) > 0 THEN COALESCE(u.related_value, 1) ELSE 1 END)), 0) as sale_val
                ')
                ->first();
            $avail_stock = (float) ($stockVal->purchase_val ?? 0);
            $avail_stock_sale = (float) ($stockVal->sale_val ?? 0);
        } else {
            $purchasedProductQuery = \App\Models\PurchaseItem::query();
            if ($branchIdForStock) {
                $purchasedProductQuery->where('branch_id', $branchIdForStock);
            }
            $stockProductIds = $purchasedProductQuery->where('stock_qty', '>', 0)
                ->distinct()
                ->pluck('product_id')
                ->filter()
                ->unique();

            if ($stockProductIds->isNotEmpty()) {
                $stockProducts = Product::whereIn('id', $stockProductIds)
                    ->where('is_service', 0)
                    ->with('unit')
                    ->get();

                foreach ($stockProducts as $product) {
                    $fakeStockQty = product_fake_stock_val($product, $branchIdForStock);
                    if ($fakeStockQty <= 0) continue;

                    $factor = ($product->unit && $product->unit->related_value) ? (float)$product->unit->related_value : 1;
                    if ($factor <= 0) $factor = 1;

                    $unitCost = product_purchase_unit_cost($product, $branchIdForStock);
                    $sellingPriceUnit = ((float) $product->selling_price) / $factor;

                    $avail_stock += $fakeStockQty * $unitCost;
                    $avail_stock_sale += $fakeStockQty * $sellingPriceUnit;
                }
            }
        }

        // When no sales have occurred yet, sync stock purchase valuation to total purchase amount
        if (($total_inv ?? 0) <= 0 && ($total_pur ?? 0) > 0) {
            $avail_stock = $total_pur;
        }

        $data['totalPrice'] = $avail_stock;
        $data['available_stock_sale_val'] = $avail_stock_sale;
        $items = $this->getDashboardData('Today');
        $branch_id = session('branch_id');

        return view('backend.pages.dashboard.index', $data, ['data' => $items, 'filter' => 'Today']);
    }

    public function filterData(Request $request)
    {
        $filter = $request->input('filter');
        $data = $this->getDashboardData($filter);

        return response()->json($data);
    }

    // ReturnItem মডেলে
public static function getRealSum($query, $column)
{
    $items = $query->get();
    $realItems = $items->filter(function($item) {
        return $item->invoice && !$item->invoice->is_fake; // যদি is_fake ফিল্ড থাকে
        // অথবা ইনভয়েস মডেলের filterRealInvoices ব্যবহার করতে চাইলে:
        // return Invoice::filterRealInvoices(collect([$item->invoice]))->isNotEmpty();
    });
    return $realItems->sum($column);
}

    private function getDashboardData($filter)
    {
        switch ($filter) {
            case 'Today':
            case 'today':
                $sdate = Carbon::today()->toDateString();
                $edate = Carbon::today()->toDateString();
                break;
            case 'Yesterday':
            case 'yesterday':
                $sdate = Carbon::yesterday()->toDateString();
                $edate = Carbon::yesterday()->toDateString();
                break;
            case 'This-week':
            case 'This Week':
            case 'this-week':
                $sdate = Carbon::now()->startOfWeek()->toDateString();
                $edate = Carbon::now()->endOfWeek()->toDateString();
                break;
            case 'This-month':
            case 'This Month':
            case 'this-month':
                $sdate = Carbon::now()->startOfMonth()->toDateString();
                $edate = Carbon::now()->endOfMonth()->toDateString();
                break;
            case 'This-year':
            case 'This Year':
            case 'this-year':
                $sdate = Carbon::now()->startOfYear()->toDateString();
                $edate = Carbon::now()->endOfYear()->toDateString();
                break;
            default:
                $sdate = Carbon::today()->toDateString();
                $edate = Carbon::today()->toDateString();
                break;
        }

        $dateRange = [$sdate, $edate];
        $authUser = auth()->user();
        $userBranchId = $authUser->branch_id;
        $filterBranchId = session('branch_filter_id', null);
        $targetBranchId = ($userBranchId == 1) ? $filterBranchId : $userBranchId;
        $noFakeSale = !$authUser || (float) ($authUser->fake_sale_percentage ?? 0) <= 0;

        if ($noFakeSale) {
            $invItemRange = DB::table('invoice_items')
                ->whereBetween('date', $dateRange)
                ->when($targetBranchId, fn($q) => $q->where('branch_id', $targetBranchId))
                ->selectRaw('COALESCE(SUM(inv_subtotal), 0) as inv_subtotal, COALESCE(SUM(pur_subtotal), 0) as pur_subtotal')
                ->first();
            $grossSale = (float) ($invItemRange->inv_subtotal ?? 0);
            $purchaseCost = (float) ($invItemRange->pur_subtotal ?? 0);
        } else {
            $baseInvItems = InvoiceItem::whereBetween('date', $dateRange)
                ->when($targetBranchId, fn($q) => $q->where('branch_id', $targetBranchId));
            $grossSale = InvoiceItem::getFakeSum((clone $baseInvItems), 'inv_subtotal');
            $purchaseCost = InvoiceItem::getFakeSum((clone $baseInvItems), 'pur_subtotal');
        }

        $retItemRange = DB::table('return_items')
            ->whereBetween('date', $dateRange)
            ->when($targetBranchId, fn($q) => $q->where('branch_id', $targetBranchId))
            ->selectRaw('COALESCE(SUM(subtotal), 0) as subtotal, COALESCE(SUM(pur_subtotal), 0) as pur_subtotal')
            ->first();
        $returnSale = (float) ($retItemRange->subtotal ?? 0);
        $returnPur = (float) ($retItemRange->pur_subtotal ?? 0);

        $discount = $this->getAttributableDiscount($dateRange, $targetBranchId);
        $returnDis = (float) DB::table('return_tbls')
            ->whereBetween('date', $dateRange)
            ->when($targetBranchId, fn($q) => $q->where('branch_id', $targetBranchId))
            ->sum('discount_amount');

        $total_sale_today = max(0, $grossSale - $returnSale - $discount);
        $totalpurchase = (float) DB::table('purchases')
            ->whereBetween('date', $dateRange)
            ->when($targetBranchId, fn($q) => $q->where('branch_id', $targetBranchId))
            ->sum('total_amount');
        $totalExpense = (float) DB::table('expenses')
            ->whereBetween('date', $dateRange)
            ->when($targetBranchId, fn($q) => $q->where('branch_id', $targetBranchId))
            ->sum('amount');

        $netSale = $grossSale - $returnSale;
        $netPur = $purchaseCost - $returnPur;
        $profit = ($netSale - $netPur) - ($discount - $returnDis);

        return [
            'sale'       => $total_sale_today,
            'purchase'   => $totalpurchase,
            'expense'    => $totalExpense,
            'profit'     => $profit,
        ];
    }

    private function calculateProfit($dateRange)
    {
        $authUser = auth()->user();
        $userBranchId = $authUser->branch_id;
        $filterBranchId = session('branch_filter_id', null);
        $targetBranchId = ($userBranchId == 1) ? $filterBranchId : $userBranchId;
        $noFakeSale = !$authUser || (float) ($authUser->fake_sale_percentage ?? 0) <= 0;

        if ($noFakeSale) {
            $invItemRange = DB::table('invoice_items')
                ->whereBetween('date', $dateRange)
                ->when($targetBranchId, fn($q) => $q->where('branch_id', $targetBranchId))
                ->selectRaw('COALESCE(SUM(inv_subtotal), 0) as inv_subtotal, COALESCE(SUM(pur_subtotal), 0) as pur_subtotal')
                ->first();
            $saleCost = (float) ($invItemRange->inv_subtotal ?? 0);
            $purchaseCost = (float) ($invItemRange->pur_subtotal ?? 0);
        } else {
            $baseInvItems = InvoiceItem::whereBetween('date', $dateRange)
                ->when($targetBranchId, fn($q) => $q->where('branch_id', $targetBranchId));
            $saleCost = InvoiceItem::getFakeSum((clone $baseInvItems), 'inv_subtotal');
            $purchaseCost = InvoiceItem::getFakeSum((clone $baseInvItems), 'pur_subtotal');
        }

        $retItemRange = DB::table('return_items')
            ->whereBetween('date', $dateRange)
            ->when($targetBranchId, fn($q) => $q->where('branch_id', $targetBranchId))
            ->selectRaw('COALESCE(SUM(subtotal), 0) as subtotal, COALESCE(SUM(pur_subtotal), 0) as pur_subtotal')
            ->first();
        $returnSale = (float) ($retItemRange->subtotal ?? 0);
        $returnPur = (float) ($retItemRange->pur_subtotal ?? 0);
        $discount = $this->getAttributableDiscount($dateRange, $targetBranchId);
        $returnDis = (float) DB::table('return_tbls')
            ->whereBetween('date', $dateRange)
            ->when($targetBranchId, fn($q) => $q->where('branch_id', $targetBranchId))
            ->sum('discount_amount');

        $netSale = $saleCost - $returnSale;
        $netPur = $purchaseCost - $returnPur;
        $dis = $discount - $returnDis;
        $totalProfit = $netSale - $netPur;
        $profit = $totalProfit - $dis;
        return $profit;
    }

    private function getAttributableDiscount($dateRange, $branchId = null, $userId = null)
    {
        $rows = DB::table('invoice_items as ii')
            ->join('invoices as i', 'i.id', '=', 'ii.invoice_id')
            ->whereBetween('ii.date', $dateRange)
            ->when($branchId, fn($q) => $q->where('ii.branch_id', $branchId))
            ->when($userId, fn($q) => $q->where('i.created_by', $userId))
            ->where('i.discount_amount', '>', 0)
            ->groupBy('i.id', 'i.discount_amount')
            ->selectRaw('
                i.id,
                i.discount_amount,
                SUM(ii.inv_subtotal) as in_range_sub,
                (SELECT COALESCE(SUM(ii2.inv_subtotal), 0) FROM invoice_items ii2 WHERE ii2.invoice_id = i.id) as all_sub
            ')
            ->get();

        $totalAttributable = 0;
        foreach ($rows as $row) {
            $discAmount = (float) $row->discount_amount;
            $inRangeSub = (float) $row->in_range_sub;
            $allSub = (float) $row->all_sub;

            if ($allSub > 0 && $inRangeSub < $allSub) {
                $totalAttributable += round($discAmount * ($inRangeSub / $allSub), 2);
            } else {
                $totalAttributable += $discAmount;
            }
        }
        return (float) $totalAttributable;
    }



    public function downloadPDF(Request $request)
    {
        $note = $request->input('note');

        $pdf = Pdf::loadView('pdf.note', compact('note'));
        return $pdf->download('note.pdf');
    }

    /**
     * Product sales and profit summary data for date filter
     */
    public function productSalesSummary(Request $request)
    {
        $startDate = $request->input('start_date');
        $endDate = $request->input('end_date');
        $filter = $request->input('filter');

        if ($filter) {
            switch ($filter) {
                case 'Today':
                    $sdate = Carbon::today()->toDateString();
                    $edate = Carbon::today()->toDateString();
                    break;
                case 'Yesterday':
                    $sdate = Carbon::yesterday()->toDateString();
                    $edate = Carbon::yesterday()->toDateString();
                    break;
                case 'This-week':
                    $sdate = Carbon::now()->startOfWeek()->toDateString();
                    $edate = Carbon::now()->endOfWeek()->toDateString();
                    break;
                case 'This-month':
                    $sdate = Carbon::now()->startOfMonth()->toDateString();
                    $edate = Carbon::now()->endOfMonth()->toDateString();
                    break;
                case 'This-year':
                    $sdate = Carbon::now()->startOfYear()->toDateString();
                    $edate = Carbon::now()->endOfYear()->toDateString();
                    break;
                default:
                    $sdate = Carbon::today()->toDateString();
                    $edate = Carbon::today()->toDateString();
                    break;
            }
        } else {
            $sdate = $startDate ? Carbon::parse($startDate)->toDateString() : Carbon::today()->toDateString();
            $edate = $endDate ? Carbon::parse($endDate)->toDateString() : Carbon::today()->toDateString();
        }

        $authUser = auth()->user();
        $isSalesman = $authUser->role && in_array(strtolower(trim($authUser->role->slug)), ['salesman', 'sales-person', 'sales_man', 'staff']);

        $userBranchId = $authUser->branch_id;
        $filterBranchId = session('branch_filter_id', null);
        $branchId = ($userBranchId == 1 && $filterBranchId) ? $filterBranchId : ($userBranchId == 1 ? null : $userBranchId);

        $itemsQuery = InvoiceItem::with(['product'])
            ->whereBetween('date', [$sdate, $edate]);

        $returnsQuery = ReturnItem::with(['product'])
            ->whereBetween('date', [$sdate, $edate]);

        $invDiscountQuery = Invoice::query()->whereBetween('date', [$sdate, $edate]);

        if ($isSalesman) {
            $itemsQuery->whereHas('invoice', fn($q) => $q->where('created_by', $authUser->id));
            $returnsQuery->whereHas('invoice', fn($q) => $q->where('created_by', $authUser->id));
            $invDiscountQuery->where('created_by', $authUser->id);
        } else {
            if ($branchId) {
                $itemsQuery->where('branch_id', $branchId);
                $returnsQuery->where('branch_id', $branchId);
                $invDiscountQuery->where('branch_id', $branchId);
            }
        }

        $allInvoiceItems = InvoiceItem::filterByFakeSale($itemsQuery);
        $allReturnItems = ReturnItem::filterByFakeSale($returnsQuery);
        $grandTotalDiscount = $this->getAttributableDiscount([$sdate, $edate], $branchId, $isSalesman ? $authUser->id : null);

        $salesGrouped = $allInvoiceItems->groupBy('product_id');
        $returnsGrouped = $allReturnItems->groupBy('product_id');
        $allProductIds = $salesGrouped->keys()->concat($returnsGrouped->keys())->unique();

        $summary = [];
        $grandTotalQty = 0;
        $grandTotalReturnQty = 0;
        $grandTotalReturnAmount = 0;
        $grandTotalSaleAmount = 0;
        $grandTotalProductDiscount = 0;
        $grandTotalCostAmount = 0;
        $grandTotalProfit = 0;

        foreach ($allProductIds as $productId) {
            $items = $salesGrouped->get($productId, collect());
            $retItems = $returnsGrouped->get($productId, collect());

            $product = $items->first()?->product ?? $retItems->first()?->product;
            if (!$product) continue;

            $totalQty = (float)$items->sum('main_qty');
            $returnQty = (float)$retItems->sum('main_qty');
            $totalSale = (float)$items->sum('inv_subtotal');
            $returnSale = (float)$retItems->sum('subtotal');
            $productDiscount = (float)$items->sum(fn($i) => $i->discount_amount ?? 0);
            $totalCost = (float)$items->sum('pur_subtotal');
            $returnCost = (float)$retItems->sum('pur_subtotal');

            $netSale = $totalSale - $returnSale;
            $netCost = $totalCost - $returnCost;
            $totalProfit = $netSale - $netCost;

            $summaryItem = [
                'product_id' => $productId,
                'name' => $product->name,
                'code' => $product->barcode ?: $product->id,
                'return_qty' => $returnQty,
                'return_amount' => $returnSale,
                'discount' => $productDiscount,
                'total_qty' => $totalQty,
                'total_sale' => $totalSale,
            ];

            if (!$isSalesman) {
                $summaryItem['total_cost'] = $totalCost;
                $summaryItem['total_profit'] = $totalProfit;
            }

            $summary[] = $summaryItem;

            $grandTotalQty += $totalQty;
            $grandTotalReturnQty += $returnQty;
            $grandTotalReturnAmount += $returnSale;
            $grandTotalSaleAmount += $totalSale;
            $grandTotalProductDiscount += $productDiscount;
            $grandTotalCostAmount += $totalCost;
            $grandTotalProfit += $totalProfit;
        }

        usort($summary, function($a, $b) {
            return $b['total_sale'] <=> $a['total_sale'];
        });

        $grandTotalNetSale = max(0, $grandTotalSaleAmount - $grandTotalReturnAmount - $grandTotalDiscount);

        $responseData = [
            'success' => true,
            'sdate' => $sdate,
            'edate' => $edate,
            'summary' => $summary,
            'grand_qty' => $grandTotalQty,
            'grand_return_qty' => $grandTotalReturnQty,
            'grand_return_amount' => $grandTotalReturnAmount,
            'grand_sale' => $grandTotalSaleAmount,
            'grand_net_sale' => $grandTotalNetSale,
            'grand_discount' => $grandTotalDiscount,
            'grand_product_discount' => $grandTotalProductDiscount,
            'is_salesman' => $isSalesman,
        ];

        if (!$isSalesman) {
            $responseData['grand_cost'] = $grandTotalCostAmount;
            $responseData['grand_profit'] = $grandTotalProfit;
        }

        return response()->json($responseData);
    }

    /**
     * Printable view for product sales and profit summary
     */
    public function printProductSalesSummary(Request $request)
    {
        $startDate = $request->input('start_date');
        $endDate = $request->input('end_date');
        $filter = $request->input('filter');

        if ($filter) {
            switch ($filter) {
                case 'Today':
                    $sdate = Carbon::today()->toDateString();
                    $edate = Carbon::today()->toDateString();
                    break;
                case 'Yesterday':
                    $sdate = Carbon::yesterday()->toDateString();
                    $edate = Carbon::yesterday()->toDateString();
                    break;
                case 'This-week':
                    $sdate = Carbon::now()->startOfWeek()->toDateString();
                    $edate = Carbon::now()->endOfWeek()->toDateString();
                    break;
                case 'This-month':
                    $sdate = Carbon::now()->startOfMonth()->toDateString();
                    $edate = Carbon::now()->endOfMonth()->toDateString();
                    break;
                case 'This-year':
                    $sdate = Carbon::now()->startOfYear()->toDateString();
                    $edate = Carbon::now()->endOfYear()->toDateString();
                    break;
                default:
                    $sdate = Carbon::today()->toDateString();
                    $edate = Carbon::today()->toDateString();
                    break;
            }
        } else {
            $sdate = $startDate ? Carbon::parse($startDate)->toDateString() : Carbon::today()->toDateString();
            $edate = $endDate ? Carbon::parse($endDate)->toDateString() : Carbon::today()->toDateString();
        }

        $authUser = auth()->user();
        $isSalesman = $authUser->role && in_array(strtolower(trim($authUser->role->slug)), ['salesman', 'sales-person', 'sales_man', 'staff']);

        $userBranchId = $authUser->branch_id;
        $filterBranchId = session('branch_filter_id', null);
        $branchId = ($userBranchId == 1 && $filterBranchId) ? $filterBranchId : ($userBranchId == 1 ? null : $userBranchId);

        $itemsQuery = InvoiceItem::with(['product'])
            ->whereBetween('date', [$sdate, $edate]);

        $returnsQuery = ReturnItem::with(['product'])
            ->whereBetween('date', [$sdate, $edate]);

        $invDiscountQuery = Invoice::query()->whereBetween('date', [$sdate, $edate]);

        if ($isSalesman) {
            $itemsQuery->whereHas('invoice', fn($q) => $q->where('created_by', $authUser->id));
            $returnsQuery->whereHas('invoice', fn($q) => $q->where('created_by', $authUser->id));
            $invDiscountQuery->where('created_by', $authUser->id);
        } else {
            if ($branchId) {
                $itemsQuery->where('branch_id', $branchId);
                $returnsQuery->where('branch_id', $branchId);
                $invDiscountQuery->where('branch_id', $branchId);
            }
        }

        $allInvoiceItems = InvoiceItem::filterByFakeSale($itemsQuery);
        $allReturnItems = ReturnItem::filterByFakeSale($returnsQuery);
        $grandTotalDiscount = $this->getAttributableDiscount([$sdate, $edate], $branchId, $isSalesman ? $authUser->id : null);

        $salesGrouped = $allInvoiceItems->groupBy('product_id');
        $returnsGrouped = $allReturnItems->groupBy('product_id');
        $allProductIds = $salesGrouped->keys()->concat($returnsGrouped->keys())->unique();

        $summary = [];
        $grandTotalQty = 0;
        $grandTotalReturnQty = 0;
        $grandTotalReturnAmount = 0;
        $grandTotalSaleAmount = 0;
        $grandTotalProductDiscount = 0;
        $grandTotalCostAmount = 0;
        $grandTotalProfit = 0;

        foreach ($allProductIds as $productId) {
            $items = $salesGrouped->get($productId, collect());
            $retItems = $returnsGrouped->get($productId, collect());

            $product = $items->first()?->product ?? $retItems->first()?->product;
            if (!$product) continue;

            $totalQty = (float)$items->sum('main_qty');
            $returnQty = (float)$retItems->sum('main_qty');
            $totalSale = (float)$items->sum('inv_subtotal');
            $returnSale = (float)$retItems->sum('subtotal');
            $productDiscount = (float)$items->sum(fn($i) => $i->discount_amount ?? 0);
            $totalCost = (float)$items->sum('pur_subtotal');
            $returnCost = (float)$retItems->sum('pur_subtotal');

            $netSale = $totalSale - $returnSale;
            $netCost = $totalCost - $returnCost;
            $totalProfit = $netSale - $netCost;

            $summary[] = [
                'product_id' => $productId,
                'name' => $product->name,
                'code' => $product->barcode ?: $product->id,
                'return_qty' => $returnQty,
                'return_amount' => $returnSale,
                'discount' => $productDiscount,
                'total_qty' => $totalQty,
                'total_sale' => $totalSale,
                'total_cost' => $totalCost,
                'total_profit' => $totalProfit,
            ];

            $grandTotalQty += $totalQty;
            $grandTotalReturnQty += $returnQty;
            $grandTotalReturnAmount += $returnSale;
            $grandTotalSaleAmount += $totalSale;
            $grandTotalProductDiscount += $productDiscount;
            $grandTotalCostAmount += $totalCost;
            $grandTotalProfit += $totalProfit;
        }

        usort($summary, function($a, $b) {
            return $b['total_sale'] <=> $a['total_sale'];
        });

        $grandTotalNetSale = max(0, $grandTotalSaleAmount - $grandTotalReturnAmount - $grandTotalDiscount);
        $branch = $branchId ? \App\Models\Branch::find($branchId) : null;

        return view('backend.pages.dashboard.summary_print', compact(
            'summary', 'sdate', 'edate', 
            'grandTotalQty', 'grandTotalReturnQty', 'grandTotalReturnAmount',
            'grandTotalSaleAmount', 'grandTotalNetSale', 'grandTotalProductDiscount', 'grandTotalCostAmount', 'grandTotalProfit', 
            'grandTotalDiscount', 'branch', 'isSalesman', 'authUser'
        ));
    }

    /**
     * Download or stream PDF for product sales and profit summary
     */
    public function downloadProductSalesSummaryPDF(Request $request)
    {
        $startDate = $request->input('start_date');
        $endDate = $request->input('end_date');
        $filter = $request->input('filter');

        if ($filter) {
            switch ($filter) {
                case 'Today':
                    $sdate = Carbon::today()->toDateString();
                    $edate = Carbon::today()->toDateString();
                    break;
                case 'Yesterday':
                    $sdate = Carbon::yesterday()->toDateString();
                    $edate = Carbon::yesterday()->toDateString();
                    break;
                case 'This-week':
                    $sdate = Carbon::now()->startOfWeek()->toDateString();
                    $edate = Carbon::now()->endOfWeek()->toDateString();
                    break;
                case 'This-month':
                    $sdate = Carbon::now()->startOfMonth()->toDateString();
                    $edate = Carbon::now()->endOfMonth()->toDateString();
                    break;
                case 'This-year':
                    $sdate = Carbon::now()->startOfYear()->toDateString();
                    $edate = Carbon::now()->endOfYear()->toDateString();
                    break;
                default:
                    $sdate = Carbon::today()->toDateString();
                    $edate = Carbon::today()->toDateString();
                    break;
            }
        } else {
            $sdate = $startDate ? Carbon::parse($startDate)->toDateString() : Carbon::today()->toDateString();
            $edate = $endDate ? Carbon::parse($endDate)->toDateString() : Carbon::today()->toDateString();
        }

        $authUser = auth()->user();
        $isSalesman = $authUser->role && in_array(strtolower(trim($authUser->role->slug)), ['salesman', 'sales-person', 'sales_man', 'staff']);

        $userBranchId = $authUser->branch_id;
        $filterBranchId = session('branch_filter_id', null);
        $branchId = ($userBranchId == 1 && $filterBranchId) ? $filterBranchId : ($userBranchId == 1 ? null : $userBranchId);

        $itemsQuery = InvoiceItem::with(['product'])
            ->whereBetween('date', [$sdate, $edate]);

        $returnsQuery = ReturnItem::with(['product'])
            ->whereBetween('date', [$sdate, $edate]);

        $invDiscountQuery = Invoice::query()->whereBetween('date', [$sdate, $edate]);

        if ($isSalesman) {
            $itemsQuery->whereHas('invoice', fn($q) => $q->where('created_by', $authUser->id));
            $returnsQuery->whereHas('invoice', fn($q) => $q->where('created_by', $authUser->id));
            $invDiscountQuery->where('created_by', $authUser->id);
        } else {
            if ($branchId) {
                $itemsQuery->where('branch_id', $branchId);
                $returnsQuery->where('branch_id', $branchId);
                $invDiscountQuery->where('branch_id', $branchId);
            }
        }

        $allInvoiceItems = InvoiceItem::filterByFakeSale($itemsQuery);
        $allReturnItems = ReturnItem::filterByFakeSale($returnsQuery);
        $grandTotalDiscount = $this->getAttributableDiscount([$sdate, $edate], $branchId, $isSalesman ? $authUser->id : null);

        $salesGrouped = $allInvoiceItems->groupBy('product_id');
        $returnsGrouped = $allReturnItems->groupBy('product_id');
        $allProductIds = $salesGrouped->keys()->concat($returnsGrouped->keys())->unique();

        $summary = [];
        $grandTotalQty = 0;
        $grandTotalReturnQty = 0;
        $grandTotalReturnAmount = 0;
        $grandTotalSaleAmount = 0;
        $grandTotalProductDiscount = 0;
        $grandTotalCostAmount = 0;
        $grandTotalProfit = 0;

        foreach ($allProductIds as $productId) {
            $items = $salesGrouped->get($productId, collect());
            $retItems = $returnsGrouped->get($productId, collect());

            $product = $items->first()?->product ?? $retItems->first()?->product;
            if (!$product) continue;

            $totalQty = (float)$items->sum('main_qty');
            $returnQty = (float)$retItems->sum('main_qty');
            $totalSale = (float)$items->sum('inv_subtotal');
            $returnSale = (float)$retItems->sum('subtotal');
            $productDiscount = (float)$items->sum(fn($i) => $i->discount_amount ?? 0);
            $totalCost = (float)$items->sum('pur_subtotal');
            $returnCost = (float)$retItems->sum('pur_subtotal');

            $netSale = $totalSale - $returnSale;
            $netCost = $totalCost - $returnCost;
            $totalProfit = $netSale - $netCost;

            $summary[] = [
                'product_id' => $productId,
                'name' => $product->name,
                'code' => $product->barcode ?: $product->id,
                'return_qty' => $returnQty,
                'return_amount' => $returnSale,
                'discount' => $productDiscount,
                'total_qty' => $totalQty,
                'total_sale' => $totalSale,
                'total_cost' => $totalCost,
                'total_profit' => $totalProfit,
            ];

            $grandTotalQty += $totalQty;
            $grandTotalReturnQty += $returnQty;
            $grandTotalReturnAmount += $returnSale;
            $grandTotalSaleAmount += $totalSale;
            $grandTotalProductDiscount += $productDiscount;
            $grandTotalCostAmount += $totalCost;
            $grandTotalProfit += $totalProfit;
        }

        usort($summary, function($a, $b) {
            return $b['total_sale'] <=> $a['total_sale'];
        });

        $grandTotalNetSale = max(0, $grandTotalSaleAmount - $grandTotalReturnAmount - $grandTotalDiscount);
        $branch = $branchId ? \App\Models\Branch::find($branchId) : null;

        $pdf = Pdf::loadView('backend.pages.dashboard.summary_pdf', compact(
            'summary', 'sdate', 'edate', 
            'grandTotalQty', 'grandTotalReturnQty', 'grandTotalReturnAmount',
            'grandTotalSaleAmount', 'grandTotalNetSale', 'grandTotalProductDiscount', 'grandTotalCostAmount', 'grandTotalProfit', 
            'grandTotalDiscount', 'branch', 'isSalesman', 'authUser'
        ))->setPaper('a4', 'portrait');

        $fileName = 'sales_summary_' . $sdate . '_to_' . $edate . '.pdf';

        if ($request->has('download')) {
            return $pdf->download($fileName);
        }

        return $pdf->stream($fileName);
    }
}
