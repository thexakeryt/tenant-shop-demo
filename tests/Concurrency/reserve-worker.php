<?php

declare(strict_types=1);

// Child process for LastUnitRaceTest: boot, connect, wait for the shared start time, reserve.
// Usage: php reserve-worker.php <shopId> <orderId> <startAtMicrotime>

use App\Domain\InsufficientStock;
use App\Models\Shop;
use App\Models\Tenant\Order;
use App\Services\StockLedger;
use App\Services\TenantDatabase;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $shopId, $orderId, $startAt] = $argv;
$app->make(TenantDatabase::class)->connect(Shop::findOrFail((int) $shopId));
$order = Order::findOrFail((int) $orderId);
DB::connection('tenant')->getPdo(); // connected before the start line

while (microtime(true) < (float) $startAt) {
    usleep(200);
}

try {
    $app->make(StockLedger::class)->reserve($order);
    echo 'reserved';
} catch (InsufficientStock) {
    echo 'short';
} catch (Throwable $e) {
    fwrite(STDERR, $e::class.': '.$e->getMessage());
    exit(1);
}
