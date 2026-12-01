<?php

declare(strict_types=1);

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The sellable unit. Stock lives only here and changes only through StockLedger.
 *
 * @property int $id
 * @property int $product_id
 * @property string $name
 * @property int|null $price_cents null = product price
 * @property int $stock
 * @property-read Product $product
 */
class Variant extends Model
{
    protected $connection = 'tenant';

    protected $fillable = ['product_id', 'name', 'price_cents', 'stock'];

    protected function casts(): array
    {
        return ['price_cents' => 'integer', 'stock' => 'integer'];
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function unitPriceCents(): int
    {
        return $this->price_cents ?? $this->product->price_cents;
    }

    public function label(): string
    {
        return trim($this->product->name.' / '.$this->name, ' /');
    }
}
