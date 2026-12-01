<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Jobs\ProvisionShop;
use App\Models\Shop;
use App\Models\Tenant\Product;
use App\Services\StockLedger;
use App\Services\TenantDatabase;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /** A ready demo shop with a few variants in stock, so the API can be tried right away. */
    public function run(TenantDatabase $tenants, StockLedger $ledger): void
    {
        $shop = Shop::firstOrCreate(['slug' => 'demo'], ['name' => 'Demo shop']);
        ProvisionShop::dispatchSync($shop);
        $tenants->connect($shop->refresh());
        if (! Product::exists()) {
            $shirt = Product::create(['name' => 'T-shirt', 'price_cents' => 1990]);
            $ledger->receive($shirt->variants()->create(['name' => 'S']), 5, 'initial');
            $ledger->receive($shirt->variants()->create(['name' => 'M', 'price_cents' => 2190]), 3, 'initial');
            $ledger->receive(Product::create(['name' => 'Mug', 'price_cents' => 890])->variants()->create(), 10, 'initial');
        }
        $this->command->info("Demo shop #{$shop->id} is ready: POST /api/shops/{$shop->id}/orders");
    }
}
