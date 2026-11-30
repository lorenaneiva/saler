<?php

namespace App\Actions;

use App\Models\Customer;
use App\Models\Sale;
use App\Models\SaleInstallment;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Single source of truth for spreading a payment over what a customer owes. Used by every preview and by
 * {@see RegisterCustomerPayment}, so a confirmed payment is always applied exactly as it was previewed.
 *
 * Obligations are the open balance of each sale without installments and of each installment of a sale in
 * installments. Automatic distribution follows this priority:
 *  1. overdue installments, 2. installments due today — both by oldest due date, then oldest sale, sale id and number;
 *  3. sales without installments — smallest balance first, then oldest sale and lowest id (the original rule);
 *  4. upcoming installments, nearest due date first, only when the anticipation was explicitly confirmed.
 * Manual distribution applies the exact amounts chosen for each obligation.
 *
 * @phpstan-type Obligation array{key: string, sale: Sale, installment: ?SaleInstallment, due_on: ?CarbonImmutable, group: string, balance: BigDecimal}
 * @phpstan-type Line array{key: string, sale: Sale, installment: ?SaleInstallment, due_on: ?CarbonImmutable, group: string, balance: BigDecimal, applied: BigDecimal, remaining: BigDecimal}
 * @phpstan-type Plan array{
 *     mode: string,
 *     anticipate: bool,
 *     lines: list<Line>,
 *     amount: BigDecimal,
 *     outstanding: BigDecimal,
 *     current_due: BigDecimal,
 *     upcoming_total: BigDecimal,
 *     anticipated: BigDecimal,
 *     unallocated: BigDecimal,
 *     needs_anticipation: bool,
 *     errors: list<string>,
 *     signature: string
 * }
 */
class PlanPaymentDistribution
{
    public const Automatic = 'automatic';

    public const Manual = 'manual';

    public const Overdue = 'overdue';

    public const DueToday = 'due_today';

    public const OpenSale = 'open_sale';

    public const Upcoming = 'upcoming';

    private const GroupOrder = [self::Overdue => 0, self::DueToday => 1, self::OpenSale => 2, self::Upcoming => 3];

    /**
     * @param  ?Sale  $sale  Restricts the payment to this sale (payment registered on the sale page).
     * @param  ?SaleInstallment  $installment  Restricts the payment to this installment, which counts as an explicit choice.
     * @param  array<string, mixed>|null  $manualAllocations  Amount chosen for each obligation key in the manual mode.
     * @return Plan
     */
    public function handle(
        Customer $customer,
        BigDecimal $amount,
        bool $lockSales = false,
        ?Sale $sale = null,
        ?SaleInstallment $installment = null,
        bool $anticipate = false,
        ?array $manualAllocations = null,
    ): array {
        $obligations = $this->obligations($customer, $sale, $installment, $lockSales);
        $anticipate = $anticipate || $installment !== null;
        $amount = $amount->toScale(2);

        $result = $manualAllocations === null
            ? $this->distributeAutomatically($obligations, $amount, $anticipate)
            : $this->distributeManually($obligations, $amount, $manualAllocations);

        $total = fn (iterable $items, string $field): BigDecimal => collect($items)
            ->reduce(fn (BigDecimal $sum, array $item): BigDecimal => $sum->plus($item[$field]), BigDecimal::zero()->toScale(2));
        $upcoming = $obligations->where('group', self::Upcoming);
        $outstanding = $total($obligations, 'balance');
        $upcomingTotal = $total($upcoming, 'balance');
        $lines = $result['lines'];
        $mode = $manualAllocations === null ? self::Automatic : self::Manual;

        return [
            'mode' => $mode,
            'anticipate' => $anticipate,
            'lines' => $lines,
            'amount' => $amount,
            'outstanding' => $outstanding,
            'current_due' => $outstanding->minus($upcomingTotal),
            'upcoming_total' => $upcomingTotal,
            'anticipated' => $total(array_filter($lines, fn (array $line): bool => $line['group'] === self::Upcoming), 'applied'),
            'unallocated' => $result['unallocated'],
            'needs_anticipation' => $mode === self::Automatic && ! $anticipate && $result['unallocated']->isPositive()
                && $upcomingTotal->isPositive() && ! $amount->isGreaterThan($outstanding),
            'errors' => $result['errors'],
            'signature' => sha1($mode.'|'.(int) $anticipate.'|'.implode('|', array_map(
                fn (array $line): string => $line['key'].':'.$line['balance'].':'.$line['applied'],
                $lines,
            ))),
        ];
    }

    /**
     * Open obligations in distribution order.
     *
     * @return Collection<int, Obligation>
     */
    public function obligations(Customer $customer, ?Sale $sale = null, ?SaleInstallment $installment = null, bool $lockSales = false): Collection
    {
        $today = today()->toDateString();

        return $customer->sales()->where('status', Sale::Completed)->withPaidTotal()
            ->when($sale, fn ($query) => $query->whereKey($sale->id))
            ->when($installment, fn ($query) => $query->whereKey($installment->sale_id))
            ->with(['installments' => fn ($query) => $query->withPaidTotal()
                ->when($installment, fn ($query) => $query->whereKey($installment->id))])
            ->withCount('installments')
            ->when($lockSales, fn ($query) => $query->lockForUpdate())
            ->get()
            ->flatMap(function (Sale $openSale) use ($today): array {
                if ($openSale->installments_count === 0) {
                    return [[
                        'key' => $openSale->id.':0',
                        'sale' => $openSale,
                        'installment' => null,
                        'due_on' => null,
                        'group' => self::OpenSale,
                        'balance' => $openSale->outstandingAmount(),
                    ]];
                }

                return $openSale->installments->map(fn (SaleInstallment $openInstallment): array => [
                    'key' => $openSale->id.':'.$openInstallment->id,
                    'sale' => $openSale,
                    'installment' => $openInstallment->setRelation('sale', $openSale),
                    'due_on' => $openInstallment->due_on,
                    'group' => match (true) {
                        $openInstallment->due_on->toDateString() < $today => self::Overdue,
                        $openInstallment->due_on->toDateString() === $today => self::DueToday,
                        default => self::Upcoming,
                    },
                    'balance' => $openInstallment->outstandingAmount(),
                ])->all();
            })
            ->filter(fn (array $obligation): bool => $obligation['balance']->isPositive())
            ->sort($this->compare(...))
            ->values();
    }

    /**
     * @param  Obligation  $first
     * @param  Obligation  $second
     */
    private function compare(array $first, array $second): int
    {
        $byGroup = self::GroupOrder[$first['group']] <=> self::GroupOrder[$second['group']];

        if ($byGroup !== 0) {
            return $byGroup;
        }

        if ($first['group'] === self::OpenSale) {
            return $first['balance']->compareTo($second['balance'])
                ?: $first['sale']->sold_on <=> $second['sale']->sold_on
                ?: $first['sale']->id <=> $second['sale']->id;
        }

        return $first['due_on']->toDateString() <=> $second['due_on']->toDateString()
            ?: $first['sale']->sold_on <=> $second['sale']->sold_on
            ?: $first['sale']->id <=> $second['sale']->id
            ?: $first['installment']->number <=> $second['installment']->number;
    }

    /**
     * @param  Collection<int, Obligation>  $obligations
     * @return array{lines: list<Line>, unallocated: BigDecimal, errors: list<string>}
     */
    private function distributeAutomatically(Collection $obligations, BigDecimal $amount, bool $anticipate): array
    {
        $remainingAmount = $amount;
        $lines = [];

        foreach ($obligations as $obligation) {
            if (! $remainingAmount->isPositive() || ($obligation['group'] === self::Upcoming && ! $anticipate)) {
                break;
            }

            $applied = BigDecimal::min($remainingAmount, $obligation['balance']);
            $lines[] = [...$obligation, 'applied' => $applied, 'remaining' => $obligation['balance']->minus($applied)];
            $remainingAmount = $remainingAmount->minus($applied);
        }

        return ['lines' => $lines, 'unallocated' => $remainingAmount, 'errors' => []];
    }

    /**
     * @param  Collection<int, Obligation>  $obligations
     * @param  array<string, mixed>  $requested
     * @return array{lines: list<Line>, unallocated: BigDecimal, errors: list<string>}
     */
    private function distributeManually(Collection $obligations, BigDecimal $amount, array $requested): array
    {
        $byKey = $obligations->keyBy('key');
        $errors = [];
        $chosen = [];

        foreach ($requested as $key => $value) {
            if ($value === null || $value === '') {
                continue;
            }

            $applied = $this->money($value);
            $obligation = $byKey->get((string) $key);

            if ($obligation === null) {
                $errors[] = 'Uma das contas selecionadas não está mais em aberto. Revise a distribuição.';
            } elseif ($applied === null || $applied->isNegative()) {
                $errors[] = 'Informe valores válidos, com até duas casas decimais.';
            } elseif ($applied->isGreaterThan($obligation['balance'])) {
                $errors[] = 'O valor aplicado na '.$this->describe($obligation).' ultrapassa o saldo dela.';
            } elseif ($applied->isPositive()) {
                $chosen[(string) $key] = $applied;
            }
        }

        $lines = $obligations->filter(fn (array $obligation): bool => isset($chosen[$obligation['key']]))
            ->map(fn (array $obligation): array => [
                ...$obligation,
                'applied' => $chosen[$obligation['key']],
                'remaining' => $obligation['balance']->minus($chosen[$obligation['key']]),
            ])->values()->all();
        $distributed = array_reduce($lines, fn (BigDecimal $sum, array $line): BigDecimal => $sum->plus($line['applied']), BigDecimal::zero()->toScale(2));
        $errors = array_values(array_unique($errors));

        if ($errors === [] && $lines === []) {
            $errors[] = 'Informe quanto do pagamento vai para cada conta selecionada.';
        } elseif ($errors === [] && ! $distributed->isEqualTo($amount)) {
            $errors[] = 'A soma distribuída (R$ '.self::format($distributed).') precisa ser igual ao valor recebido (R$ '.self::format($amount).').';
        }

        return ['lines' => $lines, 'unallocated' => $amount->minus($distributed), 'errors' => $errors];
    }

    /** @param Obligation|Line $obligation */
    public function describe(array $obligation): string
    {
        return $obligation['installment'] === null
            ? 'venda #'.$obligation['sale']->id
            : 'parcela '.$obligation['installment']->label().' da venda #'.$obligation['sale']->id;
    }

    private function money(mixed $value): ?BigDecimal
    {
        if (! is_scalar($value) || preg_match('/^-?\d{1,18}(\.\d{1,2})?$/', (string) $value) !== 1) {
            return null;
        }

        try {
            return BigDecimal::of((string) $value)->toScale(2);
        } catch (MathException) {
            return null;
        }
    }

    /** Brazilian money format computed from the decimal string, without going through floats. */
    public static function format(BigDecimal $value): string
    {
        [$whole, $cents] = explode('.', (string) $value->abs()->toScale(2));

        return ($value->isNegative() ? '-' : '').ltrim(strrev(chunk_split(strrev($whole), 3, '.')), '.').','.$cents;
    }
}
