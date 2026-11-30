<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Payment;
use App\Models\Sale;
use App\Models\SaleInstallment;
use App\Models\User;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class InstallmentPaymentTest extends TestCase
{
    use LazilyRefreshDatabase;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-30 12:00:00'));
        $this->customer = Customer::factory()->create();
        $this->actingAs(User::factory()->create());
    }

    public function test_overdue_installments_come_first_then_open_sales_and_upcoming_installments_stay_untouched(): void
    {
        $saleTen = $this->installmentSale(['2026-11-10' => '150.00', '2026-12-10' => '150.00', '2027-01-10' => '150.00'], soldOn: '2026-10-10');
        $saleFifteen = $this->installmentSale(['2026-11-20' => '100.00', '2026-12-20' => '100.00', '2027-01-20' => '100.00', '2027-02-20' => '100.00'], soldOn: '2026-10-20');
        $saleTwenty = $this->sale('80.00');

        $this->preview(['amount' => '300.00'])->assertOk()
            ->assertSeeTextInOrder(['#'.$saleTen->id, 'Parcela 1/3', '10/11/2026', 'Vencida', 'R$ 150,00', 'R$ 150,00', 'R$ 0,00'])
            ->assertSeeTextInOrder(['#'.$saleFifteen->id, 'Parcela 1/4', '20/11/2026', 'Vencida', 'R$ 100,00', 'R$ 100,00', 'R$ 0,00'])
            ->assertSeeTextInOrder(['#'.$saleTwenty->id, 'Parcial', 'R$ 80,00', 'R$ 50,00', 'R$ 30,00'])
            ->assertDontSeeText('10/12/2026')
            ->assertDontSeeText('Antecipar parcelas futuras');

        $this->pay(['amount' => '300.00'])->assertSessionHasNoErrors();

        $this->assertLatestAllocations([
            [$saleTen->id, $this->installment($saleTen, 1)->id, '150.00'],
            [$saleFifteen->id, $this->installment($saleFifteen, 1)->id, '100.00'],
            [$saleTwenty->id, null, '50.00'],
        ]);
        $this->assertDatabaseCount('payments', 1);
        $this->assertSame('300.00', Payment::query()->sole()->amount);
    }

    public function test_installments_due_today_come_after_overdue_ones_and_before_open_sales(): void
    {
        $open = $this->sale('10.00');
        $dueToday = $this->installmentSale(['2026-11-30' => '40.00', '2026-12-30' => '40.00']);
        $overdue = $this->installmentSale(['2026-11-29' => '30.00', '2026-12-29' => '30.00']);

        $this->pay(['amount' => '75.00'])->assertSessionHasNoErrors();

        $this->assertLatestAllocations([
            [$overdue->id, $this->installment($overdue, 1)->id, '30.00'],
            [$dueToday->id, $this->installment($dueToday, 1)->id, '40.00'],
            [$open->id, null, '5.00'],
        ]);
        $this->get(route('sales.show', $dueToday))->assertOk()->assertSeeTextInOrder(['1/2', '30/11/2026', 'Paga', '2/2', '30/12/2026', 'A vencer']);
    }

    public function test_equal_due_dates_go_to_the_oldest_sale_then_the_lowest_id(): void
    {
        $newer = $this->installmentSale(['2026-11-15' => '50.00', '2026-12-15' => '50.00'], soldOn: '2026-10-20');
        $older = $this->installmentSale(['2026-11-15' => '50.00', '2026-12-15' => '50.00'], soldOn: '2026-10-01');

        $this->pay(['amount' => '70.00'])->assertSessionHasNoErrors();

        $this->assertLatestAllocations([
            [$older->id, $this->installment($older, 1)->id, '50.00'],
            [$newer->id, $this->installment($newer, 1)->id, '20.00'],
        ]);
    }

    public function test_open_sales_keep_the_smallest_balance_rule_between_themselves(): void
    {
        $this->installmentSale(['2026-12-10' => '100.00', '2027-01-10' => '100.00']);
        $large = $this->sale('300.00', '2026-11-01');
        $small = $this->sale('120.00', '2026-11-20');
        $tied = $this->sale('120.00', '2026-11-10');

        $this->pay(['amount' => '300.00'])->assertSessionHasNoErrors();

        $this->assertLatestAllocations([[$tied->id, null, '120.00'], [$small->id, null, '120.00'], [$large->id, null, '60.00']]);
    }

    public function test_anticipation_must_be_confirmed_and_then_goes_to_the_nearest_due_dates(): void
    {
        $open = $this->sale('50.00');
        $sale = $this->installmentSale(['2026-12-10' => '100.00', '2027-01-10' => '100.00', '2027-02-10' => '100.00']);

        $this->preview(['amount' => '180.00'])->assertOk()
            ->assertSeeTextInOrder(['R$ 50,00', 'vai para as contas vencidas e atuais.', 'R$ 130,00', 'restantes só podem antecipar parcelas futuras.'])
            ->assertSeeText('Antecipar parcelas futuras com o valor excedente')
            ->assertSeeTextInOrder(['ajuste o valor recebido para até', 'R$ 50,00'])
            ->assertDontSee('name="distribution_signature"', false);
        $this->pay(['amount' => '180.00'])->assertSessionHasErrors(['anticipate' => 'O valor supera as contas vencidas e atuais em R$ 130,00. Confirme a antecipação de parcelas futuras ou ajuste o valor recebido.']);
        $this->assertDatabaseEmpty('payments');

        $signature = $this->signatureFrom($this->preview(['amount' => '180.00', 'anticipate' => '1'])->assertOk()
            ->assertSeeTextInOrder(['R$ 50,00', 'vai para as contas vencidas e atuais.', 'R$ 130,00', 'antecipará parcelas futuras'])
            ->assertSeeTextInOrder(['Parcela 1/3', 'Antecipação', 'Paga', 'Parcela 2/3', 'Antecipação', 'Parcial', 'R$ 100,00', 'R$ 30,00', 'R$ 70,00']));
        $this->pay(['amount' => '180.00', 'anticipate' => '1', 'distribution_signature' => $signature])->assertSessionHasNoErrors();

        $this->assertLatestAllocations([
            [$open->id, null, '50.00'],
            [$sale->id, $this->installment($sale, 1)->id, '100.00'],
            [$sale->id, $this->installment($sale, 2)->id, '30.00'],
        ]);
    }

    public function test_payments_above_the_total_debt_are_rejected_even_with_anticipation(): void
    {
        $this->installmentSale(['2026-12-10' => '100.00', '2027-01-10' => '100.00']);
        $this->sale('50.00');

        $this->preview(['amount' => '250.01', 'anticipate' => '1'])->assertOk()->assertSeeText('O valor informado supera o saldo em aberto do cliente');
        $this->pay(['amount' => '250.01', 'anticipate' => '1'])->assertSessionHasErrors(['amount' => 'O pagamento não pode ultrapassar o saldo em aberto do cliente.']);
        $this->pay(['amount' => '250.00', 'anticipate' => '1'])->assertSessionHasNoErrors();

        $this->assertDatabaseCount('payments', 1);
        $this->get(route('customers.show', $this->customer))->assertOk()->assertSeeTextInOrder(['Saldo em aberto', 'R$ 0,00']);
    }

    public function test_specific_installment_can_be_paid_in_full_or_partially_without_touching_the_others(): void
    {
        $sale = $this->installmentSale(['2026-11-10' => '100.00', '2026-12-10' => '100.00', '2027-01-10' => '100.00']);
        $other = $this->sale('20.00');
        $third = $this->installment($sale, 3);

        $this->from(route('sales.show', $sale))->post(route('sales.payments.store', $sale), $this->details('100.00') + ['sale_installment_id' => $third->id])
            ->assertRedirect(route('sales.show', $sale))->assertSessionHasNoErrors();
        $this->post(route('sales.payments.store', $sale), $this->details('40.00') + ['sale_installment_id' => $this->installment($sale, 1)->id])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('payment_allocations', ['sale_id' => $sale->id, 'sale_installment_id' => $third->id, 'amount' => '100.00']);
        $this->assertDatabaseMissing('payment_allocations', ['sale_id' => $other->id]);
        $this->get(route('sales.show', $sale))->assertOk()
            ->assertSeeText('Pagamento registrado na parcela e saldo atualizado.')
            ->assertSeeTextInOrder(['Valor pago', 'R$ 140,00', 'Saldo em aberto', 'R$ 160,00'])
            ->assertSeeTextInOrder(['1/3', '10/11/2026', 'R$ 100,00', 'R$ 40,00', 'R$ 60,00', 'Vencida', 'Parcialmente paga'])
            ->assertSeeTextInOrder(['2/3', '10/12/2026', 'R$ 100,00', 'R$ 0,00', 'R$ 100,00', 'A vencer'])
            ->assertSeeTextInOrder(['3/3', '10/01/2027', 'R$ 100,00', 'R$ 100,00', 'R$ 0,00', 'Paga']);
    }

    public function test_specific_installment_payment_is_limited_to_its_balance_and_to_its_own_sale(): void
    {
        $sale = $this->installmentSale(['2026-12-10' => '100.00', '2027-01-10' => '100.00']);
        $otherSale = $this->installmentSale(['2026-12-10' => '100.00', '2027-01-10' => '100.00']);
        $first = $this->installment($sale, 1);

        $this->post(route('sales.payments.store', $sale), $this->details('100.01') + ['sale_installment_id' => $first->id])
            ->assertSessionHasErrors(['amount' => 'O pagamento não pode ultrapassar o saldo em aberto desta parcela.']);
        $this->post(route('sales.payments.store', $sale), $this->details('10.00') + ['sale_installment_id' => $this->installment($otherSale, 1)->id])
            ->assertSessionHasErrors(['sale_installment_id' => 'Selecione uma parcela desta venda.']);
        $this->post(route('sales.payments.store', $sale), $this->details('100.00') + ['sale_installment_id' => $first->id])->assertSessionHasNoErrors();
        $this->post(route('sales.payments.store', $sale), $this->details('1.00') + ['sale_installment_id' => $first->id])
            ->assertSessionHasErrors(['amount' => 'Esta parcela já está paga.']);

        $this->assertDatabaseCount('payments', 1);
    }

    public function test_sale_page_payment_settles_several_installments_of_that_sale_only_with_one_payment_record(): void
    {
        $sale = $this->installmentSale(['2026-11-10' => '100.00', '2026-11-30' => '100.00', '2026-12-30' => '100.00']);
        $olderDebt = $this->installmentSale(['2026-10-01' => '500.00', '2026-11-01' => '500.00'], soldOn: '2026-09-01');

        $this->get(route('sales.payments.preview', [$sale, 'amount' => '300.01', 'anticipate' => '1']))->assertOk()
            ->assertSeeText('O valor informado supera o saldo em aberto desta venda');
        $this->get(route('sales.payments.preview', [$sale, 'amount' => '250.00']))->assertOk()
            ->assertSeeTextInOrder(['R$ 200,00', 'vai para as contas vencidas e atuais.', 'R$ 50,00', 'restantes só podem antecipar parcelas futuras.'])
            ->assertDontSeeText('#'.$olderDebt->id);
        $this->get(route('sales.payments.preview', [$sale, 'amount' => '250.00', 'anticipate' => '1']))->assertOk()
            ->assertDontSeeText('supera')
            ->assertSeeTextInOrder(['Parcela 1/3', 'Parcela 2/3', 'Parcela 3/3', 'R$ 50,00']);
        $this->post(route('sales.payments.store', $sale), $this->details('250.00'))->assertSessionHasErrors('anticipate');
        $this->post(route('sales.payments.store', $sale), $this->details('250.00') + ['anticipate' => '1'])->assertSessionHasNoErrors();

        $payment = Payment::query()->sole();
        $this->assertSame('250.00', $payment->amount);
        $this->assertSame(['100.00', '100.00', '50.00'], $payment->allocations()->orderBy('id')->pluck('amount')->all());
        $this->assertDatabaseMissing('payment_allocations', ['sale_id' => $olderDebt->id]);
        $this->get(route('sales.show', $sale))->assertOk()
            ->assertSeeTextInOrder(['1 pagamento', 'Destino', 'Valor abatido nesta venda', (string) $payment->id, 'Parcela 1/3, Parcela 2/3, Parcela 3/3', 'R$ 250,00']);
        $this->get(route('customers.show', [$this->customer, 'secao' => 'pagamentos']))->assertOk()
            ->assertSeeTextInOrder(['Compra '.$sale->id, 'parcela 1', 'R$ 100,00', 'Compra '.$sale->id, 'parcela 3', 'R$ 50,00']);
    }

    public function test_sale_without_installments_page_payment_keeps_its_original_behaviour(): void
    {
        $sale = $this->sale('200.00');
        $this->installmentSale(['2026-11-01' => '50.00', '2026-12-01' => '50.00']);

        $this->get(route('sales.show', $sale))->assertOk()->assertDontSee('data-payment-distribution', false)->assertSee('data-payment-preview="200.00"', false);
        $this->post(route('sales.payments.store', $sale), $this->details('200.01'))
            ->assertSessionHasErrors(['amount' => 'O pagamento não pode ultrapassar o saldo em aberto desta venda.']);
        $this->post(route('sales.payments.store', $sale), $this->details('200.00'))->assertSessionHasNoErrors();

        $this->assertLatestAllocations([[$sale->id, null, '200.00']]);
    }

    public function test_manual_distribution_applies_the_chosen_amounts_including_future_installments(): void
    {
        $overdue = $this->installmentSale(['2026-11-01' => '100.00', '2026-12-01' => '100.00']);
        $open = $this->sale('60.00');
        $future = $this->installment($overdue, 2);
        $manual = fn (array $allocations): array => ['distribution_mode' => 'manual', 'allocations' => $allocations];

        $this->preview(['amount' => '90.00'] + $manual([$overdue->id.':'.$future->id => '50.00', $open->id.':0' => '30.00']))->assertOk()
            ->assertSeeText('A soma distribuída (R$ 80,00) precisa ser igual ao valor recebido (R$ 90,00).')
            ->assertDontSee('name="distribution_signature"', false);
        $this->pay(['amount' => '90.00'] + $manual([$overdue->id.':'.$future->id => '100.01']))
            ->assertSessionHasErrors(['allocations' => 'O valor aplicado na parcela 2/2 da venda #'.$overdue->id.' ultrapassa o saldo dela.']);
        $this->pay(['amount' => '90.00'] + $manual(['999:0' => '90.00']))->assertSessionHasErrors('allocations');
        $this->pay(['amount' => '90.00'] + $manual([]))->assertSessionHasErrors('allocations');
        $this->assertDatabaseEmpty('payments');

        $allocations = $manual([$overdue->id.':'.$future->id => '60.00', $open->id.':0' => '30.00', $overdue->id.':'.$this->installment($overdue, 1)->id => '']);
        $signature = $this->signatureFrom($this->preview(['amount' => '90.00'] + $allocations)->assertOk()
            ->assertSeeTextInOrder(['#'.$open->id, 'R$ 60,00', 'R$ 30,00', 'R$ 30,00', 'Parcela 2/2', 'R$ 100,00', 'R$ 60,00', 'R$ 40,00']));
        $this->pay(['amount' => '90.00', 'distribution_signature' => $signature] + $allocations)->assertSessionHasNoErrors();

        $this->assertLatestAllocations([[$open->id, null, '30.00'], [$overdue->id, $future->id, '60.00']]);
    }

    public function test_balances_changed_after_the_preview_require_a_new_confirmation(): void
    {
        $sale = $this->installmentSale(['2026-11-10' => '100.00', '2026-12-10' => '100.00']);
        $this->sale('100.00');
        $stale = $this->signatureFrom($this->preview(['amount' => '150.00']));

        $this->post(route('sales.payments.store', $sale), $this->details('30.00') + ['sale_installment_id' => $this->installment($sale, 1)->id])->assertSessionHasNoErrors();

        $this->pay(['amount' => '150.00', 'distribution_signature' => $stale])
            ->assertSessionHasErrors(['distribution_signature' => 'Os saldos das compras foram alterados por outra operação. Revise a nova distribuição e confirme o pagamento novamente.']);
        $this->assertDatabaseCount('payments', 1);

        $this->pay(['amount' => '150.00', 'distribution_signature' => $this->signatureFrom($this->preview(['amount' => '150.00']))])->assertSessionHasNoErrors();
        $this->assertLatestAllocations([[$sale->id, $this->installment($sale, 1)->id, '70.00'], [$this->customer->sales()->whereDoesntHave('installments')->sole()->id, null, '80.00']]);
    }

    public function test_repeated_submission_records_the_payment_and_its_destinations_once(): void
    {
        $sale = $this->installmentSale(['2026-11-10' => '100.00', '2026-12-10' => '100.00']);
        $form = $this->details('150.00') + ['anticipate' => '1'];

        $this->post(route('customers.payments.store', $this->customer), $form)->assertSessionHasNoErrors();
        $this->post(route('customers.payments.store', $this->customer), $form)->assertSessionHasNoErrors();

        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('payment_allocations', 2);
        $this->assertSame('50.00', (string) $sale->loadSum('paymentAllocations as paid_total', 'amount')->outstandingAmount());
    }

    public function test_removing_a_payment_restores_the_installment_and_sale_balances(): void
    {
        $sale = $this->installmentSale(['2026-11-10' => '100.00', '2026-12-10' => '100.00']);
        $this->pay(['amount' => '150.00', 'anticipate' => '1'])->assertSessionHasNoErrors();
        $payment = Payment::query()->sole();
        $this->assertSame([SaleInstallment::Paid], $this->installment($sale, 1)->statuses());

        $payment->allocations()->delete();
        $payment->delete();

        $this->assertSame(['0.00', '0.00'], $sale->installments()->withPaidTotal()->get()->map(fn (SaleInstallment $installment): string => (string) $installment->paidAmount())->all());
        $this->assertSame([SaleInstallment::Overdue], $this->installment($sale, 1)->statuses());
        $this->assertSame('200.00', (string) $sale->loadSum('paymentAllocations as paid_total', 'amount')->outstandingAmount());
        $this->get(route('customers.show', $this->customer))->assertOk()->assertSeeTextInOrder(['Saldo em aberto', 'R$ 200,00', 'Vencido', 'R$ 100,00']);
    }

    public function test_customer_profile_splits_the_debt_by_due_situation_and_lists_pending_installments(): void
    {
        $sale = $this->installmentSale(['2026-11-10' => '100.00', '2026-11-30' => '80.00', '2026-12-10' => '70.00', '2027-01-10' => '60.00'], downPayment: '40.00');
        $this->installmentSale(['2026-12-10' => '25.00', '2027-01-10' => '25.00']);
        $this->sale('45.00');
        $this->post(route('sales.payments.store', $sale), $this->details('30.00') + ['sale_installment_id' => $this->installment($sale, 1)->id])->assertSessionHasNoErrors();

        $this->get(route('customers.show', $this->customer))->assertOk()
            ->assertSeeTextInOrder(['Total comprado', 'R$ 445,00', 'Total pago', 'R$ 70,00', 'Saldo em aberto', 'R$ 375,00'])
            ->assertSeeTextInOrder(['Situação das contas', 'Vencido', 'R$ 70,00', 'Vence hoje', 'R$ 80,00', 'Compras não parceladas', 'R$ 45,00', 'Parcelas a vencer', 'R$ 180,00', 'Próximo vencimento', '30/11/2026', 'R$ 80,00'])
            ->assertSee('secao=parcelas', false);

        $this->get(route('customers.show', [$this->customer, 'secao' => 'parcelas']))->assertOk()
            ->assertSeeTextInOrder(['Parcelas pendentes', (string) $sale->id, '1/4', '10/11/2026', 'R$ 100,00', 'R$ 30,00', 'R$ 70,00', 'Vencida', 'Parcialmente paga'])
            ->assertSeeTextInOrder([(string) $sale->id, '2/4', '30/11/2026', 'Vence hoje'])
            ->assertSee('href="'.route('sales.show', $sale).'#sale-installments"', false);
    }

    public function test_installments_do_not_inflate_revenue_receipts_or_debt(): void
    {
        $sale = $this->installmentSale(['2026-11-10' => '150.00', '2026-12-10' => '150.00'], downPayment: '100.00');
        $plain = $this->sale('200.00');
        $this->pay(['amount' => '250.00', 'anticipate' => '1'])->assertSessionHasNoErrors();

        $this->assertSame('600.00', (string) Sale::query()->sum('total'));
        $this->assertSame(Payment::query()->sum('amount'), DB::table('payment_allocations')->sum('amount'));
        $this->assertSame('350.00', (string) Payment::query()->sum('amount'));
        $saleBalance = $sale->loadSum('paymentAllocations as paid_total', 'amount')->outstandingAmount();
        $installmentsBalance = $sale->installments()->withPaidTotal()->get()->reduce(fn ($sum, SaleInstallment $installment) => $sum->plus($installment->outstandingAmount()), BigDecimal::zero());
        $this->assertTrue($saleBalance->isEqualTo($installmentsBalance));

        $this->get(route('customers.show', $this->customer))->assertOk()
            ->assertSeeTextInOrder(['Total comprado', 'R$ 600,00', 'Total pago', 'R$ 350,00', 'Saldo em aberto', 'R$ 250,00', 'Vendas em aberto', '2']);
        $this->get(route('sales.index'))->assertOk()->assertSeeTextInOrder([(string) $plain->id, 'R$ 200,00', 'Parcialmente paga']);
    }

    public function test_cancelled_sales_drop_their_installments_and_sales_cannot_be_edited_or_deleted(): void
    {
        $cancelled = $this->installmentSale(['2026-11-10' => '100.00', '2026-12-10' => '100.00']);
        $cancelled->forceFill(['status' => 'cancelled'])->save();
        $sale = $this->installmentSale(['2026-11-10' => '50.00', '2026-12-10' => '50.00']);

        $this->post(route('sales.payments.store', $cancelled), $this->details('10.00') + ['sale_installment_id' => $this->installment($cancelled, 1)->id])
            ->assertSessionHasErrors(['amount' => 'Vendas canceladas não recebem pagamentos.']);
        $this->pay(['amount' => '100.00', 'anticipate' => '1'])->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('payment_allocations', ['sale_id' => $cancelled->id]);

        $this->put(route('sales.show', $sale), ['total' => '1.00'])->assertMethodNotAllowed();
        $this->patch(route('sales.show', $sale), ['total' => '1.00'])->assertMethodNotAllowed();
        $this->delete(route('sales.show', $sale))->assertMethodNotAllowed();
        $this->assertSame('100.00', $sale->fresh()->total);
    }

    public function test_customers_with_only_legacy_sales_see_the_previous_profile_and_rule(): void
    {
        $sale = $this->sale('100.00');
        Payment::factory()->create(['customer_id' => $this->customer->id, 'amount' => '30.00'])->allocations()->create(['sale_id' => $sale->id, 'amount' => '30.00']);

        $this->get(route('customers.show', $this->customer))->assertOk()
            ->assertSeeText('O pagamento será distribuído automaticamente, priorizando a quitação das compras com menor saldo em aberto.')
            ->assertDontSeeText('Situação das contas')
            ->assertDontSee('secao=parcelas', false);
        $this->get(route('customers.show', [$this->customer, 'secao' => 'parcelas']))->assertOk()->assertSeeText('Histórico de compras');
        $this->pay(['amount' => '70.00'])->assertSessionHasNoErrors();

        $this->assertLatestAllocations([[$sale->id, null, '70.00']]);
        $this->assertDatabaseEmpty('sale_installments');
    }

    public function test_installment_statuses_follow_the_date_and_the_payments(): void
    {
        $sale = $this->installmentSale(['2026-11-29' => '100.00', '2026-11-30' => '100.00', '2026-12-01' => '100.00']);
        $statuses = fn (): array => $sale->installments()->withPaidTotal()->get()->map->statuses()->all();

        $this->assertSame([[SaleInstallment::Overdue], [SaleInstallment::DueToday], [SaleInstallment::Upcoming]], $statuses());

        $this->post(route('sales.payments.store', $sale), $this->details('20.00') + ['sale_installment_id' => $this->installment($sale, 1)->id])->assertSessionHasNoErrors();
        $this->post(route('sales.payments.store', $sale), $this->details('100.00') + ['sale_installment_id' => $this->installment($sale, 3)->id])->assertSessionHasNoErrors();

        $this->assertSame([[SaleInstallment::Overdue, SaleInstallment::PartiallyPaid], [SaleInstallment::DueToday], [SaleInstallment::Paid]], $statuses());
        $this->travelTo(CarbonImmutable::parse('2026-12-01 12:00:00'));
        $this->assertSame([[SaleInstallment::Overdue, SaleInstallment::PartiallyPaid], [SaleInstallment::Overdue], [SaleInstallment::Paid]], $statuses());
    }

    /** @param array<string, string> $installments Due date => amount. */
    private function installmentSale(array $installments, string $soldOn = '2026-10-01', string $downPayment = '0.00'): Sale
    {
        $total = array_reduce($installments, fn (BigDecimal $sum, string $amount) => $sum->plus($amount), BigDecimal::of($downPayment));
        $sale = $this->sale((string) $total, $soldOn);
        $number = 0;
        foreach ($installments as $dueOn => $amount) {
            $sale->installments()->create(['number' => ++$number, 'due_on' => $dueOn, 'amount' => $amount]);
        }

        if ($downPayment !== '0.00') {
            Payment::factory()->create(['customer_id' => $this->customer->id, 'amount' => $downPayment])
                ->allocations()->create(['sale_id' => $sale->id, 'amount' => $downPayment]);
        }

        return $sale;
    }

    private function sale(string $total, string $soldOn = '2026-11-01'): Sale
    {
        return Sale::factory()->for($this->customer)->create(['sold_on' => $soldOn, 'subtotal' => $total, 'total' => $total])->fresh();
    }

    private function installment(Sale $sale, int $number): SaleInstallment
    {
        return $sale->installments()->where('number', $number)->withPaidTotal()->sole();
    }

    /** @param array<string, mixed> $query */
    private function preview(array $query): TestResponse
    {
        return $this->get(route('customers.payments.preview', [$this->customer, ...$query]));
    }

    /** @param array<string, mixed> $data */
    private function pay(array $data): TestResponse
    {
        return $this->post(route('customers.payments.store', $this->customer), $this->details($data['amount']) + $data);
    }

    /** @return array{submission_token: string, amount: string, paid_on: string, method: string} */
    private function details(string $amount): array
    {
        return ['submission_token' => (string) Str::uuid(), 'amount' => $amount, 'paid_on' => '2026-11-30', 'method' => 'pix'];
    }

    private function signatureFrom(TestResponse $response): string
    {
        preg_match('/name="distribution_signature" value="([0-9a-f]{40})"/', $response->getContent(), $matches);
        $this->assertNotEmpty($matches, 'A prévia deveria trazer a assinatura da distribuição.');

        return $matches[1];
    }

    /** @param list<array{0: int, 1: ?int, 2: string}> $expected */
    private function assertLatestAllocations(array $expected): void
    {
        $payment = Payment::query()->latest('id')->firstOrFail();
        $this->assertSame($expected, $payment->allocations()->orderBy('id')->get()
            ->map(fn ($allocation): array => [$allocation->sale_id, $allocation->sale_installment_id, $allocation->amount])->all());
    }
}
