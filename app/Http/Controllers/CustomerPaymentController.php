<?php

namespace App\Http\Controllers;

use App\Actions\PlanPaymentDistribution;
use App\Actions\RegisterCustomerPayment;
use App\Http\Requests\CustomerPaymentRequest;
use App\Models\Customer;
use App\Models\Sale;
use Brick\Math\BigDecimal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class CustomerPaymentController extends Controller
{
    /** Distribution of a general customer payment, automatic or manual, exactly as it would be registered. */
    public function preview(Request $request, Customer $customer, PlanPaymentDistribution $planDistribution): View
    {
        return $this->renderPreview($request, $customer, $planDistribution);
    }

    /** Distribution of a payment registered on a sale in installments, restricted to that sale. */
    public function salePreview(Request $request, Sale $sale, PlanPaymentDistribution $planDistribution): View
    {
        return $this->renderPreview($request, $sale->customer, $planDistribution, $sale);
    }

    public function store(CustomerPaymentRequest $request, Customer $customer, RegisterCustomerPayment $registerPayment): RedirectResponse
    {
        $registerPayment->handle($customer, $request->user(), $request->validated());

        return to_route('customers.show', $customer)->with('status', 'Pagamento registrado e saldo atualizado.');
    }

    private function renderPreview(Request $request, Customer $customer, PlanPaymentDistribution $planDistribution, ?Sale $sale = null): View
    {
        $amount = $request->query('amount');
        $isValidAmount = is_string($amount) && preg_match('/^\d{1,18}(\.\d{1,2})?$/', $amount) === 1 && BigDecimal::of($amount)->isPositive();
        $isManual = $sale === null && $request->query('distribution_mode') === PlanPaymentDistribution::Manual;
        $allocations = $request->query('allocations');

        return view('customers.payment-distribution', [
            'distribution' => $isValidAmount ? $planDistribution->handle(
                $customer,
                BigDecimal::of($amount),
                sale: $sale,
                anticipate: $request->boolean('anticipate'),
                manualAllocations: $isManual ? (is_array($allocations) ? $allocations : []) : null,
            ) : null,
            'scopeLabel' => $sale === null ? 'do cliente' : 'desta venda',
        ]);
    }
}
