<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Jobs\ProvisionShop;
use App\Models\Shop;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ShopController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        /** @var array{name: string, slug: string} $data */
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'slug' => ['required', 'string', 'min:3', 'max:30', 'regex:/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?$/', 'not_in:www,api,admin', 'unique:shops,slug'],
        ]);

        $shop = Shop::create($data);
        ProvisionShop::dispatch($shop);

        return response()->json($shop->refresh()->only(['id', 'slug', 'status']), 202);
    }
}
