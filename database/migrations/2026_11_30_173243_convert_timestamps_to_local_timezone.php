<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The application moved from UTC to America/Belem. Timestamps are stored without time zone, so the rows written
 * until now hold UTC wall-clock times. This rewrites them as Belém wall-clock times: every record keeps the same
 * instant, and old and new rows sort and display consistently. Plain dates (sold_on, paid_on, due_on) are untouched.
 * failed_jobs.failed_at is left alone because its value comes from the database clock (CURRENT_TIMESTAMP).
 */
return new class extends Migration
{
    private const Columns = [
        'ajustes_estoque' => ['created_at', 'updated_at'],
        'cargos' => ['created_at', 'updated_at'],
        'categories' => ['created_at', 'updated_at'],
        'customers' => ['created_at', 'updated_at'],
        'motivos' => ['created_at', 'updated_at'],
        'password_reset_tokens' => ['created_at'],
        'payment_allocations' => ['created_at', 'updated_at'],
        'payments' => ['created_at', 'updated_at'],
        'products' => ['created_at', 'updated_at'],
        'purchase_items' => ['created_at', 'updated_at'],
        'purchases' => ['confirmed_at', 'created_at', 'updated_at'],
        'sale_installments' => ['created_at', 'updated_at'],
        'sale_items' => ['created_at', 'updated_at'],
        'sales' => ['created_at', 'updated_at'],
        'stock_movements' => ['created_at', 'updated_at'],
        'suppliers' => ['created_at', 'updated_at'],
        'users' => ['created_at', 'email_verified_at', 'last_login_at', 'updated_at'],
    ];

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $this->convert(from: 'UTC', to: 'America/Belem');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $this->convert(from: 'America/Belem', to: 'UTC');
    }

    private function convert(string $from, string $to): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        foreach (self::Columns as $table => $columns) {
            $columns = array_values(array_filter($columns, fn (string $column): bool => Schema::hasColumn($table, $column)));

            if ($columns === []) {
                continue;
            }

            $assignments = implode(', ', array_map(fn (string $column): string => "\"{$column}\" = (\"{$column}\" AT TIME ZONE '{$from}') AT TIME ZONE '{$to}'", $columns));
            DB::statement("UPDATE \"{$table}\" SET {$assignments}");
        }
    }
};
