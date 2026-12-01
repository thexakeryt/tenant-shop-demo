<?php

declare(strict_types=1);

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Model;

class OrderLine extends Model
{
    protected $connection = 'tenant';

    protected $fillable = ['order_id', 'variant_id', 'description', 'unit_price_cents', 'quantity'];

    protected function casts(): array
    {
        return ['unit_price_cents' => 'integer', 'quantity' => 'integer'];
    }
}
