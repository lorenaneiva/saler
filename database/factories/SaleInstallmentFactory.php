<?php

namespace Database\Factories;

use App\Models\Sale;
use App\Models\SaleInstallment;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<SaleInstallment> */
class SaleInstallmentFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'sale_id' => Sale::factory(),
            'number' => 1,
            'due_on' => now()->addMonth()->toDateString(),
            'amount' => '50.00',
        ];
    }
}
