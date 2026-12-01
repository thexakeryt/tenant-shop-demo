<?php

declare(strict_types=1);

namespace App\Domain;

/** Money state of an order, independent of fulfilment. */
enum PaymentState: string
{
    use TransitionsAsData;

    case Pending = 'pending';
    case Paid = 'paid';
    case Failed = 'failed';
    case Refunded = 'refunded';

    public const NEXT = [
        'pending' => ['paid', 'failed'],
        'paid' => ['refunded'],
        'failed' => [],
        'refunded' => [],
    ];

    public function holdsStock(): bool
    {
        return $this === self::Pending || $this === self::Paid;
    }
}
