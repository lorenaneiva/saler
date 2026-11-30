<?php

namespace App\Actions;

use App\Models\Customer;
use App\Models\Payment;
use App\Models\Sale;
use App\Models\SaleInstallment;
use App\Models\User;
use Brick\Math\BigDecimal;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Registers one payment and its destinations. The payment is a single financial entry; each destination
 * (a sale without installments, an installment or the down payment) is an allocation of part of it.
 * The scope decides where the money may go: the whole customer, one sale or one installment.
 */
class RegisterCustomerPayment
{
    public function __construct(private PlanPaymentDistribution $planDistribution) {}

    /**
     * @param  array{
     *     submission_token: string,
     *     amount: int|float|numeric-string,
     *     paid_on: string,
     *     method: string,
     *     notes?: ?string,
     *     distribution_signature?: ?string,
     *     distribution_mode?: ?string,
     *     anticipate?: bool|string|null,
     *     allocations?: ?array<string, mixed>,
     *     sale_installment_id?: int|numeric-string|null
     * }  $data
     */
    public function handle(Customer $customer, User $user, array $data, ?Sale $targetSale = null): Payment
    {
        return DB::transaction(function () use ($customer, $user, $data, $targetSale): Payment {
            $customer = Customer::query()->lockForUpdate()->findOrFail($customer->id);

            if ($existing = $customer->payments()->where('submission_token', $data['submission_token'])->first()) {
                return $existing;
            }

            $installment = $this->targetInstallment($targetSale, $data['sale_installment_id'] ?? null);
            $amount = BigDecimal::of($data['amount']);
            $isManual = $targetSale === null && ($data['distribution_mode'] ?? null) === PlanPaymentDistribution::Manual;
            $distribution = $this->planDistribution->handle(
                $customer,
                $amount,
                lockSales: true,
                sale: $targetSale,
                installment: $installment,
                anticipate: filter_var($data['anticipate'] ?? false, FILTER_VALIDATE_BOOL),
                manualAllocations: $isManual ? ($data['allocations'] ?? []) : null,
            );

            $this->ensureApplicable($distribution, $targetSale, $installment);

            $expectedSignature = $data['distribution_signature'] ?? null;
            if ($expectedSignature !== null && ! hash_equals($distribution['signature'], $expectedSignature)) {
                throw ValidationException::withMessages(['distribution_signature' => 'Os saldos das compras foram alterados por outra operação. Revise a nova distribuição e confirme o pagamento novamente.']);
            }

            $payment = $customer->payments()->create([
                ...Arr::only($data, ['submission_token', 'amount', 'paid_on', 'method', 'notes']),
                'user_id' => $user->id,
            ]);
            $payment->allocations()->createMany(array_map(fn (array $line): array => [
                'sale_id' => $line['sale']->id,
                'sale_installment_id' => $line['installment']?->id,
                'amount' => (string) $line['applied'],
            ], $distribution['lines']));

            return $payment;
        }, 3);
    }

    private function targetInstallment(?Sale $targetSale, mixed $installmentId): ?SaleInstallment
    {
        if ($installmentId === null || $installmentId === '') {
            return null;
        }

        $installment = $targetSale?->installments()->whereKey($installmentId)->first();

        if ($installment === null) {
            throw ValidationException::withMessages(['sale_installment_id' => 'Selecione uma parcela desta venda.']);
        }

        return $installment;
    }

    /** @param array<string, mixed> $distribution */
    private function ensureApplicable(array $distribution, ?Sale $targetSale, ?SaleInstallment $installment): void
    {
        if ($targetSale !== null) {
            $this->ensureSaleCanReceive($targetSale, $distribution, $installment);
        }

        if ($distribution['errors'] !== []) {
            throw ValidationException::withMessages(['allocations' => $distribution['errors']]);
        }

        if ($distribution['amount']->isGreaterThan($distribution['outstanding'])) {
            throw ValidationException::withMessages(['amount' => match (true) {
                $installment !== null => 'O pagamento não pode ultrapassar o saldo em aberto desta parcela.',
                $targetSale !== null => 'O pagamento não pode ultrapassar o saldo em aberto desta venda.',
                default => 'O pagamento não pode ultrapassar o saldo em aberto do cliente.',
            }]);
        }

        if ($distribution['unallocated']->isPositive()) {
            throw ValidationException::withMessages(['anticipate' => 'O valor supera as contas vencidas e atuais em R$ '
                .PlanPaymentDistribution::format($distribution['unallocated'])
                .'. Confirme a antecipação de parcelas futuras ou ajuste o valor recebido.']);
        }
    }

    /** @param array<string, mixed> $distribution */
    private function ensureSaleCanReceive(Sale $targetSale, array $distribution, ?SaleInstallment $installment): void
    {
        if ($targetSale->status !== Sale::Completed) {
            throw ValidationException::withMessages(['amount' => 'Vendas canceladas não recebem pagamentos.']);
        }

        if ($distribution['outstanding']->isZero()) {
            throw ValidationException::withMessages(['amount' => $installment !== null ? 'Esta parcela já está paga.' : 'Esta venda já está quitada.']);
        }
    }
}
