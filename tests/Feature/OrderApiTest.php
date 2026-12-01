<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\ShopStatus;
use App\Jobs\ProvisionShop;
use App\Models\Shop;
use App\Models\Tenant\IdempotencyKey;
use App\Models\Tenant\Order;
use App\Models\Tenant\Variant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Tests\Concerns\UsesTenantDatabase;
use Tests\TestCase;

class OrderApiTest extends TestCase
{
    use RefreshDatabase, UsesTenantDatabase;

    private function payload(Variant $variant, int $quantity = 1): array
    {
        return ['customer_name' => 'Ann', 'customer_email' => 'ann@example.com', 'payment_method' => 'card',
            'lines' => [['variant_id' => $variant->id, 'quantity' => $quantity]]];
    }

    public function test_create_shop_validates_and_queues_provisioning(): void
    {
        Bus::fake();
        Shop::create(['name' => 'X', 'slug' => 'taken']);

        $this->postJson('/api/shops', ['name' => '', 'slug' => 'Bad_Slug!'])->assertJsonValidationErrors(['name', 'slug']);
        $this->postJson('/api/shops', ['name' => 'Y', 'slug' => 'taken'])->assertJsonValidationErrors(['slug']);
        $this->postJson('/api/shops', ['name' => 'Y', 'slug' => 'admin'])->assertJsonValidationErrors(['slug']);
        $this->postJson('/api/shops', ['name' => 'Shop', 'slug' => 'my-shop'])
            ->assertStatus(202)->assertJson(['slug' => 'my-shop', 'status' => 'pending']);
        Bus::assertDispatched(ProvisionShop::class);
    }

    public function test_create_shop_end_to_end_with_sync_queue(): void
    {
        $id = $this->postJson('/api/shops', ['name' => 'Shop', 'slug' => 'live'])->json('id');

        $this->assertSame(ShopStatus::Ready, Shop::find($id)->status);
    }

    /** Review fix: prices and totals were floats. */
    public function test_place_order_uses_integer_cents_and_reserves_stock(): void
    {
        $shop = $this->readyShop();
        $cheap = $this->variant(9, priceCents: 10);
        $override = $this->variant(9, priceCents: 999, variantPriceCents: 1250);

        $this->postJson("/api/shops/{$shop->id}/orders", ['customer_name' => 'Ann', 'customer_email' => 'ann@example.com', 'payment_method' => 'card',
            'lines' => [['variant_id' => $cheap->id, 'quantity' => 3], ['variant_id' => $override->id, 'quantity' => 2]]])
            ->assertCreated()
            ->assertJson(['total_cents' => 2530, 'state' => 'placed', 'payment_state' => 'pending', 'stock_held' => true])
            ->assertJsonPath('lines.1.unit_price_cents', 1250);

        $this->assertSame([6, 7], [$cheap->fresh()->stock, $override->fresh()->stock]);
    }

    /** Review fix: a line without a variant used to bypass variant stock. */
    public function test_line_without_variant_is_rejected(): void
    {
        $shop = $this->readyShop();
        $v = $this->variant(5);

        $this->postJson("/api/shops/{$shop->id}/orders", ['customer_name' => 'Ann', 'customer_email' => 'ann@example.com',
            'payment_method' => 'invoice', 'lines' => [['product_id' => $v->product_id, 'quantity' => 1]]])
            ->assertStatus(422)->assertJsonValidationErrors(['lines.0.variant_id']);
        $this->assertSame(5, $v->fresh()->stock);
    }

    public function test_over_stock_is_rejected_and_nothing_is_saved(): void
    {
        $shop = $this->readyShop();
        $v = $this->variant(1);

        $this->postJson("/api/shops/{$shop->id}/orders", $this->payload($v, 2))->assertStatus(422)->assertJson(['available' => 1]);

        $this->assertSame([0, 1], [Order::count(), $v->fresh()->stock]);
    }

    public function test_validation_and_shop_not_ready(): void
    {
        $shop = $this->readyShop();
        $this->postJson("/api/shops/{$shop->id}/orders", ['customer_email' => 'nope', 'lines' => []])
            ->assertJsonValidationErrors(['customer_name', 'customer_email', 'payment_method', 'lines']);

        $pending = Shop::create(['name' => 'P', 'slug' => 'pending']);
        $this->postJson("/api/shops/{$pending->id}/orders", $this->payload($this->variant(1)))->assertStatus(409);
    }

    public function test_same_idempotency_key_and_payload_replays_without_reserving_again(): void
    {
        $shop = $this->readyShop();
        $v = $this->variant(5);

        $first = $this->postJson("/api/shops/{$shop->id}/orders", $this->payload($v, 2), ['Idempotency-Key' => 'k-1'])->assertCreated();
        $again = $this->postJson("/api/shops/{$shop->id}/orders", $this->payload($v, 2), ['Idempotency-Key' => 'k-1'])->assertCreated();

        $this->assertSame($first->json(), $again->json());
        $this->assertSame([1, 3], [Order::count(), $v->fresh()->stock]);
    }

    public function test_same_idempotency_key_with_different_payload_conflicts(): void
    {
        $shop = $this->readyShop();
        $v = $this->variant(5);
        $this->postJson("/api/shops/{$shop->id}/orders", $this->payload($v, 1), ['Idempotency-Key' => 'k-2'])->assertCreated();

        $this->postJson("/api/shops/{$shop->id}/orders", $this->payload($v, 2), ['Idempotency-Key' => 'k-2'])->assertStatus(409);
        $this->postJson("/api/shops/{$shop->id}/orders", $this->payload($v, 1))->assertCreated(); // no key: a new order

        $this->assertSame([2, 3], [Order::count(), $v->fresh()->stock]);
    }

    public function test_unknown_variant_is_404_and_the_order_is_rolled_back(): void
    {
        $shop = $this->readyShop();
        $v = $this->variant(5);
        $payload = $this->payload($v, 1);
        $payload['lines'][] = ['variant_id' => 999, 'quantity' => 1];

        $this->postJson("/api/shops/{$shop->id}/orders", $payload, ['Idempotency-Key' => 'k-3'])->assertNotFound();

        $this->assertSame([0, 0, 5], [Order::count(), IdempotencyKey::count(), $v->fresh()->stock]);
    }

    public function test_idempotency_key_must_be_1_to_100_characters(): void
    {
        $shop = $this->readyShop();
        $v = $this->variant(5);

        $this->postJson("/api/shops/{$shop->id}/orders", $this->payload($v), ['Idempotency-Key' => str_repeat('k', 101)])->assertStatus(422);
        $this->postJson("/api/shops/{$shop->id}/orders", $this->payload($v), ['Idempotency-Key' => str_repeat('k', 100)])->assertCreated();

        $this->assertSame([1, 4], [Order::count(), $v->fresh()->stock]);
    }
}
