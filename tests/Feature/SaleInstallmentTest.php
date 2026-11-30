<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleInstallment;
use App\Models\User;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class SaleInstallmentTest extends TestCase
{
    use LazilyRefreshDatabase;

    private Customer $customer;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-30 12:00:00'));
        $this->customer = Customer::factory()->create();
        $this->product = Product::factory()->create(['stock_quantity' => 100, 'sale_price' => '100.00']);
        $this->actingAs(User::factory()->create());
    }

    public function test_sale_without_installments_keeps_working_as_before(): void
    {
        $this->sell(6, ['installment_plan' => '0', 'installment_count' => '5', 'down_payment' => '100.00'])
            ->assertSessionHasNoErrors();

        $sale = Sale::query()->sole();
        $this->assertSame('600.00', $sale->total);
        $this->assertFalse($sale->hasInstallments());
        $this->assertDatabaseEmpty('sale_installments');
        $this->assertDatabaseEmpty('payments');
        $this->get(route('sales.show', $sale))->assertOk()->assertDontSeeText('Parcelas')->assertSeeTextInOrder(['Pendente', 'Saldo em aberto', 'R$ 600,00']);
    }

    public function test_sale_in_installments_without_down_payment_splits_the_whole_total(): void
    {
        $this->sell(6, $this->plan(count: 3, firstDueOn: '2026-12-10'))->assertSessionHasNoErrors();

        $sale = Sale::query()->sole();
        $this->assertSame([
            [1, '2026-12-10', '200.00'], [2, '2027-01-10', '200.00'], [3, '2027-02-10', '200.00'],
        ], $this->schedule($sale));
        $this->assertDatabaseEmpty('payments');
        $this->assertSame('600.00', (string) $sale->loadSum('paymentAllocations as paid_total', 'amount')->outstandingAmount());
    }

    public function test_down_payment_is_a_real_payment_and_only_the_remaining_balance_is_split(): void
    {
        $this->sell(6, $this->plan(count: 5, firstDueOn: '2026-12-10', downPayment: '100.00', method: 'pix'))->assertSessionHasNoErrors();

        $sale = Sale::query()->sole();
        $this->assertSame([
            [1, '2026-12-10', '100.00'], [2, '2027-01-10', '100.00'], [3, '2027-02-10', '100.00'], [4, '2027-03-10', '100.00'], [5, '2027-04-10', '100.00'],
        ], $this->schedule($sale));
        $payment = Payment::query()->sole();
        $this->assertSame(['100.00', 'pix', '2026-11-30'], [$payment->amount, $payment->method, $payment->paid_on->toDateString()]);
        $this->assertDatabaseHas('payment_allocations', ['payment_id' => $payment->id, 'sale_id' => $sale->id, 'sale_installment_id' => null, 'amount' => '100.00']);

        $this->get(route('sales.show', $sale))->assertOk()
            ->assertSeeText('Parcelada em 5x')
            ->assertSeeTextInOrder(['Valor pago', 'R$ 100,00', 'Saldo em aberto', 'R$ 500,00'])
            ->assertSeeTextInOrder(['Parcelas', '1/5', '10/12/2026', 'R$ 100,00', 'R$ 0,00', 'R$ 100,00', 'A vencer'])
            ->assertSeeTextInOrder(['5/5', '10/04/2027'])
            ->assertSeeTextInOrder(['Destino', 'Entrada', 'R$ 100,00']);
    }

    public function test_discount_is_taken_off_before_the_split(): void
    {
        $this->sell(3, $this->plan(count: 2, firstDueOn: '2026-12-15', downPayment: '50.00', method: 'cash') + ['discount' => '30.00'])
            ->assertSessionHasNoErrors();

        $sale = Sale::query()->sole();
        $this->assertSame(['300.00', '30.00', '270.00'], [$sale->subtotal, $sale->discount, $sale->total]);
        $this->assertSame([[1, '2026-12-15', '110.00'], [2, '2027-01-15', '110.00']], $this->schedule($sale));
    }

    public function test_rounding_difference_goes_to_the_last_installment_and_the_sum_is_exact(): void
    {
        $this->sell(1, $this->plan(count: 3, firstDueOn: '2026-12-01'))->assertSessionHasNoErrors();

        $sale = Sale::query()->sole();
        $this->assertSame(['33.33', '33.33', '33.34'], array_column($this->schedule($sale), 2));

        $schedule = SaleInstallment::schedule(BigDecimal::of('1000.00'), 7, CarbonImmutable::parse('2026-12-01'));
        $amounts = array_map(fn (array $installment): string => (string) $installment['amount'], $schedule);
        $this->assertSame(['142.85', '142.85', '142.85', '142.85', '142.85', '142.85', '142.90'], $amounts);
        $this->assertTrue(array_reduce($schedule, fn (BigDecimal $sum, array $installment): BigDecimal => $sum->plus($installment['amount']), BigDecimal::zero())->isEqualTo('1000.00'));
    }

    public function test_due_dates_keep_the_chosen_day_and_fall_back_to_the_end_of_shorter_months(): void
    {
        $dates = fn (string $first, int $count): array => array_map(
            fn (array $installment): string => $installment['due_on']->toDateString(),
            SaleInstallment::schedule(BigDecimal::of('400.00'), $count, CarbonImmutable::parse($first)),
        );

        $this->assertSame(['2027-01-31', '2027-02-28', '2027-03-31', '2027-04-30'], $dates('2027-01-31', 4));
        $this->assertSame(['2027-12-31', '2028-01-31', '2028-02-29', '2028-03-31'], $dates('2027-12-31', 4));
        $this->assertSame(['2027-01-30', '2027-02-28', '2027-03-30'], $dates('2027-01-30', 3));
    }

    public function test_invalid_installment_plans_are_rejected_without_writing_anything(): void
    {
        $cases = [
            'installment_count' => $this->plan(count: 1, firstDueOn: '2026-12-10'),
            'down_payment' => $this->plan(count: 2, firstDueOn: '2026-12-10', downPayment: '600.00', method: 'credit_card'),
            'down_payment_method' => $this->plan(count: 2, firstDueOn: '2026-12-10', downPayment: '100.00'),
            'first_due_on' => $this->plan(count: 2, firstDueOn: '2026-11-01'),
        ];

        foreach ($cases as $field => $plan) {
            $this->sell(6, $plan)->assertSessionHasErrors($field);
        }
        $this->sell(6, $this->plan(count: 2, firstDueOn: '2026-12-10', downPayment: '700.00', method: 'pix'))
            ->assertSessionHasErrors(['down_payment' => 'A entrada deve ser menor que o total da venda para que haja saldo a parcelar.']);
        $this->sell(1, $this->plan(count: 2, firstDueOn: '2026-12-10') + ['discount' => '100.00'])
            ->assertSessionHasErrors(['installment_plan' => 'Não há saldo devedor para parcelar nesta venda.']);
        $this->post(route('sales.store'), ['sold_on' => '2026-11-30', 'items' => [['product_id' => $this->product->id, 'quantity' => 1]]] + $this->plan(count: 2, firstDueOn: '2026-12-10'))
            ->assertSessionHasErrors('customer_id');

        $this->assertDatabaseEmpty('sales');
        $this->assertDatabaseEmpty('sale_installments');
        $this->assertDatabaseEmpty('payments');
        $this->assertSame(100, $this->product->fresh()->stock_quantity);
    }

    public function test_repeated_submission_records_the_sale_its_installments_and_down_payment_once(): void
    {
        $form = $this->plan(count: 2, firstDueOn: '2026-12-10', downPayment: '100.00', method: 'pix') + ['submission_token' => (string) Str::uuid()];

        $this->sell(3, $form)->assertSessionHasNoErrors();
        $this->sell(3, $form)->assertRedirectToRoute('sales.show', Sale::query()->sole());

        $this->assertDatabaseCount('sales', 1);
        $this->assertDatabaseCount('sale_installments', 2);
        $this->assertDatabaseCount('payments', 1);
        $this->assertSame(97, $this->product->fresh()->stock_quantity);
    }

    public function test_preview_uses_the_same_schedule_as_the_registration_and_never_writes(): void
    {
        $query = ['items' => [['product_id' => $this->product->id, 'quantity' => 6]], 'sold_on' => '2026-11-30', 'down_payment' => '100.00', 'down_payment_method' => 'pix', 'installment_count' => '5', 'first_due_on' => '2026-12-10'];

        $this->get(route('sales.installments.preview', $query))->assertOk()
            ->assertSeeTextInOrder(['Total da venda', 'R$ 600,00', 'Entrada', 'R$ 100,00', 'Saldo restante', 'R$ 500,00', 'Valor da parcela', '5x', 'R$ 100,00'])
            ->assertSeeTextInOrder(['1/5', '10/12/2026', 'R$ 100,00', '2/5', '10/01/2027', '5/5', '10/04/2027', 'R$ 100,00']);
        $this->get(route('sales.installments.preview', ['down_payment' => '700.00', 'installment_count' => '2'] + $query))->assertOk()
            ->assertSeeText('A entrada deve ser menor que o total da venda');
        $this->get(route('sales.installments.preview', ['items' => []] + $query))->assertOk()
            ->assertSeeText('Adicione os produtos da venda para calcular as parcelas.');

        $this->assertDatabaseEmpty('sales');
    }

    public function test_sale_form_offers_installments_turned_off_by_default(): void
    {
        $page = $this->get(route('sales.create'))->assertOk()
            ->assertSeeText('Parcelar?')
            ->assertSee('name="installment_plan" value="0" data-installment-toggle checked', false)
            ->assertSeeText('Parcelamento no cartão de crédito é recebido pela operadora')
            ->assertSee('name="submission_token"', false)
            ->getContent();

        $this->assertMatchesRegularExpression('/data-installment-fields\s+hidden\s*>/', $page);
        $this->assertDoesNotMatchRegularExpression('/name="installment_plan" value="1"[^>]*checked/', $page);
        $this->assertMatchesRegularExpression('/name="installment_count"[^>]*\sdisabled/', $page);
    }

    public function test_sale_form_keeps_the_chosen_option_after_a_validation_error(): void
    {
        $page = $this->from(route('sales.create'))->followingRedirects()
            ->post(route('sales.store'), ['customer_id' => $this->customer->id, 'sold_on' => '2026-11-30', 'items' => []] + $this->plan(count: 3, firstDueOn: '2026-12-10'))
            ->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/name="installment_plan" value="1"[^>]*checked/', $page);
        $this->assertDoesNotMatchRegularExpression('/name="installment_plan" value="0"[^>]*checked/', $page);
    }

    /** @return array<string, string> */
    private function plan(int $count, string $firstDueOn, ?string $downPayment = null, ?string $method = null): array
    {
        return array_filter([
            'installment_plan' => '1',
            'installment_count' => (string) $count,
            'first_due_on' => $firstDueOn,
            'down_payment' => $downPayment,
            'down_payment_method' => $method,
        ], fn (?string $value): bool => $value !== null);
    }

    /** @param array<string, string> $extra */
    private function sell(int $quantity, array $extra = []): TestResponse
    {
        return $this->post(route('sales.store'), [
            'customer_id' => $this->customer->id,
            'sold_on' => '2026-11-30',
            'items' => [['product_id' => $this->product->id, 'quantity' => $quantity]],
            ...$extra,
        ]);
    }

    /** @return list<array{0: int, 1: string, 2: string}> */
    private function schedule(Sale $sale): array
    {
        return $sale->installments()->get()->map(fn (SaleInstallment $installment): array => [$installment->number, $installment->due_on->toDateString(), $installment->amount])->all();
    }
}
