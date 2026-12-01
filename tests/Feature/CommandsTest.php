<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\PaymentState;
use App\Models\Tenant\Order;
use App\Services\OrderWorkflow;
use App\Services\StockLedger;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\UsesTenantDatabase;
use Tests\TestCase;

class CommandsTest extends TestCase
{
    use RefreshDatabase, UsesTenantDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_expired_card_holds_are_failed_and_released_once(): void
    {
        config(['shop.card_hold_minutes' => 30]);
        $this->readyShop();
        $v = $this->variant(10);
        Carbon::setTestNow('2026-01-01 12:00:00');
        $ledger = app(StockLedger::class);
        $ledger->reserve($expiring = $this->order([[$v, 1]], 'card'));
        $ledger->reserve($paid = $this->order([[$v, 1]], 'card'));
        $ledger->reserve($invoice = $this->order([[$v, 1]], 'invoice'));
        app(OrderWorkflow::class)->setPayment($paid, PaymentState::Paid);
        Carbon::setTestNow('2026-01-01 12:20:00');
        $ledger->reserve($fresh = $this->order([[$v, 1]], 'card'));

        Carbon::setTestNow('2026-01-01 12:29:59');
        $this->artisan('orders:release-expired')->expectsOutput('Released 0 expired card hold(s).')->assertSuccessful();

        Carbon::setTestNow('2026-01-01 12:31:00');
        $this->artisan('orders:release-expired')->expectsOutput('Released 1 expired card hold(s).');
        $this->artisan('orders:release-expired')->expectsOutput('Released 0 expired card hold(s).');

        $states = fn (Order ...$orders) => array_map(fn ($o) => $o->fresh()->payment_state, $orders);
        $this->assertSame([PaymentState::Failed, PaymentState::Paid, PaymentState::Pending, PaymentState::Pending], $states($expiring, $paid, $invoice, $fresh));
        $this->assertSame(7, $v->fresh()->stock);
    }

    public function test_release_command_is_scheduled_every_minute(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains($e->command, 'orders:release-expired'));

        $this->assertSame('* * * * *', $event?->expression);
    }

    public function test_stock_audit_command_fails_on_drift(): void
    {
        $this->readyShop();
        app(StockLedger::class)->reserve($this->order([[$this->variant(3), 1]]));
        $this->artisan('stock:audit')->expectsOutput('Stock audit passed.')->assertSuccessful();

        DB::connection('tenant')->table('variants')->update(['stock' => 0]);

        $this->artisan('stock:audit')->assertFailed();
    }
}
