<?php

declare(strict_types=1);

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Model;

/** One row per successful transition, written in the same transaction as the change. */
class StateChange extends Model
{
    public const UPDATED_AT = null;

    protected $connection = 'tenant';

    protected $table = 'order_state_history';

    protected $fillable = ['order_id', 'field', 'from', 'to', 'reason'];
}
