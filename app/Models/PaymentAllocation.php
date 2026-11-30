<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Part of a payment applied to a sale and, for sales in installments, to one of its installments.
 * Allocations of a sale without an installment are the down payment or belong to sales without installments.
 */
#[Fillable(['sale_id', 'sale_installment_id', 'amount'])]
class PaymentAllocation extends Model
{
    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['amount' => 'decimal:2'];
    }

    /** @return BelongsTo<Payment, $this> */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    /** @return BelongsTo<Sale, $this> */
    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    /** @return BelongsTo<SaleInstallment, $this> */
    public function installment(): BelongsTo
    {
        return $this->belongsTo(SaleInstallment::class, 'sale_installment_id');
    }
}
