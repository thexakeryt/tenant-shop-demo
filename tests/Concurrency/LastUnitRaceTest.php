<?php

declare(strict_types=1);

namespace Tests\Concurrency;

use App\Domain\ShopStatus;
use App\Models\Shop;
use App\Models\Tenant\Order;
use App\Models\Tenant\Product;
use App\Services\StockLedger;
use App\Services\TenantDatabase;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Two real PHP processes reserve the last unit of one variant at the same moment.
 * Data is committed (no RefreshDatabase transaction) so the child processes can see it.
 */
#[Group('concurrency')]
class LastUnitRaceTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        if (getenv('TENANCY_DRIVER') !== 'mysql') {
            $this->markTestSkipped('Needs MySQL (TENANCY_DRIVER=mysql): SQLite serialises all writes, so a race there proves nothing. Runs in the CI job "concurrency".');
        }
        parent::setUp();
    }

    public function test_exactly_one_of_two_processes_gets_the_last_unit(): void
    {
        $shop = Shop::create(['name' => 'Race', 'slug' => 'race', 'status' => ShopStatus::Ready]);
        $db = app(TenantDatabase::class);
        $db->drop($shop);
        $db->create($shop);
        $db->migrate($shop);

        try {
            $variant = Product::create(['name' => 'Lamp', 'price_cents' => 4900])->variants()->create(['name' => 'Last one']);
            app(StockLedger::class)->receive($variant, 1);
            $orders = array_map(function () use ($variant) {
                $order = Order::create(['reference' => uniqid(), 'customer_name' => 'R', 'customer_email' => 'r@example.com', 'payment_method' => 'invoice']);
                $order->lines()->create(['variant_id' => $variant->id, 'description' => 'Lamp', 'unit_price_cents' => 4900, 'quantity' => 1]);

                return $order;
            }, [1, 2]);

            $results = $this->race($shop, $orders, startAt: microtime(true) + 2.0);
            sort($results);

            $this->assertSame(['reserved', 'short'], $results);
            $this->assertSame(0, $variant->fresh()->stock);
            $this->assertSame([], app(StockLedger::class)->audit());
        } finally {
            $db->drop($shop);
        }
    }

    /**
     * @param  list<Order>  $orders
     * @return list<string> stdout of each worker
     */
    private function race(Shop $shop, array $orders, float $startAt): array
    {
        $running = [];
        foreach ($orders as $order) {
            $cmd = [PHP_BINARY, __DIR__.'/reserve-worker.php', (string) $shop->id, (string) $order->id, (string) $startAt];
            $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $this->assertIsResource($proc);
            $running[] = [$proc, $pipes];
        }

        return array_map(function (array $run) {
            [$proc, $pipes] = $run;
            $out = trim((string) stream_get_contents($pipes[1]));
            $err = trim((string) stream_get_contents($pipes[2]));
            $this->assertSame(0, proc_close($proc), "worker failed: {$out} {$err}");

            return $out;
        }, $running);
    }
}
