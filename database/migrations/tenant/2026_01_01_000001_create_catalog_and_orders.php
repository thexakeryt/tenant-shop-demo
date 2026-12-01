<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Tenant schema: runs on the "tenant" connection only. Money is integer cents. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->unsignedInteger('price_cents');
            $table->timestamps();
        });
        Schema::create('variants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->string('name')->default('');
            $table->unsignedInteger('price_cents')->nullable(); // null = product price
            $table->unsignedInteger('stock')->default(0);
            $table->timestamps();
        });
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->string('reference')->unique();
            $table->string('customer_name');
            $table->string('customer_email');
            $table->string('payment_method');
            $table->string('state')->default('placed');
            $table->string('payment_state')->default('pending');
            $table->unsignedBigInteger('total_cents')->default(0);
            $table->boolean('stock_held')->default(false);
            $table->timestamps();
            $table->index(['payment_state', 'created_at']);
        });
        Schema::create('order_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('variant_id')->constrained();
            $table->string('description');
            $table->unsignedInteger('unit_price_cents');
            $table->unsignedInteger('quantity');
            $table->timestamps();
        });
        Schema::create('order_state_history', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->string('field');
            $table->string('from');
            $table->string('to');
            $table->string('reason')->default('');
            $table->timestamp('created_at')->nullable();
        });
        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('variant_id')->constrained();
            $table->foreignId('order_id')->nullable()->constrained();
            $table->integer('delta');
            $table->string('reason');
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        foreach (['stock_movements', 'order_state_history', 'order_lines', 'orders', 'variants', 'products'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
