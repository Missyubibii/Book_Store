<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storefront;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Điều phối HTTP cho khách hàng xem và in Hóa đơn thương mại nội bộ của chính đơn hàng mình đã đặt.
 *
 * Luồng xử lý:
 * GET /hoa-don/{invoice} (`storefront.invoices.show`) -> InvoicePolicy::view -> View `storefront.invoices.show`
 *
 * Quy tắc bảo mật:
 * - Bắt buộc kiểm tra quyền sở hữu nghiêm ngặt thông qua `InvoicePolicy::view` (`$invoice->order->user_id === $user->id`).
 */
class CustomerInvoiceController extends Controller
{
    /**
     * Hiển thị chi tiết hóa đơn thương mại nội bộ thuộc quyền sở hữu của khách hàng hiện tại.
     */
    public function show(Request $request, Invoice|string $invoice): View
    {
        if (! $invoice instanceof Invoice) {
            $invoice = Invoice::query()
                ->where('invoice_number', $invoice)
                ->when(ctype_digit($invoice), static function ($query) use ($invoice): void {
                    $query->orWhere('id', (int) $invoice);
                })
                ->firstOrFail();
        }

        $invoice->load(['order.user:id,name,email', 'order.latestPayment', 'issuedBy:id,name']);

        Gate::authorize('view', $invoice);

        return view('storefront.invoices.show', [
            'invoice' => $invoice,
        ]);
    }
}
