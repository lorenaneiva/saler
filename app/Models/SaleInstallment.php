<?php

namespace App\Models;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Database\Factories\SaleInstallmentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Scheduled receivable of a sale paid directly to the store in monthly installments. Only the schedule is
 * stored: the amount paid, the balance and the status always derive from the payment allocations.
 */
#[Fillable(['number', 'due_on', 'amount'])]
class SaleInstallment extends Model
{
    /** @use HasFactory<SaleInstallmentFactory> */
    use HasFactory;

    public const MaxCount = 48;

    public const Upcoming = 'A vencer';

    public const DueToday = 'Vence hoje';

    public const Overdue = 'Vencida';

    public const PartiallyPaid = 'Parcialmente paga';

    public const Paid = 'Paga';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['due_on' => 'immutable_date', 'amount' => 'decimal:2'];
    }

    /** @return BelongsTo<Sale, $this> */
    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    /** @return HasMany<PaymentAllocation, $this> */
    public function allocations(): HasMany
    {
        return $this->hasMany(PaymentAllocation::class);
    }

    /** @param Builder<SaleInstallment> $query */
    #[Scope]
    protected function withPaidTotal(Builder $query): void
    {
        $query->withSum('allocations as paid_total', 'amount');
    }

    /**
     * Splits a balance into monthly installments without interest. Amounts are truncated to the cent and the
     * rounding difference goes to the last installment, so the installments always add up to the balance.
     * Every due date keeps the day of the first one, falling back to the last day of shorter months.
     *
     * @return list<array{number: int, due_on: CarbonImmutable, amount: BigDecimal}>
     */
    public static function schedule(BigDecimal $balance, int $count, CarbonInterface $firstDueOn): array
    {
        $balance = $balance->toScale(2);
        $regularAmount = $balance->dividedBy($count, 2, RoundingMode::Down);
        $firstDueOn = CarbonImmutable::parse($firstDueOn->toDateString());
        $installments = [];

        for ($index = 0; $index < $count; $index++) {
            $installments[] = [
                'number' => $index + 1,
                'due_on' => $firstDueOn->addMonthsNoOverflow($index),
                'amount' => $index === $count - 1 ? $balance->minus($regularAmount->multipliedBy($count - 1)) : $regularAmount,
            ];
        }

        return $installments;
    }

    public function paidAmount(): BigDecimal
    {
        return BigDecimal::of($this->paid_total ?? 0)->toScale(2);
    }

    public function outstandingAmount(): BigDecimal
    {
        return BigDecimal::of($this->amount)->minus($this->paidAmount());
    }

    public function isPaid(): bool
    {
        return ! $this->outstandingAmount()->isPositive();
    }

    public function isPartiallyPaid(): bool
    {
        return ! $this->isPaid() && $this->paidAmount()->isPositive();
    }

    /** Due situation of an unpaid installment: upcoming, due today or overdue; paid installments are just paid. */
    public function dueStatus(?CarbonInterface $today = null): string
    {
        if ($this->isPaid()) {
            return self::Paid;
        }

        $today = ($today ?? today())->toDateString();
        $dueOn = $this->due_on->toDateString();

        return match (true) {
            $dueOn < $today => self::Overdue,
            $dueOn === $today => self::DueToday,
            default => self::Upcoming,
        };
    }

    /**
     * Every status that applies, so a partially paid installment that is overdue shows both conditions.
     *
     * @return list<string>
     */
    public function statuses(?CarbonInterface $today = null): array
    {
        $dueStatus = $this->dueStatus($today);

        return $this->isPartiallyPaid() ? [$dueStatus, self::PartiallyPaid] : [$dueStatus];
    }

    /** "2/5" style label; the total comes from the loaded installment count of the sale when available. */
    public function label(?int $count = null): string
    {
        $count ??= $this->relationLoaded('sale') ? $this->sale->installmentCount() : null;

        return $count === null ? (string) $this->number : $this->number.'/'.$count;
    }
}
