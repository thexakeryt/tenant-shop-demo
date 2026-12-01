<?php

declare(strict_types=1);

namespace App\Domain;

use BackedEnum;

/**
 * Shared by the state enums: the workflow is the NEXT constant (state => allowed next states).
 * One rule - "is $to listed for the current state?" - rejects skipped, repeated,
 * out-of-order and after-final moves alike.
 */
trait TransitionsAsData
{
    /** A move to another enum type (e.g. a PaymentState for an OrderState) is never allowed. */
    public function canMoveTo(BackedEnum $to): bool
    {
        return $to instanceof self && in_array($to->value, self::NEXT[$this->value], true);
    }

    /** @return list<string> */
    public function allowedNext(): array
    {
        return self::NEXT[$this->value];
    }

    public function isFinal(): bool
    {
        return self::NEXT[$this->value] === [];
    }
}
