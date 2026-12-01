<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\InsufficientStock;
use App\Models\Tenant\Order;
use App\Models\Tenant\Variant;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class OrderPlacement
{
    public function __construct(private readonly StockLedger $stock) {}

    /**
     * Creates the order with integer-cent prices and reserves its stock; all or nothing.
     *
     * @param  array{customer_name: string, customer_email: string, payment_method: string, lines: list<array{variant_id: int, quantity: int}>}  $data
     *
     * @throws InsufficientStock
     */
    public function place(array $data): Order
    {
        return DB::connection('tenant')->transaction(function () use ($data) {
            // Lock the variants first, in id order. Inserting order lines takes a shared lock on the
            // variant row (foreign key check); upgrading it later in StockLedger::reserve() deadlocks
            // when two orders race for the same variant (found by the MySQL concurrency test).
            $ids = array_values(array_unique(array_map(fn (array $row) => (int) $row['variant_id'], $data['lines'])));
            sort($ids);
            $variants = Variant::with('product')->whereKey($ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            $order = Order::create([
                'reference' => (string) Str::ulid(),
                'customer_name' => $data['customer_name'],
                'customer_email' => $data['customer_email'],
                'payment_method' => $data['payment_method'],
            ]);
            $total = 0;
            foreach ($data['lines'] as $row) {
                $variant = $variants->get((int) $row['variant_id']) ?? throw (new ModelNotFoundException)->setModel(Variant::class, [$row['variant_id']]);
                $price = $variant->unitPriceCents();
                $order->lines()->create(['variant_id' => $variant->id, 'description' => $variant->label(),
                    'unit_price_cents' => $price, 'quantity' => $row['quantity']]);
                $total += $price * $row['quantity'];
            }
            $order->update(['total_cents' => $total]);
            $this->stock->reserve($order);

            return $order;
        });
    }
}
