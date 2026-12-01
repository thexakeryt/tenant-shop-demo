<?php

declare(strict_types=1);

use App\Http\Controllers\OrderController;
use App\Http\Controllers\ShopController;
use Illuminate\Support\Facades\Route;

Route::post('/shops', [ShopController::class, 'store']);
Route::post('/shops/{shop}/orders', [OrderController::class, 'store']);
