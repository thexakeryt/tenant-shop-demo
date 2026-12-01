<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\InvalidOrderTransition;
use App\Domain\OrderState;
use App\Domain\PaymentState;
use App\Domain\Reservation;
use App\Models\Tenant\Order;
use App\Models\Tenant\OrderLine;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class WorkflowAsDataTest extends TestCase
{
    public static function rejectedMoves(): array
    {
        return [
            'skipped step' => [OrderState::Placed, OrderState::Packed],
            'repeated step' => [OrderState::Confirmed, OrderState::Confirmed],
            'out of order' => [OrderState::Packed, OrderState::Confirmed],
            'after final' => [OrderState::Returned, OrderState::Placed],
            'cancel after shipping' => [OrderState::Shipped, OrderState::Cancelled],
        ];
    }

    #[DataProvider('rejectedMoves')]
    public function test_one_rule_rejects_every_kind_of_bad_move(OrderState $from, OrderState $to): void
    {
        $this->assertFalse($from->canMoveTo($to));
    }

    public function test_every_listed_move_is_allowed_and_points_to_a_real_state(): void
    {
        foreach ([OrderState::class, PaymentState::class] as $enum) {
            $this->assertSame(array_column($enum::cases(), 'value'), array_keys($enum::NEXT), "$enum: every case needs a NEXT entry");
            foreach ($enum::cases() as $from) {
                foreach ($from->allowedNext() as $to) {
                    $this->assertTrue($from->canMoveTo($enum::from($to)));
                }
            }
        }
    }

    public function test_payment_moves_and_stock_holding(): void
    {
        $this->assertTrue(PaymentState::Pending->canMoveTo(PaymentState::Failed));
        $this->assertFalse(PaymentState::Paid->canMoveTo(PaymentState::Failed), 'a late expiry must not fail a paid order');
        $this->assertTrue(PaymentState::Failed->isFinal());
        $this->assertFalse(OrderState::Cancelled->holdsStock());
        $this->assertFalse(PaymentState::Refunded->holdsStock());
        $this->assertTrue(OrderState::Shipped->holdsStock());
    }

    public function test_a_state_never_moves_to_a_value_of_the_other_enum(): void
    {
        foreach (OrderState::cases() as $from) {
            foreach (PaymentState::cases() as $to) {
                $this->assertFalse($from->canMoveTo($to), "{$from->value} -> payment {$to->value}");
                $this->assertFalse($to->canMoveTo($from), "payment {$to->value} -> {$from->value}");
            }
        }
    }

    public function test_exception_carries_typed_context(): void
    {
        $e = InvalidOrderTransition::create(7, 'state', 'placed', 'packed', ['confirmed', 'cancelled']);

        $this->assertSame([7, 'state', 'placed', 'packed', ['confirmed', 'cancelled']], [$e->orderId, $e->field, $e->from, $e->to, $e->allowed]);
        $this->assertSame('Order #7: state cannot move from "placed" to "packed" (allowed: confirmed, cancelled)', $e->getMessage());
        $this->assertStringContainsString('"returned" is final', InvalidOrderTransition::create(1, 'state', 'returned', 'placed', [])->getMessage());
    }

    public function test_reservation_merges_lines_and_sorts_by_variant(): void
    {
        $order = (new Order)->setRelation('lines', collect([
            new OrderLine(['variant_id' => 5, 'quantity' => 1]),
            new OrderLine(['variant_id' => 2, 'quantity' => 3]),
            new OrderLine(['variant_id' => 5, 'quantity' => 2]),
        ]));

        $this->assertSame([2 => 3, 5 => 3], Reservation::forOrder($order)->quantities);
    }
}
