<?php

declare(strict_types=1);

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Model;

/**
 * @property string $key
 * @property string $request_hash
 * @property string $response_json
 */
class IdempotencyKey extends Model
{
    public const UPDATED_AT = null;

    public $incrementing = false;

    protected $connection = 'tenant';

    protected $primaryKey = 'key';

    protected $keyType = 'string';

    protected $fillable = ['key', 'request_hash', 'response_json'];
}
