<?php

namespace App\Http\Controllers;

use App\Actions\LoadAutocompleteOptions;
use App\Actions\RegisterSale;
use App\Http\Requests\ListSearchRequest;
use App\Http\Requests\SaleRequest;
use App\Http\TableSort;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleInstallment;
use Brick\Math\BigDecimal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class SaleController extends Controller
{
    public function index(ListSearchRequest $request): View
    {
        $sort = $request->sorting([
            'numero' => 'id',
            'cliente' => Customer::query()->select('name')->whereColumn('customers.id', 'sales.customer_id'),
            'data' => 'sold_on',
            'total' => 'total',
            'situacao' => Sale::paymentStatusColumn(),
        ], text: ['cliente'], default: '-data');

        return view('sales.index', [
            'sales' => $sort->apply($request->filter(Sale::query(), ['id', 'customer.name', 'items.product.name']))
                ->with('customer:id,name')->withPaidTotal()->paginate(self::PerPage)->withQueryString(),
            'sort' => $sort,
        ]);
    }

    public function create(Request $request, LoadAutocompleteOptions $options): View
    {
        $previousItems = $request->old('items', []);
        $productIds = is_array($previousItems) ? collect($previousItems)->pluck('product_id')->all() : [];

        return view('sales.create', [
            'customers' => $options->handle(Customer::query(), [$request->old('customer_id')], ['id', 'name']),
            'products' => $options->handle(Product::query()->where('is_active', true)->where('stock_quantity', '>', 0),
                $productIds, ['id', 'name', 'sale_price', 'stock_quantity']),
            'submissionToken' => (string) Str::uuid(),
        ]);
    }

    /**
     * Installment schedule for the sale being filled in, computed by the same code that registers the sale.
     * Stock is checked only on registration; here only the active products' current prices matter.
     */
    public function installmentPreview(Request $request, RegisterSale $registerSale): View
    {
        $items = collect(is_array($request->query('items')) ? $request->query('items') : [])
            ->filter(fn (mixed $item): bool => is_array($item) && is_numeric($item['product_id'] ?? null) && is_numeric($item['quantity'] ?? null) && (int) $item['quantity'] > 0);
        $prices = Product::query()->where('is_active', true)->whereKey($items->pluck('product_id')->map(fn (mixed $id): int => (int) $id)->all())->pluck('sale_price', 'id');
        $subtotal = $items->reduce(fn (BigDecimal $sum, array $item): BigDecimal => isset($prices[(int) $item['product_id']])
            ? $sum->plus(BigDecimal::of($prices[(int) $item['product_id']])->multipliedBy(min((int) $item['quantity'], 1000000)))
            : $sum, BigDecimal::zero()->toScale(2));
        $discount = $this->decimalQuery($request, 'discount') ?? BigDecimal::zero();
        $total = $subtotal->minus($discount);
        $data = [
            'sold_on' => $this->dateQuery($request, 'sold_on'),
            'down_payment' => (string) ($this->decimalQuery($request, 'down_payment') ?? BigDecimal::zero()),
            'down_payment_method' => is_string($request->query('down_payment_method')) ? $request->query('down_payment_method') : null,
            'installment_count' => is_numeric($request->query('installment_count')) ? (int) $request->query('installment_count') : null,
            'first_due_on' => $this->dateQuery($request, 'first_due_on'),
        ];

        try {
            $plan = $items->isEmpty() || $total->isNegative() ? null : $registerSale->planInstallments($total, $data);
            $error = null;
        } catch (ValidationException $exception) {
            $plan = null;
            $error = collect($exception->errors())->flatten()->first();
        }

        return view('sales.installment-preview', [
            'total' => $total,
            'plan' => $plan,
            'error' => $items->isEmpty() ? 'Adicione os produtos da venda para calcular as parcelas.' : ($total->isNegative() ? 'O desconto não pode ultrapassar o subtotal da venda.' : $error),
        ]);
    }

    private function decimalQuery(Request $request, string $key): ?BigDecimal
    {
        $value = $request->query($key);

        return is_string($value) && preg_match('/^\d{1,18}(\.\d{1,2})?$/', $value) === 1 ? BigDecimal::of($value)->toScale(2) : null;
    }

    private function dateQuery(Request $request, string $key): ?string
    {
        $value = $request->query($key);

        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 && checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4)) ? $value : null;
    }

    public function store(SaleRequest $request, RegisterSale $registerSale): RedirectResponse
    {
        $sale = $registerSale->handle($request->user(), $request->validated());

        return to_route('sales.show', $sale)->with('status', 'Venda registrada e estoque atualizado.');
    }

    public function show(ListSearchRequest $request, Sale $sale): View
    {
        $itemsSort = $request->sorting([
            'produto' => Product::query()->select('name')->whereColumn('products.id', 'sale_items.product_id'),
            'quantidade' => 'quantity',
            'preco' => 'unit_price',
            'subtotal' => 'subtotal',
        ], text: ['produto'], key: 'ordem_itens', pageName: null);
        $paymentsSort = $request->sorting([
            'numero' => 'id',
            'data' => 'paid_on',
            'forma' => TableSort::labels('payments.method', Payment::Methods),
            'valor' => PaymentAllocation::query()->selectRaw('SUM(amount)')->whereColumn('payment_id', 'payments.id')->where('sale_id', $sale->id),
        ], text: ['forma'], default: '-data', key: 'ordem_pagamentos');

        $sale->load([
            'customer:id,name',
            'items' => fn ($items) => $itemsSort->apply($request->filter($items, ['product.name', 'product.barcode'], 'q_itens'))
                ->with('product:id,name'),
            'installments' => fn ($installments) => $installments->withPaidTotal(),
        ])->loadCount(['items', 'installments'])->loadSum('paymentAllocations as paid_total', 'amount');
        $salePayments = fn () => Payment::query()->whereHas('allocations', fn ($allocations) => $allocations->where('sale_id', $sale->id));

        return view('sales.show', [
            'sale' => $sale,
            'paymentToken' => (string) Str::uuid(),
            'itemsSort' => $itemsSort,
            'paymentsSort' => $paymentsSort,
            'paymentsCount' => $salePayments()->count(),
            'payments' => $paymentsSort->apply($request->filter($salePayments(), ['id', 'notes'], 'q_pagamentos', ['method' => Payment::Methods]))
                ->withSum(['allocations as sale_amount' => fn ($allocations) => $allocations->where('sale_id', $sale->id)], 'amount')
                ->with(['allocations' => fn ($allocations) => $allocations->where('sale_id', $sale->id)->with('installment:id,number')])
                ->paginate(self::PerPage)->withQueryString(),
            'openInstallments' => $sale->installments->reject(fn (SaleInstallment $installment): bool => $installment->isPaid())->values(),
        ]);
    }
}
