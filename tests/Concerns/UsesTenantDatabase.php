<?php

declare(strict_types=1);

namespace Tests\Concerns;

use App\Domain\ShopStatus;
use App\Models\Shop;
use App\Models\Tenant\Order;
use App\Models\Tenant\Product;
use App\Models\Tenant\Variant;
use App\Services\StockLedger;
use App\Services\TenantDatabase;
use Illuminate\Support\Facades\File;

/** Laravel calls setUp<TraitName>/tearDown<TraitName> automatically. */
trait UsesTenantDatabase
{
    protected string $tenantDir;

    protected function setUpUsesTenantDatabase(): void
    {
        $this->tenantDir = sys_get_temp_dir().'/tenant-shop-'.uniqid();
        config(['tenancy.driver' => 'sqlite', 'tenancy.path' => $this->tenantDir]);
    }

    protected function tearDownUsesTenantDatabase(): void
    {
        File::deleteDirectory($this->tenantDir);
    }

    /** A ready shop with a migrated tenant database, connected. */
    protected function readyShop(string $slug = 'demo'): Shop
    {
        $shop = Shop::create(['name' => 'Demo', 'slug' => $slug, 'status' => ShopStatus::Ready]);
        app(TenantDatabase::class)->create($shop);
        app(TenantDatabase::class)->migrate($shop);

        return $shop;
    }

    protected function variant(int $stock, int $priceCents = 1000, ?int $variantPriceCents = null): Variant
    {
        $variant = Product::create(['name' => 'Mug', 'price_cents' => $priceCents])
            ->variants()->create(['name' => 'Blue', 'price_cents' => $variantPriceCents]);
        if ($stock > 0) {
            app(StockLedger::class)->receive($variant, $stock, 'initial');
        }

        return $variant->fresh();
    }

    /** @param list<array{0: Variant, 1: int}> $lines */
    protected function order(array $lines, string $paymentMethod = 'invoice'): Order
    {
        $order = Order::create(['reference' => uniqid(), 'customer_name' => 'Test', 'customer_email' => 'test@example.com', 'payment_method' => $paymentMethod]);
        foreach ($lines as [$variant, $quantity]) {
            $order->lines()->create(['variant_id' => $variant->id, 'description' => 'x', 'unit_price_cents' => 1000, 'quantity' => $quantity]);
        }

        return $order->fresh();
    }
}
