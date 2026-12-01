<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\ShopStatus;
use Illuminate\Database\Eloquent\Model;

/** Central registry entry; the shop's catalogue and orders live in its own tenant database. */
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
