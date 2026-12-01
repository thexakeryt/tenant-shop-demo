<?php

declare(strict_types=1);

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Model;

/**
 * Append-only stock ledger: variants.stock must always equal the sum of its deltas.
 *
 * @property int $id
 * @property int $variant_id
 * @property int|null $order_id
 * @property int $delta
 * @property string $reason
 */
class StockMovement extends Model
{
    public const UPDATED_AT = null;

    protected $connection = 'tenant';

    protected $fillable = ['variant_id', 'order_id', 'delta', 'reason'];

    protected function casts(): array
    {
        return ['variant_id' => 'integer', 'order_id' => 'integer', 'delta' => 'integer'];
    }
}
