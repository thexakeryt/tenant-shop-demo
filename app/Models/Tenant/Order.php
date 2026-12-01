<?php

declare(strict_types=1);

namespace App\Models\Tenant;

use App\Domain\OrderState;
use App\Domain\PaymentState;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * state / payment_state change only through OrderWorkflow; new orders get the DB defaults.
 *
 * @property int $id
 * @property string $reference
 * @property string $customer_name
 * @property string $customer_email
 * @property string $payment_method
 * @property OrderState $state
 * @property PaymentState $payment_state
 * @property int $total_cents
 * @property bool $stock_held
 * @property-read Collection<int, OrderLine> $lines
 */
class Order extends Model
{
    protected $connection = 'tenant';

    protected $fillable = ['reference', 'customer_name', 'customer_email', 'payment_method', 'state', 'payment_state', 'total_cents', 'stock_held'];

    protected function casts(): array
    {
        return ['state' => OrderState::class, 'payment_state' => PaymentState::class, 'total_cents' => 'integer', 'stock_held' => 'boolean'];
    }

    /** @return HasMany<OrderLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(OrderLine::class);
    }

    /** @return HasMany<StateChange, $this> */
    public function history(): HasMany
    {
        return $this->hasMany(StateChange::class);
    }

    public function holdsStock(): bool
    {
        return $this->state->holdsStock() && $this->payment_state->holdsStock();
    }
}
