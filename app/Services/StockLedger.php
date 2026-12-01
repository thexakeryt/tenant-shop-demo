<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\InsufficientStock;
use App\Domain\Reservation;
use App\Models\Tenant\Order;
use App\Models\Tenant\StockMovement;
use App\Models\Tenant\Variant;
use Illuminate\Support\Facades\DB;

/**
 * The only writer of variants.stock. Every change is a ledger row written in the same
 * tenant transaction, under row locks (order first, then variants in id order).
 */
final class StockLedger
{
    public function receive(Variant $variant, int $quantity, string $reason = 'received'): void
    {
        DB::connection('tenant')->transaction(function () use ($variant, $quantity, $reason) {
            $locked = Variant::whereKey($variant->getKey())->lockForUpdate()->firstOrFail();
            $locked->update(['stock' => $locked->stock + $quantity]);
            StockMovement::create(['variant_id' => $locked->id, 'delta' => $quantity, 'reason' => $reason]);
        });
    }

    /** All lines or nothing; never clamps. Idempotent via orders.stock_held. @throws InsufficientStock */
    public function reserve(Order $order): void
    {
        $this->apply($order, hold: true);
    }

    public function release(Order $order): void
    {
        $this->apply($order, hold: false);
    }

    private function apply(Order $order, bool $hold): void
    {
        DB::connection('tenant')->transaction(function () use ($order, $hold) {
            $order = Order::whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            if ($order->stock_held === $hold) {
                return;
            }
            foreach (Reservation::forOrder($order)->quantities as $variantId => $quantity) {
                $variant = Variant::whereKey($variantId)->lockForUpdate()->firstOrFail();
                if ($hold && $variant->stock < $quantity) {
                    throw InsufficientStock::forVariant($variant, $quantity);
                }
                $delta = $hold ? -$quantity : $quantity;
                $variant->update(['stock' => $variant->stock + $delta]);
                StockMovement::create(['variant_id' => $variantId, 'order_id' => $order->id, 'delta' => $delta, 'reason' => $hold ? 'reserve' : 'release']);
            }
            $order->update(['stock_held' => $hold]);
        });
    }

    /**
     * Reconciliation: stock == sum of ledger deltas, never negative, and every order's net
     * movement matches whether it currently holds stock.
     *
     * @return list<string> violations (empty = consistent)
     */
    public function audit(): array
    {
        $problems = [];
        $ledger = StockMovement::query()->selectRaw('variant_id, SUM(delta) AS total')->groupBy('variant_id')->pluck('total', 'variant_id');
        foreach (Variant::all() as $variant) {
            $expected = self::int($ledger[$variant->id] ?? 0);
            if ($variant->stock !== $expected || $variant->stock < 0) {
                $problems[] = "variant {$variant->id}: stock {$variant->stock}, ledger says {$expected}";
            }
        }
        foreach (Order::with('lines')->get() as $order) {
            $net = self::int(StockMovement::where('order_id', $order->id)->sum('delta'));
            $expected = $order->stock_held ? -self::int($order->lines->sum('quantity')) : 0;
            if ($net !== $expected) {
                $problems[] = "order {$order->id}: net movement {$net}, expected {$expected}";
            }
            if ($order->stock_held !== $order->holdsStock()) {
                $problems[] = "order {$order->id}: stock_held does not match state {$order->state->value}/{$order->payment_state->value}";
            }
        }

        return $problems;
    }

    /** Aggregates come back from the driver as int, numeric string or null (no rows). */
    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
