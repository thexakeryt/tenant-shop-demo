<?php

declare(strict_types=1);

namespace App\Domain;

use DomainException;

final class InvalidOrderTransition extends DomainException
{
    /** @param list<string> $allowed */
    private function __construct(
        string $message,
        public readonly int $orderId,
        public readonly string $field,
        public readonly string $from,
        public readonly string $to,
        public readonly array $allowed,
    ) {
        parent::__construct($message);
    }

    /** @param list<string> $allowed */
    public static function create(int $orderId, string $field, string $from, string $to, array $allowed): self
    {
        $hint = $allowed === [] ? "\"{$from}\" is final" : 'allowed: '.implode(', ', $allowed);

        return new self("Order #{$orderId}: {$field} cannot move from \"{$from}\" to \"{$to}\" ({$hint})", $orderId, $field, $from, $to, $allowed);
    }
}
