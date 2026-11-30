<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Lets one payment settle several installments of the same sale. The composite foreign key keeps the
     * installment inside the allocated sale, and NULLS NOT DISTINCT keeps a single installment-free allocation
     * per payment and sale (down payments and sales without installments).
     */
    public function up(): void
    {
        Schema::table('payment_allocations', function (Blueprint $table) {
            $table->foreignId('sale_installment_id')->nullable()->after('sale_id')->index();
            $table->foreign(['sale_installment_id', 'sale_id'])->references(['id', 'sale_id'])->on('sale_installments');
            $table->dropUnique(['payment_id', 'sale_id']);
            $table->unique(['payment_id', 'sale_id', 'sale_installment_id'])->nullsNotDistinct();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('payment_allocations', function (Blueprint $table) {
            $table->dropUnique(['payment_id', 'sale_id', 'sale_installment_id']);
            $table->dropForeign(['sale_installment_id', 'sale_id']);
            $table->dropColumn('sale_installment_id');
            $table->unique(['payment_id', 'sale_id']);
        });
    }
};
