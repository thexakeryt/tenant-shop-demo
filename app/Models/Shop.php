<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\ShopStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Central registry entry; the shop's catalogue and orders live in its own tenant database.
 *
 * @property int $id
 * @property string $name
 * @property string $slug
 * @property ShopStatus $status
 * @property string|null $database
 * @property string|null $failure_reason
 * @property Carbon|null $provisioned_at
 */
class Shop extends Model
{
    protected $fillable = ['name', 'slug', 'status', 'database', 'failure_reason', 'provisioned_at'];

    protected $attributes = ['status' => 'pending'];

    protected function casts(): array
    {
        return ['status' => ShopStatus::class, 'provisioned_at' => 'datetime'];
    }

    public function isReady(): bool
    {
        return $this->status === ShopStatus::Ready;
    }
}
