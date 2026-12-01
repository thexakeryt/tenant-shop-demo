<?php

declare(strict_types=1);

namespace App\Domain;

use App\Models\Tenant\Order;

/**
 * What an order needs from stock: quantity per variant, lines of the same variant merged,
 * sorted by variant id so every process locks rows in the same order (no deadlocks).
 */
final class Reservation
{
    /** @param array<int, int> $quantities variant id => quantity */
    private function __construct(public readonly array $quantities) {}

    public static function forOrder(Order $order): self
    {
        $quantities = [];
        foreach ($order->lines as $line) {
            $quantities[(int) $line->variant_id] = ($quantities[(int) $line->variant_id] ?? 0) + (int) $line->quantity;
        }
        ksort($quantities);

        return new self($quantities);
    }
}
