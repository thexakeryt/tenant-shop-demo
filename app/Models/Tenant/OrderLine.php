<?php

declare(strict_types=1);

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $order_id
 * @property int $variant_id
 * @property string $description
 * @property int $unit_price_cents
 * @property int $quantity
 */
class OrderLine extends Model
{
    protected $connection = 'tenant';

    protected $fillable = ['order_id', 'variant_id', 'description', 'unit_price_cents', 'quantity'];

    protected function casts(): array
    {
        return ['order_id' => 'integer', 'variant_id' => 'integer', 'unit_price_cents' => 'integer', 'quantity' => 'integer'];
    }
}
