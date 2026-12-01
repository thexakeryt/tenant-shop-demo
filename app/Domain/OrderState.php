<?php

declare(strict_types=1);

namespace App\Domain;

/** Fulfilment state of an order. */
enum OrderState: string
{
    use TransitionsAsData;

    case Placed = 'placed';
    case Confirmed = 'confirmed';
    case Packed = 'packed';
    case Shipped = 'shipped';
    case Delivered = 'delivered';
    case Cancelled = 'cancelled';
    case Returned = 'returned';

    public const NEXT = [
        'placed' => ['confirmed', 'cancelled'],
        'confirmed' => ['packed', 'cancelled'],
        'packed' => ['shipped', 'cancelled'],
        'shipped' => ['delivered', 'returned'],
        'delivered' => ['returned'],
        'cancelled' => ['placed'], // reopen: stock is reserved again, strictly
        'returned' => [],
    ];

    public function holdsStock(): bool
    {
        return $this !== self::Cancelled && $this !== self::Returned;
    }
}
