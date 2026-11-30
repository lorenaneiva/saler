<?php

namespace App\Actions;

use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleInstallment;
use App\Models\StockMovement;
use App\Models\User;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Registers a sale with its items and stock exits. A sale in installments (store credit, paid directly to the
 * seller) also stores its monthly schedule and, when there is one, the down payment as a regular payment.
 * Repeated submissions are recorded once.
 *
 * @phpstan-type InstallmentPlan array{down_payment: BigDecimal, balance: BigDecimal, installments: list<array{number: int, due_on: CarbonImmutable, amount: BigDecimal}>}
 */
class RegisterSale
{
    /**
     * @param array{
     *     customer_id: int|numeric-string,
     *     sold_on: string,
     *     items: list<array{product_id: int|numeric-string, quantity: int|numeric-string}>,
     *     discount?: int|float|numeric-string|null,
     *     notes?: ?string,
     *     submission_token?: ?string,
     *     installment_plan?: bool|string|null,
     *     down_payment?: int|float|numeric-string|null,
     *     down_payment_method?: ?string,
     *     installment_count?: int|numeric-string|null,
     *     first_due_on?: ?string
     * } $data
     */
    public function handle(User $user, array $data): Sale
    {
        $token = $data['submission_token'] ?? null;

        try {
            return DB::transaction(fn (): Sale => $this->register($user, $data, $token), 3);
        } catch (UniqueConstraintViolationException $exception) {
            return $token !== null ? Sale::query()->where('submission_token', $token)->firstOr(fn () => throw $exception) : throw $exception;
        }
    }

    /**
     * Validates the installment fields against the sale total and computes the schedule. Shared by the
     * registration and the preview on the sale form, so both always show and store the same installments.
     *
     * @param  array{sold_on?: ?string, down_payment?: int|float|numeric-string|null, down_payment_method?: ?string, installment_count?: int|numeric-string|null, first_due_on?: ?string}  $data
     * @return InstallmentPlan
     */
    public function planInstallments(BigDecimal $total, array $data): array
    {
        $downPayment = BigDecimal::of($data['down_payment'] ?? 0)->toScale(2);
        $count = (int) ($data['installment_count'] ?? 0);

        if (! $total->isPositive()) {
            throw ValidationException::withMessages(['installment_plan' => 'Não há saldo devedor para parcelar nesta venda.']);
        }

        if ($downPayment->isGreaterThanOrEqualTo($total)) {
            throw ValidationException::withMessages(['down_payment' => 'A entrada deve ser menor que o total da venda para que haja saldo a parcelar.']);
        }

        if ($downPayment->isPositive() && empty($data['down_payment_method'])) {
            throw ValidationException::withMessages(['down_payment_method' => 'Selecione a forma de pagamento da entrada.']);
        }

        if ($downPayment->isPositive() && isset($data['sold_on']) && $data['sold_on'] > today()->toDateString()) {
            throw ValidationException::withMessages(['down_payment' => 'Vendas com data futura não podem registrar entrada. Ajuste a data da venda ou retire a entrada.']);
        }

        if ($count < 2 || $count > SaleInstallment::MaxCount) {
            throw ValidationException::withMessages(['installment_count' => 'Informe de 2 a '.SaleInstallment::MaxCount.' parcelas.']);
        }

        if (empty($data['first_due_on'])) {
            throw ValidationException::withMessages(['first_due_on' => 'Informe o vencimento da primeira parcela.']);
        }

        $balance = $total->minus($downPayment);

        return [
            'down_payment' => $downPayment,
            'balance' => $balance,
            'installments' => SaleInstallment::schedule($balance, $count, CarbonImmutable::parse($data['first_due_on'])),
        ];
    }

    /** @param array<string, mixed> $data */
    private function register(User $user, array $data, ?string $token): Sale
    {
        if ($token !== null && ($existing = Sale::query()->where('submission_token', $token)->first())) {
            return $existing;
        }

        $products = Product::query()->whereKey(array_column($data['items'], 'product_id'))
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $subtotal = BigDecimal::zero();
        $items = [];

        foreach ($data['items'] as $index => $item) {
            $product = $products->get((int) $item['product_id']);
            $quantity = (int) $item['quantity'];

            if (! $product || ! $product->is_active) {
                throw ValidationException::withMessages(["items.$index.product_id" => 'Selecione um produto ativo.']);
            }

            if ($quantity > $product->stock_quantity) {
                throw ValidationException::withMessages(["items.$index.quantity" => "Estoque insuficiente para vender {$product->name}."]);
            }

            $itemSubtotal = BigDecimal::of($product->sale_price)->multipliedBy($quantity);
            $subtotal = $subtotal->plus($itemSubtotal);
            $items[] = [
                'product_id' => $product->id,
                'quantity' => $quantity,
                'unit_price' => $product->sale_price,
                'unit_cost' => $product->average_cost,
                'subtotal' => (string) $itemSubtotal,
            ];
        }

        $discount = BigDecimal::of($data['discount'] ?? 0);

        if ($discount->isGreaterThan($subtotal)) {
            throw ValidationException::withMessages(['discount' => 'O desconto não pode ultrapassar o subtotal da venda.']);
        }

        $total = $subtotal->minus($discount);
        $plan = filter_var($data['installment_plan'] ?? false, FILTER_VALIDATE_BOOL) ? $this->planInstallments($total, $data) : null;

        $sale = Sale::query()->create([
            'customer_id' => $data['customer_id'],
            'user_id' => $user->id,
            'submission_token' => $token,
            'sold_on' => $data['sold_on'],
            'subtotal' => (string) $subtotal,
            'discount' => (string) $discount,
            'total' => (string) $total,
            'notes' => $data['notes'] ?? null,
        ]);

        foreach ($items as $item) {
            $saleItem = $sale->items()->create($item);
            $product = $products->get($saleItem->product_id);
            $product->stock_quantity -= $saleItem->quantity;
            $product->save();

            $product->stockMovements()->create([
                'sale_item_id' => $saleItem->id,
                'user_id' => $user->id,
                'quantity_delta' => -$saleItem->quantity,
                'unit_cost' => $saleItem->unit_cost,
                'type' => StockMovement::SaleExit,
            ]);
        }

        if ($plan !== null) {
            $this->storeInstallmentPlan($sale, $user, $plan, $data['down_payment_method'] ?? null);
        }

        return $sale;
    }

    /** @param InstallmentPlan $plan */
    private function storeInstallmentPlan(Sale $sale, User $user, array $plan, ?string $downPaymentMethod): void
    {
        $sale->installments()->createMany(array_map(fn (array $installment): array => [
            'number' => $installment['number'],
            'due_on' => $installment['due_on']->toDateString(),
            'amount' => (string) $installment['amount'],
        ], $plan['installments']));

        if (! $plan['down_payment']->isPositive()) {
            return;
        }

        $payment = $sale->customer->payments()->create([
            'user_id' => $user->id,
            'submission_token' => (string) Str::uuid(),
            'amount' => (string) $plan['down_payment'],
            'paid_on' => $sale->sold_on->toDateString(),
            'method' => $downPaymentMethod,
            'notes' => 'Entrada da venda #'.$sale->id,
        ]);
        $payment->allocations()->create(['sale_id' => $sale->id, 'amount' => (string) $plan['down_payment']]);
    }
}
