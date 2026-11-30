<?php

namespace App\Http\Controllers;

use App\Actions\RegisterCustomerPayment;
use App\Http\Requests\CustomerPaymentRequest;
use App\Models\Sale;
use Illuminate\Http\RedirectResponse;

class SalePaymentController extends Controller
{
    /** Payment restricted to this sale or, when an installment is chosen, to that installment. */
    public function store(CustomerPaymentRequest $request, Sale $sale, RegisterCustomerPayment $registerPayment): RedirectResponse
    {
        $registerPayment->handle($sale->customer, $request->user(), $request->safe()->except('distribution_mode', 'allocations'), $sale);

        return back(fallback: route('sales.show', $sale))->with('status', $request->filled('sale_installment_id')
            ? 'Pagamento registrado na parcela e saldo atualizado.'
            : 'Pagamento registrado nesta venda e saldo atualizado.');
    }
}
