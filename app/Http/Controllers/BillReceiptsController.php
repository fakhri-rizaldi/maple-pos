<?php

namespace App\Http\Controllers;

use App\Models\Bill;
use App\Services\ReceiptProps;
use Inertia\Inertia;
use Inertia\Response;

/** Every receipt of a bill on one page, in payment order: one print dialog for a split bill. */
class BillReceiptsController extends Controller
{
    public function __invoke(Bill $bill): Response
    {
        return Inertia::render('receipts/bill', [
            'bill_number' => $bill->number,
            'receipts' => $bill->payments()->whereNull('refunded_at')->orderBy('id')->get()->map(ReceiptProps::of(...)),
        ]);
    }
}
