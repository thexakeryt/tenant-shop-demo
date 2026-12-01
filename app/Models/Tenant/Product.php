<?php

declare(strict_types=1);

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $name
 * @property int $price_cents
 */
class Product extends Model
{
    protected $connection = 'tenant';

    protected $fillable = ['name', 'price_cents'];

    protected function casts(): array
    {
        return ['price_cents' => 'integer'];
    }

    /** @return HasMany<Variant, $this> */
    public function variants(): HasMany
    {
        return $this->hasMany(Variant::class);
    }
}
