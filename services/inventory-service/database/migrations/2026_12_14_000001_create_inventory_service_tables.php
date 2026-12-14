<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('inventory_items', function (Blueprint $table) {
            $table->id();
            $table->string('sku')->unique();
            $table->string('name');
            $table->unsignedInteger('stock_available');
            $table->unsignedInteger('stock_reserved')->default(0);
            $table->timestamps();
        });

        Schema::create('stock_reservations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id')->unique();
            $table->string('sku');
            $table->unsignedInteger('quantity');
            $table->string('status')->default('RESERVED'); // RESERVED | RELEASED
            $table->timestamps();
        });

        Schema::create('outbox_messages', function (Blueprint $table) {
            $table->id();
            $table->uuid('event_id')->unique();
            $table->string('event_type');
            $table->uuid('correlation_id');
            $table->json('payload');
            $table->timestamp('published_at')->nullable()->index();
            $table->timestamps();
        });

        Schema::create('processed_events', function (Blueprint $table) {
            $table->uuid('event_id')->primary();
            $table->string('event_type');
            $table->uuid('correlation_id');
            $table->timestamp('processed_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('processed_events');
        Schema::dropIfExists('outbox_messages');
        Schema::dropIfExists('stock_reservations');
        Schema::dropIfExists('inventory_items');
    }
};
