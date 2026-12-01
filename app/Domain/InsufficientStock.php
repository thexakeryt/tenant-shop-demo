<?php

declare(strict_types=1);

namespace App\Domain;

use App\Models\Tenant\Variant;
use RuntimeException;

final class InsufficientStock extends RuntimeException
{
    private function __construct(string $message, public readonly int $variantId, public readonly int $requested, public readonly int $available)
    {
        parent::__construct($message);
    }

    public static function forVariant(Variant $variant, int $requested): self
    {
        return new self("Not enough stock for \"{$variant->label()}\": {$requested} requested, {$variant->stock} available",
            (int) $variant->id, $requested, (int) $variant->stock);
    }
}
