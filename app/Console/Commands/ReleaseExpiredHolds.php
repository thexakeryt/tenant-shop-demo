<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\InvalidOrderTransition;
use App\Domain\PaymentState;
use App\Domain\ShopStatus;
use App\Models\Shop;
use App\Models\Tenant\Order;
use App\Services\OrderWorkflow;
use App\Services\TenantDatabase;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;

/** Card orders still unpaid after the hold window fail, which releases their stock. Idempotent. */
class ReleaseExpiredHolds extends Command
{
    protected $signature = 'orders:release-expired';

    protected $description = 'Fail unpaid card orders older than shop.card_hold_minutes and release their stock';

    public function handle(TenantDatabase $tenants, OrderWorkflow $workflow): int
    {
        $cutoff = now()->subMinutes(Config::integer('shop.card_hold_minutes', 30));
        $released = 0;
        foreach (Shop::where('status', ShopStatus::Ready)->get() as $shop) {
            $tenants->connect($shop);
            $expired = Order::where('payment_method', 'card')->where('payment_state', PaymentState::Pending)
                ->where('created_at', '<', $cutoff)->get();
            foreach ($expired as $order) {
                try {
                    $workflow->setPayment($order, PaymentState::Failed, 'card hold expired');
                    $released++;
                } catch (InvalidOrderTransition) {
                    // paid in the meantime: the check on the locked row wins, nothing to do
                }
            }
        }
        $this->info("Released {$released} expired card hold(s).");

        return self::SUCCESS;
    }
}
