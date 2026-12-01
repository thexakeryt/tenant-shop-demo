<?php

declare(strict_types=1);

namespace App\Models\Tenant;

use App\Domain\OrderState;
use App\Domain\PaymentState;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** state / payment_state change only through OrderWorkflow; new orders get the DB defaults. */
class Order extends Model
{
    protected $connection = 'tenant';

    protected $fillable = ['reference', 'customer_name', 'customer_email', 'payment_method', 'state', 'payment_state', 'total_cents', 'stock_held'];

    protected function casts(): array
    {
        return ['state' => OrderState::class, 'payment_state' => PaymentState::class, 'total_cents' => 'integer', 'stock_held' => 'boolean'];
    }

    public function lines(): HasMany
    {
        return $this->hasMany(OrderLine::class);
    }

    public function history(): HasMany
    {
        return $this->hasMany(StateChange::class);
    }

    public function holdsStock(): bool
    {
        return $this->state->holdsStock() && $this->payment_state->holdsStock();
    }
}
