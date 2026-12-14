<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\StockAdjustmentReason;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class PurchaseTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_guests_cannot_access_or_confirm_purchases(): void
    {
        $this->get(route('purchases.index'))->assertRedirectToRoute('login');
        $this->post(route('purchases.store'))->assertRedirectToRoute('login');
        $this->post(route('purchases.confirm', 1))->assertRedirectToRoute('login');
        $this->post(route('purchases.cancel', 1))->assertRedirectToRoute('login');
    }

    public function test_purchase_form_displays_even_without_suppliers_categories_or_products(): void
    {
        $this->actingAs(User::factory()->create())->get(route('purchases.create'))->assertOk()
            ->assertSee('Registrar compra')
            ->assertSee('Cadastre ou ative um fornecedor')
            ->assertSee('Cadastrar novo produto')
            ->assertSee('Cadastrar categoria')
            ->assertSee('Fornecedor <span aria-hidden="true" class="text-red-700">*</span>', false);
    }

    public function test_registering_a_purchase_preserves_costs_and_updates_stock_immediately(): void
    {
        $user = User::factory()->create();
        $supplier = Supplier::factory()->create(['name' => 'Distribuidora Norte']);
        $rice = Product::factory()->create(['name' => 'Arroz', 'stock_quantity' => 2, 'average_cost' => '10.0000']);
        $beans = Product::factory()->create(['name' => 'Feijão']);

        $this->actingAs($user)->get(route('purchases.create'))->assertOk()
            ->assertSee('<select name="supplier_id"', false)
            ->assertSee('data-product-select', false)
            ->assertSee('Distribuidora Norte')->assertSee('Arroz');

        $response = $this->post(route('purchases.store'), [
            'supplier_id' => $supplier->id,
            'purchased_on' => '2026-11-24',
            'items' => [
                ['product_id' => $rice->id, 'sale_price' => $rice->sale_price, 'quantity' => 3, 'unit_cost' => '20.00', 'discount' => '6.00'],
                ['product_id' => $beans->id, 'sale_price' => $beans->sale_price, 'quantity' => 2, 'unit_cost' => '7.25'],
            ],
        ]);
        $purchase = Purchase::query()->sole();

        $response->assertRedirectToRoute('purchases.show', $purchase);
        $this->assertDatabaseHas('purchases', [
            'id' => $purchase->id, 'status' => Purchase::Confirmed, 'total' => '68.50', 'user_id' => $user->id,
        ]);
        $this->assertDatabaseHas('purchase_items', [
            'purchase_id' => $purchase->id, 'product_id' => $rice->id, 'unit_cost' => '20.00', 'discount' => '6.00', 'total' => '54.00',
        ]);
        $this->get(route('purchases.index'))->assertOk()->assertSee('Distribuidora Norte')->assertDontSeeText('Status');
        $this->get(route('purchases.show', $purchase))->assertOk()->assertSee('R$ 68,50')->assertDontSeeText('Status');
        $this->assertDatabaseHas('products', ['id' => $rice->id, 'stock_quantity' => 5, 'average_cost' => '14.8000']);
        $this->assertDatabaseHas('products', ['id' => $beans->id, 'stock_quantity' => 2, 'average_cost' => '7.2500']);
        $this->assertDatabaseHas('stock_movements', [
            'product_id' => $rice->id, 'quantity_delta' => 3, 'unit_cost' => '18.0000', 'user_id' => $user->id,
        ]);
        $this->assertDatabaseCount('stock_movements', 2);

        $this->post(route('purchases.confirm', $purchase))->assertRedirectToRoute('purchases.show', $purchase);
        $this->assertDatabaseCount('stock_movements', 2);
    }

    public function test_cancelling_a_pending_purchase_prevents_confirmation_and_stock_entry(): void
    {
        $purchase = Purchase::factory()->create();
        $product = Product::factory()->create();

        $purchase->items()->create([
            'product_id' => $product->id, 'quantity' => 5, 'unit_cost' => '10.00', 'discount' => '0.00', 'total' => '50.00',
        ]);

        $this->actingAs(User::factory()->create())
            ->post(route('purchases.cancel', $purchase))->assertRedirectToRoute('purchases.show', $purchase);
        $this->from(route('purchases.show', $purchase))
            ->post(route('purchases.confirm', $purchase))
            ->assertRedirectToRoute('purchases.show', $purchase)
            ->assertSessionHasErrors('purchase');

        $this->assertDatabaseHas('purchases', ['id' => $purchase->id, 'status' => Purchase::Cancelled]);
        $this->assertDatabaseHas('products', ['id' => $product->id, 'stock_quantity' => 0]);
        $this->assertDatabaseEmpty('stock_movements');
    }

    public function test_reversing_a_confirmed_purchase_records_only_one_linked_exit(): void
    {
        $product = Product::factory()->create(['stock_quantity' => 2, 'average_cost' => '10.0000']);
        $supplier = Supplier::factory()->create();
        $user = User::factory()->create();

        $this->actingAs($user)->post(route('purchases.store'), [
            'supplier_id' => $supplier->id,
            'purchased_on' => '2026-11-24',
            'items' => [['product_id' => $product->id, 'sale_price' => $product->sale_price, 'quantity' => 3, 'unit_cost' => '20.00']],
        ])->assertRedirect();

        $purchase = Purchase::query()->sole();
        $item = $purchase->items()->sole();

        $this->get(route('purchases.show', $purchase))->assertOk()->assertSee('Estornar compra');
        $this->post(route('purchases.cancel', $purchase))->assertRedirectToRoute('purchases.show', $purchase);
        $this->post(route('purchases.cancel', $purchase))->assertRedirectToRoute('purchases.show', $purchase);

        $this->assertDatabaseHas('purchases', ['id' => $purchase->id, 'status' => Purchase::Cancelled]);
        $this->assertDatabaseHas('products', ['id' => $product->id, 'stock_quantity' => 2, 'average_cost' => '16.0000']);
        $this->assertDatabaseHas('stock_movements', [
            'purchase_item_id' => $item->id, 'user_id' => $user->id, 'type' => StockMovement::PurchaseReversal,
            'quantity_delta' => -3, 'unit_cost' => '16.0000',
        ]);
        $this->assertDatabaseCount('stock_movements', 2);
        $this->get(route('products.show', $product))->assertOk()->assertSee('Estorno de compra');
    }

    public function test_reversal_without_enough_stock_preserves_the_entire_purchase_and_all_balances(): void
    {
        $firstProduct = Product::factory()->create();
        $secondProduct = Product::factory()->create(['name' => 'Feijão']);
        $supplier = Supplier::factory()->create();

        $this->actingAs(User::factory()->create())->post(route('purchases.store'), [
            'supplier_id' => $supplier->id,
            'purchased_on' => '2026-11-24',
            'items' => [
                ['product_id' => $firstProduct->id, 'sale_price' => $firstProduct->sale_price, 'quantity' => 3, 'unit_cost' => '10.00'],
                ['product_id' => $secondProduct->id, 'sale_price' => $secondProduct->sale_price, 'quantity' => 5, 'unit_cost' => '10.00'],
            ],
        ])->assertRedirect();

        $purchase = Purchase::query()->sole();

        $this->post(route('products.movements.store', $secondProduct), [
            'type' => StockMovement::ManualExit,
            'quantity' => 1,
            'reason_id' => StockAdjustmentReason::factory()->create()->id,
        ])
            ->assertRedirectToRoute('products.show', $secondProduct);
        $this->from(route('purchases.show', $purchase))
            ->post(route('purchases.cancel', $purchase))
            ->assertRedirectToRoute('purchases.show', $purchase)
            ->assertSessionHasErrors(['purchase' => 'Estoque insuficiente para estornar o produto Feijão.']);

        $this->assertDatabaseHas('purchases', ['id' => $purchase->id, 'status' => Purchase::Confirmed]);
        $this->assertDatabaseHas('products', ['id' => $firstProduct->id, 'stock_quantity' => 3]);
        $this->assertDatabaseHas('products', ['id' => $secondProduct->id, 'stock_quantity' => 4]);
        $this->assertDatabaseMissing('stock_movements', ['type' => StockMovement::PurchaseReversal]);
    }

    public function test_purchase_can_create_the_first_product_with_stock(): void
    {
        $user = User::factory()->create();
        $supplier = Supplier::factory()->create();
        $category = Category::factory()->create(['name' => 'Mercearia']);

        $this->actingAs($user)->get(route('purchases.create'))->assertOk()
            ->assertSee('Cadastrar novo produto')
            ->assertSee('data-new-product-field="category_id"', false)
            ->assertSee('Mercearia');

        $response = $this->post(route('purchases.store'), [
            'supplier_id' => $supplier->id,
            'purchased_on' => '2026-11-24',
            'items' => [
                [
                    'new_product' => [
                        'name' => 'Farinha',
                        'category_id' => $category->id,
                        'sale_price' => '12.50',
                        'barcode' => '0012345',
                    ],
                    'quantity' => 4,
                    'unit_cost' => '8.00',
                ],
            ],
        ]);
        $purchase = Purchase::query()->sole();
        $product = Product::query()->sole();

        $response->assertRedirectToRoute('purchases.show', $purchase);
        $this->assertDatabaseHas('products', [
            'id' => $product->id,
            'name' => 'Farinha',
            'category_id' => $category->id,
            'supplier_id' => $supplier->id,
            'sale_price' => '12.50',
            'barcode' => '0012345',
            'stock_quantity' => 4,
            'average_cost' => '8.0000',
        ]);
        $this->assertDatabaseHas('purchase_items', ['purchase_id' => $purchase->id, 'product_id' => $product->id]);
        $this->assertDatabaseHas('stock_movements', ['product_id' => $product->id, 'quantity_delta' => 4]);
    }

    public function test_the_sale_price_informed_on_the_purchase_becomes_the_product_price(): void
    {
        $supplier = Supplier::factory()->create();
        $repriced = Product::factory()->create(['sale_price' => '10.00']);
        $unchanged = Product::factory()->create(['sale_price' => '7.50']);

        $this->actingAs(User::factory()->create())->post(route('purchases.store'), [
            'supplier_id' => $supplier->id,
            'purchased_on' => '2026-11-24',
            'items' => [
                ['product_id' => $repriced->id, 'sale_price' => '12.90', 'quantity' => 2, 'unit_cost' => '6.00'],
                ['product_id' => $unchanged->id, 'sale_price' => '7.5', 'quantity' => 1, 'unit_cost' => '4.00'],
            ],
        ])->assertSessionHasNoErrors();

        $this->assertSame('12.90', $repriced->fresh()->sale_price);
        $this->assertSame('7.50', $unchanged->fresh()->sale_price);
        $this->assertSame('6.0000', $repriced->fresh()->average_cost);
        $this->assertDatabaseHas('purchase_items', ['product_id' => $repriced->id, 'unit_cost' => '6.00']);
    }

    public function test_item_discount_can_be_given_in_percent_of_the_gross_cost(): void
    {
        $supplier = Supplier::factory()->create();
        $tenPercent = Product::factory()->create(['sale_price' => '20.00']);
        $roundedPercent = Product::factory()->create(['sale_price' => '9.00']);
        $inReais = Product::factory()->create(['sale_price' => '9.00']);

        $this->actingAs(User::factory()->create())->post(route('purchases.store'), [
            'supplier_id' => $supplier->id,
            'purchased_on' => '2026-11-24',
            'items' => [
                ['product_id' => $tenPercent->id, 'sale_price' => '20.00', 'quantity' => 3, 'unit_cost' => '10.00', 'discount' => '10', 'discount_type' => 'percent'],
                ['product_id' => $roundedPercent->id, 'sale_price' => '9.00', 'quantity' => 7, 'unit_cost' => '3.33', 'discount' => '12.5', 'discount_type' => 'percent'],
                ['product_id' => $inReais->id, 'sale_price' => '9.00', 'quantity' => 2, 'unit_cost' => '5.00', 'discount' => '4.00', 'discount_type' => 'amount'],
            ],
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('purchase_items', ['product_id' => $tenPercent->id, 'discount' => '3.00', 'total' => '27.00']);
        $this->assertDatabaseHas('purchase_items', ['product_id' => $roundedPercent->id, 'discount' => '2.91', 'total' => '20.40']);
        $this->assertDatabaseHas('purchase_items', ['product_id' => $inReais->id, 'discount' => '4.00', 'total' => '6.00']);
        $this->assertSame('9.0000', $tenPercent->fresh()->average_cost);
        $this->assertSame('53.40', Purchase::query()->sole()->total);
    }

    public function test_percent_discounts_are_limited_to_the_whole_cost(): void
    {
        $supplier = Supplier::factory()->create();
        $product = Product::factory()->create(['sale_price' => '10.00']);
        $item = ['product_id' => $product->id, 'sale_price' => '10.00', 'quantity' => 2, 'unit_cost' => '5.00'];

        $this->actingAs(User::factory()->create())
            ->from(route('purchases.create'))
            ->post(route('purchases.store'), [
                'supplier_id' => $supplier->id,
                'purchased_on' => '2026-11-24',
                'items' => [[...$item, 'discount' => '100.01', 'discount_type' => 'percent']],
            ])->assertRedirectToRoute('purchases.create')
            ->assertSessionHasErrors(['items.0.discount' => 'O desconto em porcentagem deve ser de até 100%.']);

        $this->post(route('purchases.store'), [
            'supplier_id' => $supplier->id,
            'purchased_on' => '2026-11-24',
            'items' => [[...$item, 'discount' => '5', 'discount_type' => 'fraction']],
        ])->assertSessionHasErrors(['items.0.discount_type' => 'Escolha se o desconto é em reais ou em porcentagem.']);

        $this->assertDatabaseEmpty('purchases');
        $form = $this->followingRedirects()->post(route('purchases.store'), [
            'supplier_id' => $supplier->id,
            'purchased_on' => '2026-11-24',
            'items' => [[...$item, 'discount' => '150', 'discount_type' => 'percent']],
        ])->assertOk()->assertSee('value="150"', false)->getContent();
        $this->assertMatchesRegularExpression('/name="items\[0\]\[discount\]"[^>]+max="100"/', $form);
        $this->assertMatchesRegularExpression('/value="percent"\s+aria-label="Em porcentagem"\s+checked/', $form);

        $this->post(route('purchases.store'), [
            'supplier_id' => $supplier->id,
            'purchased_on' => '2026-11-24',
            'items' => [[...$item, 'discount' => '100', 'discount_type' => 'percent']],
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('purchase_items', ['product_id' => $product->id, 'discount' => '10.00', 'total' => '0.00']);
    }

    public function test_existing_products_require_a_valid_sale_price(): void
    {
        $supplier = Supplier::factory()->create();
        $product = Product::factory()->create(['sale_price' => '10.00']);
        $item = ['product_id' => $product->id, 'quantity' => 1, 'unit_cost' => '5.00'];

        $this->actingAs(User::factory()->create())
            ->from(route('purchases.create'))
            ->post(route('purchases.store'), [
                'supplier_id' => $supplier->id,
                'purchased_on' => '2026-11-24',
                'items' => [$item, [...$item, 'product_id' => Product::factory()->create()->id, 'sale_price' => '1.234']],
            ])->assertRedirectToRoute('purchases.create')
            ->assertSessionHasErrors([
                'items.0.sale_price' => 'Informe o preço de venda do produto.',
                'items.1.sale_price' => 'Informe um preço de venda válido, com até duas casas decimais.',
            ]);

        $this->assertDatabaseEmpty('purchases');
        $this->assertSame('10.00', $product->fresh()->sale_price);
    }

    public function test_invalid_new_product_preserves_form_values_without_creating_records(): void
    {
        $supplier = Supplier::factory()->create();
        Category::factory()->create();

        $this->actingAs(User::factory()->create())
            ->from(route('purchases.create'))
            ->followingRedirects()
            ->post(route('purchases.store'), [
                'supplier_id' => $supplier->id,
                'purchased_on' => '2026-11-24',
                'items' => [
                    [
                        'new_product' => ['name' => 'Farinha', 'category_id' => 999],
                        'quantity' => 4,
                        'unit_cost' => '8.00',
                    ],
                ],
            ])->assertOk()
            ->assertSee('Selecione uma categoria ativa para o novo produto.')
            ->assertSee('Informe um preço de venda válido para o novo produto')
            ->assertSee('value="Farinha"', false);

        $this->assertDatabaseEmpty('purchases');
        $this->assertDatabaseEmpty('products');
    }

    public function test_new_products_in_a_purchase_cannot_repeat_a_barcode(): void
    {
        $supplier = Supplier::factory()->create();
        $existing = Product::factory()->create(['barcode' => '7891234567895']);
        $newProduct = fn (string $name, string $barcode): array => [
            'new_product' => ['name' => $name, 'category_id' => $existing->category_id, 'sale_price' => '5.00', 'barcode' => $barcode],
            'quantity' => 1,
            'unit_cost' => '2.00',
        ];

        $this->actingAs(User::factory()->create())
            ->from(route('purchases.create'))
            ->post(route('purchases.store'), [
                'supplier_id' => $supplier->id,
                'purchased_on' => '2026-11-24',
                'items' => [$newProduct('Sal', '7891234567895'), $newProduct('Açúcar', '111'), $newProduct('Café', '111')],
            ])->assertRedirectToRoute('purchases.create')
            ->assertSessionHasErrors([
                'items.0.new_product.barcode' => 'Já existe um produto com este código de barras.',
                'items.1.new_product.barcode' => 'Informe códigos de barras diferentes para cada novo produto.',
                'items.2.new_product.barcode' => 'Informe códigos de barras diferentes para cada novo produto.',
            ]);

        $this->assertDatabaseEmpty('purchases');
        $this->assertDatabaseCount('products', 1);
    }

    public function test_stock_failure_rolls_back_the_purchase_its_new_product_and_price_changes(): void
    {
        $supplier = Supplier::factory()->create();
        $category = Category::factory()->create();
        $fullProduct = Product::factory()->create(['stock_quantity' => 2147483647, 'sale_price' => '10.00']);

        $this->actingAs(User::factory()->create())
            ->from(route('purchases.create'))
            ->post(route('purchases.store'), [
                'supplier_id' => $supplier->id,
                'purchased_on' => '2026-11-24',
                'items' => [
                    [
                        'new_product' => ['name' => 'Farinha', 'category_id' => $category->id, 'sale_price' => '12.50'],
                        'quantity' => 4,
                        'unit_cost' => '8.00',
                    ],
                    ['product_id' => $fullProduct->id, 'sale_price' => '19.90', 'quantity' => 1, 'unit_cost' => '5.00'],
                ],
            ])
            ->assertRedirectToRoute('purchases.create')
            ->assertSessionHasErrors(['purchase' => 'O saldo de estoque ultrapassaria o limite permitido.']);

        $this->assertDatabaseCount('products', 1);
        $this->assertDatabaseHas('products', ['id' => $fullProduct->id, 'stock_quantity' => 2147483647, 'sale_price' => '10.00']);
        $this->assertDatabaseEmpty('purchases');
        $this->assertDatabaseEmpty('purchase_items');
        $this->assertDatabaseEmpty('stock_movements');
    }

    public function test_excessive_discounts_do_not_create_a_purchase(): void
    {
        $supplier = Supplier::factory()->create();
        $product = Product::factory()->create();

        $this->actingAs(User::factory()->create())
            ->from(route('purchases.create'))
            ->followingRedirects()
            ->post(route('purchases.store'), [
                'supplier_id' => $supplier->id,
                'purchased_on' => '2026-11-24',
                'items' => [['product_id' => $product->id, 'sale_price' => $product->sale_price, 'quantity' => 2, 'unit_cost' => '5.00', 'discount' => '10.01']],
            ])->assertOk()
            ->assertSee('O desconto não pode ultrapassar o subtotal do item.')
            ->assertSee('value="10.01"', false);
        $this->assertDatabaseEmpty('purchases');
        $this->assertDatabaseEmpty('purchase_items');
    }
}
