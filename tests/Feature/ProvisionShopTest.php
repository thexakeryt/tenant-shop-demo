<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\ShopStatus;
use App\Jobs\ProvisionShop;
use App\Models\Shop;
use App\Models\Tenant\Product;
use App\Models\Tenant\Variant;
use App\Services\StockLedger;
use App\Services\TenantDatabase;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\Concerns\UsesTenantDatabase;
use Tests\TestCase;

class ProvisionShopTest extends TestCase
{
    use RefreshDatabase, UsesTenantDatabase;

    private function pendingShop(string $slug = 'acme'): Shop
    {
        return Shop::create(['name' => 'Acme', 'slug' => $slug]);
    }

    public function test_job_creates_and_migrates_the_tenant_database(): void
    {
        $shop = $this->pendingShop('acme-store');

        ProvisionShop::dispatchSync($shop);

        $shop->refresh();
        $this->assertSame(ShopStatus::Ready, $shop->status);
        $this->assertSame('tenant_acme_store', $shop->database);
        $this->assertFileExists($this->tenantDir.'/tenant_acme_store.sqlite');
        foreach (['products', 'variants', 'orders', 'order_lines', 'order_state_history', 'stock_movements', 'idempotency_keys'] as $table) {
            $this->assertTrue(Schema::connection('tenant')->hasTable($table), $table);
        }
        $this->assertFalse(Schema::hasTable('orders'), 'central DB must not get tenant tables');
    }

    public function test_rerun_is_idempotent_and_keeps_data(): void
    {
        $shop = $this->pendingShop();
        ProvisionShop::dispatchSync($shop);
        Product::create(['name' => 'Keep me', 'price_cents' => 100]);

        ProvisionShop::dispatchSync($shop->fresh());
        $shop->update(['status' => ShopStatus::Failed]); // force a full re-run
        ProvisionShop::dispatchSync($shop->fresh());

        $this->assertSame(ShopStatus::Ready, $shop->fresh()->status);
        $this->assertSame(1, Product::count());
    }

    public function test_failure_marks_shop_failed_and_drops_what_it_created(): void
    {
        $shop = $this->pendingShop();
        $this->mock(TenantDatabase::class, function ($m) {
            $m->shouldReceive('create')->once()->andReturn(true);
            $m->shouldReceive('migrate')->once()->andThrow(new RuntimeException('migration exploded'));
            $m->shouldReceive('drop')->once();
        });

        try {
            ProvisionShop::dispatchSync($shop);
            $this->fail('Expected exception');
        } catch (RuntimeException) {
        }

        $this->assertSame([ShopStatus::Failed, 'migration exploded'], [$shop->fresh()->status, $shop->fresh()->failure_reason]);
    }

    /** Review fix: two concurrent runs could both provision. */
    public function test_second_run_while_provisioning_is_a_noop(): void
    {
        $shop = $this->pendingShop();
        $job = new ProvisionShop($shop);                          // queued, not started yet
        $shop->update(['status' => ShopStatus::Provisioning]);    // another worker claimed it

        $job->handle(app(TenantDatabase::class));

        $this->assertSame(ShopStatus::Provisioning, $shop->fresh()->status);
        $this->assertFileDoesNotExist($this->tenantDir.'/tenant_acme.sqlite');
    }

    public function test_job_is_unique_per_shop(): void
    {
        $job = new ProvisionShop($shop = $this->pendingShop());

        $this->assertInstanceOf(ShouldBeUnique::class, $job);
        $this->assertSame((string) $shop->id, $job->uniqueId());
    }

    public function test_demo_seeder_is_rerunnable(): void
    {
        $this->seed();
        $this->seed();

        $this->assertSame(ShopStatus::Ready, Shop::where('slug', 'demo')->first()->status);
        $this->assertSame([5, 3, 10], Variant::orderBy('id')->pluck('stock')->all());
        $this->assertSame([], app(StockLedger::class)->audit());
    }

    public function test_tenants_are_isolated(): void
    {
        ProvisionShop::dispatchSync($a = $this->pendingShop('alpha'));
        ProvisionShop::dispatchSync($b = $this->pendingShop('beta'));
        $db = app(TenantDatabase::class);

        $db->connect($a);
        Product::create(['name' => 'Only in alpha', 'price_cents' => 1]);
        $db->connect($b);

        $this->assertSame(0, Product::count());
    }
}
