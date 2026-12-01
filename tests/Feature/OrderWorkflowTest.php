<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\InsufficientStock;
use App\Domain\InvalidOrderTransition;
use App\Domain\OrderState;
use App\Domain\PaymentState;
use App\Services\OrderWorkflow;
use App\Services\StockLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\UsesTenantDatabase;
use Tests\Support\RecordingLogger;
use Tests\TestCase;

class OrderWorkflowTest extends TestCase
{
    use RefreshDatabase, UsesTenantDatabase;

    private OrderWorkflow $workflow;

    private RecordingLogger $log;

    protected function setUp(): void
    {
        parent::setUp();
        $this->readyShop();
        $this->workflow = new OrderWorkflow(app(StockLedger::class), $this->log = new RecordingLogger);
    }

    public function test_cancel_releases_reopen_reserves_and_history_is_written(): void
    {
        $v = $this->variant(5);
        $order = $this->order([[$v, 2]]);
        app(StockLedger::class)->reserve($order);

        $this->workflow->moveTo($order, OrderState::Cancelled, 'customer asked');
        $this->assertSame(5, $v->fresh()->stock);
        $order = $this->workflow->moveTo($order, OrderState::Placed, 'reopened');
        $this->assertSame(3, $v->fresh()->stock);

        $this->assertSame([['placed', 'cancelled', 'customer asked'], ['cancelled', 'placed', 'reopened']],
            $order->history()->orderBy('id')->get()->map(fn ($h) => [$h->from, $h->to, $h->reason])->all());
    }

    public function test_successful_and_rejected_moves_are_logged(): void
    {
        $order = $this->order([[$this->variant(5), 1]]);

        $this->workflow->moveTo($order, OrderState::Confirmed);
        try {
            $this->workflow->moveTo($order, OrderState::Delivered);
        } catch (InvalidOrderTransition) {
        }

        [$ok, $rejected] = $this->log->records;
        $this->assertSame(['info', 'order.transition', 'placed', 'confirmed'], [$ok['level'], $ok['message'], $ok['context']['from'], $ok['context']['to']]);
        $this->assertSame(['error', 'order.transition_rejected'], [$rejected['level'], $rejected['message']]);
        $this->assertInstanceOf(InvalidOrderTransition::class, $rejected['context']['exception']);
    }

    public function test_rejected_move_changes_nothing(): void
    {
        $order = $this->order([[$this->variant(5), 1]]);

        try {
            $this->workflow->moveTo($order, OrderState::Shipped);
            $this->fail('Expected InvalidOrderTransition');
        } catch (InvalidOrderTransition $e) {
            $this->assertSame(['confirmed', 'cancelled'], $e->allowed);
        }

        $this->assertSame(OrderState::Placed, $order->fresh()->state);
        $this->assertSame(0, $order->history()->count());
    }

    /** Review fix: reopening used to clamp stock to 0 (silent oversell). */
    public function test_reopen_is_strict_and_atomic(): void
    {
        $v = $this->variant(5);
        $order = $this->order([[$v, 2]]);
        app(StockLedger::class)->reserve($order);
        $this->workflow->moveTo($order, OrderState::Cancelled);
        app(StockLedger::class)->reserve($this->order([[$v, 4]])); // someone else takes 4 -> 1 left

        try {
            $this->workflow->moveTo($order, OrderState::Placed);
            $this->fail('Reopen must throw when stock is short');
        } catch (InsufficientStock $e) {
            $this->assertSame(1, $e->available);
        }

        $order->refresh();
        $this->assertSame(1, $v->fresh()->stock, 'stock must not be clamped');
        $this->assertSame(OrderState::Cancelled, $order->state, 'state must roll back with the failed reservation');
        $this->assertFalse($order->stock_held);
        $this->assertSame(1, $order->history()->count(), 'no history row for the failed reopen');
    }

    /** Review fix: the move used to be validated against a possibly stale model. */
    public function test_move_is_checked_against_the_locked_row(): void
    {
        $stale = $this->order([[$this->variant(5), 1]]);
        $this->workflow->moveTo($stale->fresh(), OrderState::Confirmed);
        $this->workflow->moveTo($stale->fresh(), OrderState::Packed);

        $this->expectException(InvalidOrderTransition::class);
        try {
            $this->workflow->moveTo($stale, OrderState::Confirmed); // $stale still says "placed"
        } finally {
            $this->assertSame(OrderState::Packed, $stale->fresh()->state);
        }
    }

    public function test_failed_payment_releases_stock_and_paid_cannot_fail(): void
    {
        $v = $this->variant(3);
        $failed = $this->order([[$v, 1]], 'card');
        $paid = $this->order([[$v, 1]], 'card');
        app(StockLedger::class)->reserve($failed);
        app(StockLedger::class)->reserve($paid);

        $this->workflow->setPayment($failed, PaymentState::Failed);
        $this->workflow->setPayment($paid, PaymentState::Paid);
        $this->assertSame(2, $v->fresh()->stock);

        $this->expectException(InvalidOrderTransition::class);
        $this->workflow->setPayment($paid, PaymentState::Failed);
    }
}
