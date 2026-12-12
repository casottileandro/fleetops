<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A driver's price offered to a passenger, before the trip is confirmed.
 * No purchase rate or transaction is created by this migration.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('passenger_fare_proposals')) {
            return;
        }

        Schema::create('passenger_fare_proposals', function (Blueprint $table) {
            $table->increments('id');
            $table->uuid('uuid')->unique();
            $table->uuid('company_uuid')->index();
            $table->uuid('driver_uuid')->index();
            $table->uuid('customer_uuid')->index();
            // A passenger-initiated request already has an order; a driver-initiated offer does not.
            $table->uuid('order_uuid')->nullable()->index();
            $table->uuid('service_rate_uuid')->nullable()->index();
            $table->string('origin', 32); // driver_initiated | passenger_request
            $table->string('status', 16)->default('pending'); // pending | accepted | declined | expired | revoked
            $table->string('currency', 3)->default('BRL');
            // Whole minor units: cents for BRL. The customer fee and total are set by the server.
            $table->bigInteger('fare_amount');
            $table->bigInteger('customer_fee')->default(0);
            $table->bigInteger('customer_total');
            $table->json('pickup');
            $table->json('dropoff');
            $table->string('idempotency_key', 191)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamp('expires_at');
            $table->timestamp('decided_at')->nullable();
            $table->json('meta')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_uuid', 'driver_uuid', 'idempotency_key'], 'passenger_fare_proposals_idempotency_unique');
            $table->index(['company_uuid', 'customer_uuid', 'status', 'expires_at'], 'passenger_fare_proposals_customer_pending_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('passenger_fare_proposals');
    }
};
