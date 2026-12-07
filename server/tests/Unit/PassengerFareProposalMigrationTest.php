<?php

use Illuminate\Database\QueryException;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Facades\Schema;

test('passenger fare proposal migration creates an isolated table and rolls back', function () {
    $connection = new SQLiteConnection(new PDO('sqlite::memory:'), ':memory:', '', ['driver' => 'sqlite']);
    Schema::swap($connection->getSchemaBuilder());

    $migration = require dirname(__DIR__, 2) . '/migrations/2026_12_06_000001_create_passenger_fare_proposals_table.php';
    $migration->up();
    $migration->up();

    expect(Schema::hasTable('passenger_fare_proposals'))->toBeTrue()
        ->and(Schema::hasColumns('passenger_fare_proposals', [
            'company_uuid', 'driver_uuid', 'customer_uuid', 'order_uuid',
            'origin', 'status', 'currency', 'fare_amount', 'customer_fee',
            'customer_total', 'pickup', 'dropoff', 'idempotency_key',
            'version', 'expires_at',
        ]))->toBeTrue();

    $proposal = [
        'uuid'            => 'proposal-1',
        'company_uuid'    => 'company-1',
        'driver_uuid'     => 'driver-1',
        'customer_uuid'   => 'customer-1',
        'origin'          => 'driver_initiated',
        'fare_amount'     => 2500,
        'customer_fee'    => 250,
        'customer_total'  => 2750,
        'pickup'          => '{}',
        'dropoff'         => '{}',
        'idempotency_key' => 'request-1',
        'expires_at'      => '2026-12-07 12:00:00',
    ];

    $connection->table('passenger_fare_proposals')->insert($proposal);
    expect($connection->table('passenger_fare_proposals')->count())->toBe(1);

    try {
        $connection->table('passenger_fare_proposals')->insert(array_merge($proposal, ['uuid' => 'proposal-2']));
        test()->fail('The same driver cannot reuse an idempotency key in one company.');
    } catch (QueryException $e) {
        expect($connection->table('passenger_fare_proposals')->count())->toBe(1);
    }

    $migration->down();
    expect(Schema::hasTable('passenger_fare_proposals'))->toBeFalse();
});
