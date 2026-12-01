<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Domain\ShopStatus;
use App\Models\Shop;
use App\Services\TenantDatabase;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * pending|failed -> provisioning -> ready|failed. Unique per shop on the queue, and the
 * status claim is an atomic conditional UPDATE, so two workers can never both provision.
 */
class ProvisionShop implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function __construct(public Shop $shop) {}

    public function uniqueId(): string
    {
        return (string) $this->shop->getKey();
    }

    public function handle(TenantDatabase $tenants): void
    {
        $claimed = Shop::whereKey($this->shop->getKey())
            ->whereIn('status', [ShopStatus::Pending, ShopStatus::Failed])
            ->update(['status' => ShopStatus::Provisioning, 'failure_reason' => null]);
        if ($claimed !== 1) {
            return; // already ready, or another worker holds the claim
        }

        $shop = $this->shop->fresh();
        $created = false;
        try {
            $created = $tenants->create($shop);
            $tenants->migrate($shop);
            $shop->update(['status' => ShopStatus::Ready, 'database' => $tenants->name($shop), 'provisioned_at' => now()]);
        } catch (Throwable $e) {
            if ($created) {
                $tenants->drop($shop);
            }
            $shop->update(['status' => ShopStatus::Failed, 'failure_reason' => mb_substr($e->getMessage(), 0, 250)]);

            throw $e;
        }
    }
}
