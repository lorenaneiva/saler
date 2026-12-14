<?php

namespace App\Http\Controllers;

use App\Actions\CancelPurchase;
use App\Actions\ConfirmPurchase;
use App\Actions\LoadAutocompleteOptions;
use App\Actions\RegisterPurchase;
use App\Http\Requests\ListSearchRequest;
use App\Http\Requests\PurchaseRequest;
use App\Models\Category;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Supplier;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class PurchaseController extends Controller
{
    public function index(ListSearchRequest $request): View
    {
        $sort = $request->sorting([
            'numero' => 'id',
            'fornecedor' => Supplier::query()->select('name')->whereColumn('suppliers.id', 'purchases.supplier_id'),
            'data' => 'purchased_on',
            'total' => 'total',
        ], text: ['fornecedor'], default: '-data');

        return view('purchases.index', [
            'purchases' => $sort->apply($request->filter(Purchase::query(), ['id', 'supplier.name', 'items.product.name']))
                ->with('supplier:id,name')->paginate(self::PerPage)->withQueryString(),
            'sort' => $sort,
        ]);
    }

    public function create(Request $request, LoadAutocompleteOptions $options): View
    {
        $previousItems = $request->old('items', []);
        $productIds = is_array($previousItems) ? collect($previousItems)->pluck('product_id')->all() : [];

        return view('purchases.create', [
            'categories' => Category::query()->where('is_active', true)->orderBy('name')->orderBy('id')->get(['id', 'name']),
            'suppliers' => Supplier::query()->where('is_active', true)->orderBy('name')->orderBy('id')->get(['id', 'name']),
            'products' => $options->handle(
                Product::query()->where('is_active', true)->select(['id', 'name', 'sale_price'])->withLastPurchaseCost(),
                $productIds,
                ['id', 'name', 'sale_price'],
            ),
        ]);
    }

    public function store(PurchaseRequest $request, RegisterPurchase $registerPurchase): RedirectResponse
    {
        $purchase = $registerPurchase->handle($request->user(), $request->validated());

        return to_route('purchases.show', $purchase)->with('status', 'Compra registrada e estoque atualizado.');
    }

    public function show(ListSearchRequest $request, Purchase $purchase): View
    {
        $itemsSort = $request->sorting([
            'produto' => Product::query()->select('name')->whereColumn('products.id', 'purchase_items.product_id'),
            'quantidade' => 'quantity',
            'custo' => 'unit_cost',
            'desconto' => 'discount',
            'total' => 'total',
        ], text: ['produto'], key: 'ordem_itens', pageName: null);

        return view('purchases.show', ['itemsSort' => $itemsSort, 'purchase' => $purchase->load([
            'supplier:id,name',
            'items' => fn ($items) => $itemsSort->apply($request->filter($items, ['product.name', 'product.barcode'], 'q_itens'))
                ->with('product:id,name'),
        ])->loadCount('items')]);
    }

    public function confirm(Request $request, Purchase $purchase, ConfirmPurchase $confirmPurchase): RedirectResponse
    {
        $confirmPurchase->handle($purchase, $request->user());

        return to_route('purchases.show', $purchase)->with('status', 'Compra confirmada e estoque atualizado.');
    }

    public function cancel(Request $request, Purchase $purchase, CancelPurchase $cancelPurchase): RedirectResponse
    {
        $cancelPurchase->handle($purchase, $request->user());

        return to_route('purchases.show', $purchase)->with('status', 'Compra cancelada.');
    }
}
