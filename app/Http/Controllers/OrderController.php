<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\InsufficientStock;
use App\Models\Shop;
use App\Models\Tenant\IdempotencyKey;
use App\Services\OrderPlacement;
use App\Services\TenantDatabase;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class OrderController extends Controller
{
    public function store(Request $request, Shop $shop, TenantDatabase $tenants, OrderPlacement $placement): JsonResponse
    {
        abort_unless($shop->isReady(), 409, 'Shop is not provisioned yet.');
        /** @var array{customer_name: string, customer_email: string, payment_method: string, lines: list<array{variant_id: int, quantity: int}>} $data */
        $data = $request->validate([
            'customer_name' => ['required', 'string', 'max:100'],
            'customer_email' => ['required', 'email'],
            'payment_method' => ['required', 'in:invoice,card'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.variant_id' => ['required', 'integer'], // stock lives on variants only
            'lines.*.quantity' => ['required', 'integer', 'min:1', 'max:999'],
        ]);
        $key = $request->header('Idempotency-Key');
        abort_if($key !== null && ($key === '' || strlen($key) > 100), 422, 'Idempotency-Key must be 1-100 characters.');
        $hash = hash('sha256', (string) json_encode($data)); // validated() is ordered by the rules, so this is canonical

        $tenants->connect($shop);
        if ($key !== null && ($replay = $this->replay($key, $hash))) {
            return $replay;
        }

        try {
            $body = DB::connection('tenant')->transaction(function () use ($placement, $data, $key, $hash) {
                $body = $placement->place($data)->refresh()->load('lines')->toArray();
                if ($key !== null) {
                    IdempotencyKey::create(['key' => $key, 'request_hash' => $hash, 'response_json' => json_encode($body)]);
                }

                return $body;
            });
        } catch (InsufficientStock $e) {
            return response()->json(['message' => $e->getMessage(), 'variant_id' => $e->variantId, 'available' => $e->available], 422);
        } catch (UniqueConstraintViolationException $e) {
            // A concurrent request with the same key committed first; our order was rolled back.
            return ($key !== null ? $this->replay($key, $hash) : null) ?? throw $e;
        }

        return response()->json($body, 201);
    }

    private function replay(string $key, string $hash): ?JsonResponse
    {
        $stored = IdempotencyKey::find($key);
        if ($stored === null) {
            return null;
        }
        if (! hash_equals($stored->request_hash, $hash)) {
            return response()->json(['message' => 'Idempotency-Key was already used with a different request.'], 409);
        }

        return response()->json(json_decode($stored->response_json, true), 201);
    }
}
