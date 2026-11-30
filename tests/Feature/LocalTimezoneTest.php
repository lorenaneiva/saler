<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Sale;
use App\Models\SaleInstallment;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class LocalTimezoneTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const ConversionMigration = '2026_11_30_173243_convert_timestamps_to_local_timezone';

    public function test_today_follows_belem_late_at_night_even_when_utc_is_already_tomorrow(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-01 02:30:00', 'UTC'));
        $customer = Customer::factory()->create();
        $sale = Sale::factory()->for($customer)->create(['subtotal' => '200.00', 'total' => '200.00'])->fresh();
        $sale->installments()->createMany([
            ['number' => 1, 'due_on' => '2026-11-30', 'amount' => '100.00'],
            ['number' => 2, 'due_on' => '2026-12-01', 'amount' => '100.00'],
        ]);

        $this->assertSame('America/Belem', config('app.timezone'));
        $this->assertSame('2026-11-30', today()->toDateString());
        $this->assertSame([[SaleInstallment::DueToday], [SaleInstallment::Upcoming]], $sale->installments()->withPaidTotal()->get()->map->statuses()->all());

        $payment = ['submission_token' => (string) Str::uuid(), 'amount' => '10.00', 'method' => 'pix', 'sale_installment_id' => $sale->installments()->value('id')];
        $this->actingAs(User::factory()->create())
            ->post(route('sales.payments.store', $sale), $payment + ['paid_on' => '2026-12-01'])->assertSessionHasErrors('paid_on');
        $this->post(route('sales.payments.store', $sale), $payment + ['paid_on' => '2026-11-30'])->assertSessionHasNoErrors();
        $this->assertSame('2026-11-30 23:30:00', DB::table('payments')->value('created_at'));
    }

    public function test_conversion_keeps_each_timestamp_on_the_same_instant_and_is_reversible(): void
    {
        $customer = Customer::factory()->create();
        DB::table('customers')->where('id', $customer->id)->update(['created_at' => '2026-11-28 15:10:00', 'updated_at' => '2026-11-29 01:00:00']);
        $this->rollBackTo(self::ConversionMigration);
        $this->assertSame(['2026-11-28 18:10:00', '2026-11-29 04:00:00'], $this->customerTimestamps($customer));

        $this->artisan('migrate')->assertSuccessful();

        $this->assertSame(['2026-11-28 15:10:00', '2026-11-29 01:00:00'], $this->customerTimestamps($customer));
        $this->assertSame(1, DB::table('migrations')->where('migration', self::ConversionMigration)->count());
    }

    private function rollBackTo(string $migration): void
    {
        $later = DB::table('migrations')->where('migration', '>', $migration)->count();
        $this->artisan('migrate:rollback', ['--step' => $later + 1])->assertSuccessful();
    }

    /** @return list<string> */
    private function customerTimestamps(Customer $customer): array
    {
        return array_values((array) DB::table('customers')->where('id', $customer->id)->first(['created_at', 'updated_at']));
    }
}
