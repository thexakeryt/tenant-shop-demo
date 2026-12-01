<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schedule;

Schedule::command('orders:release-expired')->everyMinute()->withoutOverlapping();
Schedule::command('stock:audit')->hourly();
