<?php

namespace App\Http\Controllers;

use App\Actions\CreateProduct;
use App\Http\Requests\ListSearchRequest;
use App\Http\Requests\ProductRequest;
use App\Http\TableSort;
use App\Models\Category;
use App\Models\Product;
use App\Models\SaleItem;
use App\Models\StockAdjustmentReason;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ProductController extends Controller
{
    public function index(ListSearchRequest $request): View
    {
        $query = $request->query('q');
        $search = is_string($query) ? mb_substr(trim($query), 0, 100) : '';
        $pattern = '%'.addcslashes($search, '%_\\').'%';
        $category = filter_var($request->query('categoria'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $supplier = filter_var($request->query('fornecedor'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $status = $request->query('situacao');
        $availability = $request->query('estoque');
        if (! in_array($availability, ['com', 'sem'], true)) {
            $availability = null;
        }
        $sort = $request->sorting([
            'nome' => 'name',
            'categoria' => Category::query()->select('name')->whereColumn('categories.id', 'products.category_id'),
            'preco' => 'sale_price',
            'custo' => Product::registeredCostColumn(),
            'margem' => Product::profitMarginColumn(),
            'estoque' => 'stock_quantity',
            'situacao' => TableSort::labels('products.is_active', [1 => 'Ativo', 0 => 'Inativo']),
        ], text: ['nome', 'categoria', 'situacao'], default: 'nome');

        return view('products.index', [
            'products' => $sort->apply(Product::query())->with(['category:id,name', 'supplier:id,name'])->withRegisteredCost()
                ->when($search !== '', fn (Builder $products) => $products->where(
                    fn (Builder $matches) => $matches->whereLike('name', $pattern)->orWhereLike('barcode', $pattern),
                ))
                ->when($category, fn (Builder $products) => $products->where('category_id', $category))
                ->when($supplier, fn (Builder $products) => $products->where('supplier_id', $supplier))
                ->when($availability, fn (Builder $products) => $products->where('stock_quantity', $availability === 'com' ? '>' : '<=', 0))
                ->when(in_array($status, ['ativos', 'inativos'], true), fn (Builder $products) => $products->where('is_active', $status === 'ativos'))
                ->paginate(self::PerPage)->withQueryString(),
            'sort' => $sort,
            'categories' => Category::query()->orderBy('name')->get(['id', 'name']),
            'suppliers' => Supplier::query()->orderBy('name')->get(['id', 'name']),
            'filters' => ['search' => $search, 'category' => $category, 'supplier' => $supplier, 'status' => $status, 'availability' => $availability],
        ]);
    }

    public function create(Request $request): View|JsonResponse
    {
        if ($request->expectsJson()) {
            return response()->json(['html' => view('products.editor', $this->formData(new Product))->render()]);
        }

        return view('products.form', $this->formData(new Product));
    }

    public function store(ProductRequest $request, CreateProduct $createProduct): RedirectResponse|JsonResponse
    {
        $initialPurchase = $request->initialPurchase();

        try {
            $createProduct->handle($request->user(), $request->productData(), $initialPurchase);
        } catch (QueryException $exception) {
            throw $this->constraintViolationAsValidationError($exception);
        }

        $message = $initialPurchase ? 'Produto cadastrado e compra inicial registrada no estoque.' : 'Produto cadastrado.';

        if ($request->expectsJson()) {
            return response()->json(['message' => $message], 201);
        }

        return to_route('products.index')->with('status', $message);
    }

    public function show(ListSearchRequest $request, Product $product): View
    {
        $sort = $request->sorting([
            'data' => 'created_at',
            'tipo' => new Expression("CASE WHEN stock_movements.quantity_delta > 0 THEN 'Entrada' ELSE 'Saída' END"),
            'origem' => TableSort::labels('stock_movements.type', StockMovement::TypeLabels),
            'quantidade' => 'quantity_delta',
            'saldo' => StockMovement::balanceAfterColumn(),
            'custo' => 'unit_cost',
            'preco' => SaleItem::query()->select('unit_price')->whereColumn('sale_items.id', 'stock_movements.sale_item_id'),
            'prejuizo' => StockMovement::lossColumn(),
            'responsavel' => User::query()->select('name')->whereColumn('users.id', 'stock_movements.user_id'),
            'motivo' => new Expression('COALESCE(('.StockAdjustmentReason::query()->select('motivos.name')
                ->join('ajustes_estoque', 'ajustes_estoque.reason_id', '=', 'motivos.id')
                ->whereColumn('ajustes_estoque.stock_movement_id', 'stock_movements.id')->toSql().'), stock_movements.justification)'),
        ], text: ['tipo', 'origem', 'responsavel', 'motivo'], default: '-data');

        return view('products.show', [
            'sort' => $sort,
            'product' => $product->load(['category:id,name', 'supplier:id,name']),
            'reasons' => StockAdjustmentReason::query()->orderBy('name')->get(['id', 'name']),
            'movements' => $sort->apply($request->filter($product->stockMovements()->withBalanceAfter(), ['justification', 'user.name', 'adjustment.reason.name']))
                ->with(['user:id,name', 'purchaseItem:id,purchase_id', 'purchaseItem.purchase:id,purchased_on', 'saleItem:id,sale_id,unit_price', 'saleItem.sale:id,sold_on', 'adjustment.reason'])
                ->paginate(self::PerPage)->withQueryString(),
        ]);
    }

    public function edit(Request $request, Product $product): View|JsonResponse
    {
        if ($request->expectsJson()) {
            return response()->json(['html' => view('products.editor', $this->formData($product))->render()]);
        }

        return view('products.form', $this->formData($product));
    }

    public function update(ProductRequest $request, Product $product): RedirectResponse|JsonResponse
    {
        try {
            $product->update($request->validated());
        } catch (QueryException $exception) {
            throw $this->constraintViolationAsValidationError($exception);
        }

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Produto atualizado.']);
        }

        return to_route('products.index')->with('status', 'Produto atualizado.');
    }

    public function destroy(Product $product): RedirectResponse
    {
        $product->forceFill(['is_active' => false])->save();

        return to_route('products.index')->with('status', 'Produto desativado.');
    }

    /**
     * Turns a constraint the validation could not foresee (a category or supplier removed meanwhile, or a barcode
     * saved by a concurrent request) into a form error; any other database failure is returned unchanged.
     */
    private function constraintViolationAsValidationError(QueryException $exception): QueryException|ValidationException
    {
        if ($exception->getCode() === '23503') {
            return ValidationException::withMessages(['category_id' => 'Verifique se a categoria e o fornecedor selecionados ainda existem.']);
        }

        if ($exception->getCode() === '23505' && str_contains($exception->getMessage(), 'products_barcode_unique')) {
            return ValidationException::withMessages(['barcode' => 'Já existe um produto com este código de barras.']);
        }

        return $exception;
    }

    /** @return array{product: Product, submissionToken: string, categories: Collection<int, Category>, suppliers: Collection<int, Supplier>} */
    private function formData(Product $product): array
    {
        return [
            'product' => $product,
            'submissionToken' => (string) Str::uuid(),
            'categories' => Category::query()
                ->where(fn (Builder $categories) => $categories->where('is_active', true)
                    ->when($product->category_id, fn (Builder $active) => $active->orWhere('id', $product->category_id)))
                ->orderBy('name')->orderBy('id')->get(['id', 'name', 'is_active']),
            'suppliers' => Supplier::query()->orderBy('name')->orderBy('id')->get(['id', 'name', 'is_active']),
        ];
    }
}
