<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\InsufficientStock;
use App\Domain\OrderState;
use App\Models\Tenant\StockMovement;
use App\Services\OrderWorkflow;
use App\Services\StockLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\UsesTenantDatabase;
use Tests\TestCase;

class StockLedgerTest extends TestCase
{
    use RefreshDatabase, UsesTenantDatabase;

    private StockLedger $ledger;

    protected function setUp(): void
    {
        parent::setUp();
        $this->readyShop();
        $this->ledger = app(StockLedger::class);
    }

    public function test_reserve_and_release_are_idempotent_and_recorded(): void
    {
        $v = $this->variant(5);
        $order = $this->order([[$v, 2]]);

        $this->ledger->reserve($order);
        $this->ledger->reserve($order);
        $this->assertSame(3, $v->fresh()->stock);
        $this->assertTrue($order->fresh()->stock_held);

        $this->ledger->release($order);
        $this->ledger->release($order);
        $this->assertSame(5, $v->fresh()->stock);
        $this->assertSame([5, -2, 2], StockMovement::orderBy('id')->pluck('delta')->all());
    }

    public function test_shortage_throws_and_writes_nothing(): void
    {
        $a = $this->variant(10);
        $b = $this->variant(1);
        $order = $this->order([[$a, 2], [$b, 5]]);

        try {
            $this->ledger->reserve($order);
            $this->fail('Expected InsufficientStock');
        } catch (InsufficientStock $e) {
            $this->assertSame([$b->id, 5, 1], [$e->variantId, $e->requested, $e->available]);
        }

        $this->assertSame(10, $a->fresh()->stock, 'first line must be rolled back');
        $this->assertFalse($order->fresh()->stock_held);
        $this->assertSame(0, StockMovement::whereNotNull('order_id')->count());
    }

    public function test_second_order_cannot_take_the_last_unit(): void
    {
        $v = $this->variant(1);
        $this->ledger->reserve($this->order([[$v, 1]]));

        $this->expectException(InsufficientStock::class);
        $this->ledger->reserve($this->order([[$v, 1]]));
    }

    public function test_audit_passes_after_normal_use_and_catches_tampering(): void
    {
        $v = $this->variant(4);
        $order = $this->order([[$v, 3]]);
        $this->ledger->reserve($order);
        app(OrderWorkflow::class)->moveTo($order, OrderState::Cancelled);
        $this->ledger->reserve($this->order([[$v, 1]]));
        $this->assertSame([], $this->ledger->audit());

        DB::connection('tenant')->table('variants')->update(['stock' => 99]); // bypasses the ledger

        $this->assertSame(["variant {$v->id}: stock 99, ledger says 3"], $this->ledger->audit());
    }

    public function test_audit_flags_stock_released_behind_the_workflows_back(): void
    {
        $order = $this->order([[$this->variant(2), 1]]);
        $this->ledger->reserve($order);
        $this->ledger->release($order); // order is still "placed"

        $this->assertSame(["order {$order->id}: stock_held does not match state placed/pending"], $this->ledger->audit());
    }
}
