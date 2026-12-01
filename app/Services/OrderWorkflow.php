<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\InsufficientStock;
use App\Domain\InvalidOrderTransition;
use App\Domain\OrderState;
use App\Domain\PaymentState;
use App\Models\Tenant\Order;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;

/**
 * The only way to change an order's state or payment_state. One tenant transaction with the
 * order row locked: the move is validated against the locked row, history and stock are
 * written in the same transaction, a rejected or failing move changes nothing.
 */
final class OrderWorkflow
{
    public function __construct(private readonly StockLedger $stock, private readonly LoggerInterface $log) {}

    /** @throws InvalidOrderTransition|InsufficientStock */
    public function moveTo(Order $order, OrderState $to, string $reason = ''): Order
    {
        return $this->apply($order, 'state', $to, $reason);
    }

    /** @throws InvalidOrderTransition */
    public function setPayment(Order $order, PaymentState $to, string $reason = ''): Order
    {
        return $this->apply($order, 'payment_state', $to, $reason);
    }

    private function apply(Order $order, string $field, OrderState|PaymentState $to, string $reason): Order
    {
        $context = ['order_id' => $order->id, 'field' => $field, 'to' => $to->value, 'reason' => $reason];
        try {
            [$updated, $from] = DB::connection('tenant')->transaction(function () use ($order, $field, $to, $reason) {
                $locked = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
                $from = $field === 'state' ? $locked->state : $locked->payment_state;
                if (! $from->canMoveTo($to)) {
                    throw InvalidOrderTransition::create($locked->id, $field, $from->value, $to->value, $from->allowedNext());
                }
                $locked->update([$field => $to]);
                $locked->history()->create(['field' => $field, 'from' => $from->value, 'to' => $to->value, 'reason' => $reason]);
                $locked->holdsStock() ? $this->stock->reserve($locked) : $this->stock->release($locked);

                return [$locked->refresh(), $from];
            });
        } catch (InvalidOrderTransition|InsufficientStock $e) {
            $this->log->error('order.transition_rejected', $context + ['exception' => $e]);

            throw $e;
        }
        $this->log->info('order.transition', $context + ['from' => $from->value]);

        return $updated;
    }
}
