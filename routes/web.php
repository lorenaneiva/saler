<?php

use App\Http\Controllers\AutocompleteController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\CustomerPaymentController;
use App\Http\Controllers\PasswordController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\PurchaseController;
use App\Http\Controllers\SaleController;
use App\Http\Controllers\SalePaymentController;
use App\Http\Controllers\SessionController;
use App\Http\Controllers\StockAdjustmentReasonController;
use App\Http\Controllers\StockMovementController;
use App\Http\Controllers\SupplierController;
use App\Http\Controllers\UserController;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function (): void {
    Route::view('/entrar', 'login')->name('login');
    Route::post('/entrar', [SessionController::class, 'store'])->name('login.store');
});

Route::middleware(['auth', 'auth.session', 'active', 'password.changed'])->group(function (): void {
    Route::get('/minha-senha', [PasswordController::class, 'edit'])->name('password.edit');
    Route::put('/minha-senha', [PasswordController::class, 'update'])->name('password.update');

    Route::middleware('can:manage-users')->prefix('seguranca/usuarios')->name('security.users.')->group(function (): void {
        Route::get('/', [UserController::class, 'index'])->name('index');
        Route::post('/', [UserController::class, 'store'])->name('store');
        Route::patch('/{user}', [UserController::class, 'update'])->name('update');
        Route::patch('/{user}/desativar', [UserController::class, 'deactivate'])->name('deactivate');
        Route::patch('/{user}/ativar', [UserController::class, 'activate'])->name('activate');
        Route::put('/{user}/senha', [UserController::class, 'resetPassword'])->name('password');
    });

    Route::get('/opcoes/{source}', AutocompleteController::class)->name('autocomplete.options');
    Route::view('/', 'dashboard')->name('dashboard');
    Route::patch('/categorias/{category}/ativar', [CategoryController::class, 'activate'])->name('categories.activate');
    Route::patch('/categorias/{category}/desativar', [CategoryController::class, 'deactivate'])->name('categories.deactivate');
    Route::resource('categorias', CategoryController::class)
        ->parameters(['categorias' => 'category'])
        ->names('categories')
        ->except(['show', 'create']);
    Route::get('/produtos/motivos-de-ajuste', [StockAdjustmentReasonController::class, 'index'])->name('products.reasons.index');
    Route::post('/produtos/motivos-de-ajuste', [StockAdjustmentReasonController::class, 'store'])->name('products.reasons.store');
    Route::post('/produtos/{product}/movimentacoes', [StockMovementController::class, 'store'])->name('products.movements.store');
    Route::resource('produtos', ProductController::class)
        ->parameters(['produtos' => 'product'])
        ->names('products');
    Route::get('/clientes/{customer}/pagamentos/previa', [CustomerPaymentController::class, 'preview'])->name('customers.payments.preview');
    Route::post('/clientes/{customer}/pagamentos', [CustomerPaymentController::class, 'store'])->name('customers.payments.store');
    Route::resource('clientes', CustomerController::class)
        ->parameters(['clientes' => 'customer'])
        ->names('customers')
        ->except('destroy');
    Route::patch('/fornecedores/{supplier}/ativar', [SupplierController::class, 'activate'])->name('suppliers.activate');
    Route::resource('fornecedores', SupplierController::class)
        ->parameters(['fornecedores' => 'supplier'])
        ->names('suppliers')
        ->except('show');
    Route::post('/compras/{purchase}/confirmar', [PurchaseController::class, 'confirm'])->name('purchases.confirm');
    Route::post('/compras/{purchase}/cancelar', [PurchaseController::class, 'cancel'])->name('purchases.cancel');
    Route::resource('compras', PurchaseController::class)
        ->parameters(['compras' => 'purchase'])
        ->names('purchases')
        ->only(['index', 'create', 'store', 'show']);
    Route::permanentRedirect('/estoque', '/produtos');
    Route::permanentRedirect('/estoque/motivos', '/produtos/motivos-de-ajuste');
    Route::permanentRedirect('/estoque/{product}', '/produtos/{product}')->whereNumber('product');
    Route::get('/vendas/parcelamento/previa', [SaleController::class, 'installmentPreview'])->name('sales.installments.preview');
    Route::get('/vendas/{sale}/pagamentos/previa', [CustomerPaymentController::class, 'salePreview'])->name('sales.payments.preview');
    Route::post('/vendas/{sale}/pagamentos', [SalePaymentController::class, 'store'])->name('sales.payments.store');
    Route::resource('vendas', SaleController::class)
        ->parameters(['vendas' => 'sale'])
        ->names('sales')
        ->only(['index', 'create', 'store', 'show']);
    Route::post('/sair', [SessionController::class, 'destroy'])->name('logout');
});
