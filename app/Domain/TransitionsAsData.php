<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * Shared by the state enums: the workflow is the NEXT constant (state => allowed next states).
 * One rule - "is $to listed for the current state?" - rejects skipped, repeated,
 * out-of-order and after-final moves alike.
 */
trait TransitionsAsData
{
    public function canMoveTo(self $to): bool
    {
        return in_array($to->value, self::NEXT[$this->value], true);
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
