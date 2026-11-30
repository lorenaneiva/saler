<?php

namespace App\Http\Controllers;

use App\Actions\PlanPaymentDistribution;
use App\Http\Requests\CustomerRequest;
use App\Http\Requests\ListSearchRequest;
use App\Http\TableSort;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\Sale;
use App\Models\SaleInstallment;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

class CustomerController extends Controller
{
    public function index(ListSearchRequest $request): View
    {
        $sort = $request->sorting(['nome' => 'name', 'telefone' => 'phone', 'email' => 'email'], text: ['nome', 'telefone', 'email'], default: 'nome');

        return view('customers.index', [
            'customers' => $sort->apply($request->filter(Customer::query(), ['name', 'phone', 'email', 'cpf']))
                ->paginate(self::PerPage)->withQueryString(),
            'sort' => $sort,
        ]);
    }

    public function create(): View
    {
        return view('customers.form', ['customer' => new Customer]);
    }

    public function store(CustomerRequest $request): RedirectResponse
    {
        $customer = Customer::query()->create($request->validated());

        return to_route('customers.show', $customer)->with('status', 'Cliente cadastrado.');
    }

    public function show(ListSearchRequest $request, Customer $customer, PlanPaymentDistribution $planDistribution): View
    {
        $hasInstallments = SaleInstallment::query()->whereHas('sale', fn ($sales) => $sales->whereBelongsTo($customer))->exists();
        $section = $request->query('secao');
        if (! in_array($section, ['compras', 'aberto', 'parcelas', 'pagamentos', 'cadastro'], true) || ($section === 'parcelas' && ! $hasInstallments)) {
            $section = 'compras';
        }

        $completedSales = $customer->sales()->where('status', Sale::Completed)
            ->select('sales.total')->withPaidTotal();
        $summary = DB::query()->fromSub($completedSales, 'customer_sales')
            ->selectRaw('COALESCE(SUM(total), 0) as purchased')
            ->selectRaw('COALESCE(SUM(paid_total), 0) as received')
            ->selectRaw('COALESCE(SUM(total - COALESCE(paid_total, 0)), 0) as outstanding')
            ->selectRaw('COUNT(CASE WHEN total > COALESCE(paid_total, 0) THEN 1 END) as open_sales')
            ->first();

        $salesSort = $request->sorting([
            'numero' => 'id',
            'data' => 'sold_on',
            'total' => 'total',
            'pago' => Sale::paidColumn(),
            'aberto' => Sale::outstandingColumn(),
            'situacao' => Sale::paymentStatusColumn(),
        ], default: '-data', key: 'ordem_compras');
        $paymentsSort = $request->sorting([
            'numero' => 'id',
            'data' => 'paid_on',
            'forma' => TableSort::labels('payments.method', Payment::Methods),
            'valor' => 'amount',
            'observacao' => 'notes',
        ], text: ['forma', 'observacao'], default: '-data', key: 'ordem_pagamentos', pageName: 'pagamentos');

        $sales = $salesSort->apply($request->filter($customer->sales(), ['id', 'items.product.name'], 'q_compras')->withPaidTotal());
        if ($section === 'aberto') {
            $sales->where('status', Sale::Completed)
                ->where('sales.total', '>', PaymentAllocation::query()->selectRaw('COALESCE(SUM(amount), 0)')
                    ->whereColumn('sale_id', 'sales.id'));
        }

        $obligations = $planDistribution->obligations($customer);
        $installmentsSort = $request->sorting([
            'venda' => 'sale_id',
            'vencimento' => 'due_on',
            'valor' => 'amount',
        ], default: 'vencimento', key: 'ordem_parcelas', pageName: 'parcelas');

        return view('customers.show', [
            'customer' => $customer,
            'section' => $section,
            'hasInstallments' => $hasInstallments,
            'receivables' => $this->receivables($obligations),
            'obligations' => $obligations,
            'installments' => $section === 'parcelas'
                ? $installmentsSort->apply(SaleInstallment::query()
                    ->whereHas('sale', fn ($sales) => $sales->whereBelongsTo($customer)->where('status', Sale::Completed))
                    ->where('amount', '>', PaymentAllocation::query()->selectRaw('COALESCE(SUM(amount), 0)')->whereColumn('sale_installment_id', 'sale_installments.id')))
                    ->withPaidTotal()->with(['sale' => fn ($sales) => $sales->select('id', 'sold_on')->withCount('installments')])
                    ->paginate(self::PerPage, pageName: 'parcelas')->withQueryString()
                : null,
            'installmentsSort' => $installmentsSort,
            'sales' => in_array($section, ['compras', 'aberto'], true) ? $sales->paginate(self::PerPage)->withQueryString() : null,
            'payments' => $section === 'pagamentos'
                ? $paymentsSort->apply($request->filter($customer->payments(), ['id', 'notes'], 'q_pagamentos', ['method' => Payment::Methods]))
                    ->with('allocations.installment:id,number')->paginate(self::PerPage, pageName: 'pagamentos')->withQueryString()
                : null,
            'salesSort' => $salesSort,
            'paymentsSort' => $paymentsSort,
            'paymentToken' => (string) Str::uuid(),
            'purchasedTotal' => (string) BigDecimal::of($summary->purchased)->toScale(2),
            'paidTotal' => (string) BigDecimal::of($summary->received)->toScale(2),
            'outstandingTotal' => (string) BigDecimal::of($summary->outstanding)->toScale(2),
            'openSalesCount' => $summary->open_sales,
        ]);
    }

    /**
     * Splits what the customer owes by due situation. The parts always add up to the open balance, since
     * a sale in installments is owed only through its installments.
     *
     * @param  Collection<int, array{group: string, due_on: ?CarbonImmutable, balance: BigDecimal}>  $obligations
     * @return array{overdue: BigDecimal, due_today: BigDecimal, open_sales: BigDecimal, upcoming: BigDecimal, next_due_on: ?CarbonImmutable, next_due_amount: BigDecimal}
     */
    private function receivables(Collection $obligations): array
    {
        $sum = fn (Collection $items): BigDecimal => $items->reduce(fn (BigDecimal $total, array $item): BigDecimal => $total->plus($item['balance']), BigDecimal::zero()->toScale(2));
        $nextDueOn = $obligations->whereIn('group', [PlanPaymentDistribution::DueToday, PlanPaymentDistribution::Upcoming])->pluck('due_on')
            ->sortBy(fn (CarbonImmutable $dueOn): string => $dueOn->toDateString())->first();

        return [
            'overdue' => $sum($obligations->where('group', PlanPaymentDistribution::Overdue)),
            'due_today' => $sum($obligations->where('group', PlanPaymentDistribution::DueToday)),
            'open_sales' => $sum($obligations->where('group', PlanPaymentDistribution::OpenSale)),
            'upcoming' => $sum($obligations->where('group', PlanPaymentDistribution::Upcoming)),
            'next_due_on' => $nextDueOn,
            'next_due_amount' => $sum($obligations->filter(fn (array $obligation): bool => $nextDueOn !== null && $obligation['due_on']?->isSameDay($nextDueOn) && $obligation['group'] !== PlanPaymentDistribution::Overdue)),
        ];
    }

    public function edit(Customer $customer): View
    {
        return view('customers.form', compact('customer'));
    }

    public function update(CustomerRequest $request, Customer $customer): RedirectResponse|JsonResponse
    {
        $customer->update($request->validated());

        if ($request->expectsJson()) {
            $request->session()->flash('status', 'Cliente atualizado.');

            return response()->json(['message' => 'Cliente atualizado.']);
        }

        return to_route('customers.show', $customer)->with('status', 'Cliente atualizado.');
    }
}
