<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\ShopStatus;
use App\Models\Shop;
use App\Services\StockLedger;
use App\Services\TenantDatabase;
use Illuminate\Console\Command;

class AuditStock extends Command
{
    protected $signature = 'stock:audit';

    protected $description = 'Reconcile stock against the stock ledger in every ready shop';

    public function handle(TenantDatabase $tenants, StockLedger $ledger): int
    {
        $failed = false;
        foreach (Shop::where('status', ShopStatus::Ready)->get() as $shop) {
            $tenants->connect($shop);
            foreach ($ledger->audit() as $problem) {
                $this->error("{$shop->slug}: {$problem}");
                $failed = true;
            }
        }
        $failed ? $this->error('Stock audit failed.') : $this->info('Stock audit passed.');

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
