<?php

declare(strict_types=1);

return [
    // "sqlite": one file per shop under "path" (default, zero setup); "mysql": one schema per shop.
    'driver' => env('TENANCY_DRIVER', 'sqlite'),
    'path' => env('TENANCY_PATH', storage_path('tenants')),
    // MySQL only: connection used to CREATE/DROP tenant databases and as the template for "tenant".
    'server_connection' => env('TENANCY_SERVER_CONNECTION', 'mysql'),
    'migrations' => database_path('migrations/tenant'),
];
