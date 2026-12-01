<?php

declare(strict_types=1);

// Child process for LastUnitRaceTest: boot, connect, wait for the shared start time, then place
// an order for one unit through OrderPlacement (order + reservation in one transaction), so the
// losing process leaves no order behind.
// Usage: php reserve-worker.php <shopId> <variantId> <startAtMicrotime>

use App\Domain\InsufficientStock;
use App\Models\Shop;
use App\Services\OrderPlacement;
use App\Services\TenantDatabase;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $shopId, $variantId, $startAt] = $argv;
$app->make(TenantDatabase::class)->connect(Shop::findOrFail((int) $shopId));
DB::connection('tenant')->getPdo(); // connected before the start line

while (microtime(true) < (float) $startAt) {
    usleep(200);
}

try {
    $app->make(OrderPlacement::class)->place([
        'customer_name' => 'R', 'customer_email' => 'r@example.com', 'payment_method' => 'invoice',
        'lines' => [['variant_id' => (int) $variantId, 'quantity' => 1]],
    ]);
    echo 'reserved';
} catch (InsufficientStock) {
    echo 'short';
} catch (Throwable $e) {
    fwrite(STDERR, $e::class.': '.$e->getMessage());
    exit(1);
}
