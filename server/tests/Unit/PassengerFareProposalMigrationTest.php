<?php

use Illuminate\Database\QueryException;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\TestCase;

class PassengerFareProposalMigrationTest extends TestCase
{
    public function testCreatesAnIsolatedTableAndRollsBack(): void
    {
        $connection = new SQLiteConnection(new PDO('sqlite::memory:'), ':memory:', '', ['driver' => 'sqlite']);
        Schema::swap($connection->getSchemaBuilder());

        $migration = require dirname(__DIR__, 2) . '/migrations/2026_12_06_000001_create_passenger_fare_proposals_table.php';
        $migration->up();
        $migration->up();

        $columns = Schema::getColumnListing('passenger_fare_proposals');
        $required = [
            'company_uuid', 'driver_uuid', 'customer_uuid', 'order_uuid',
            'origin', 'status', 'currency', 'fare_amount', 'customer_fee',
            'customer_total', 'pickup', 'dropoff', 'idempotency_key',
            'version', 'expires_at',
        ];

        $this->assertTrue(Schema::hasTable('passenger_fare_proposals'));
        $this->assertSame([], array_values(array_diff($required, $columns)));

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
        $this->assertSame(1, $connection->table('passenger_fare_proposals')->count());

        $duplicateRejected = false;
        try {
            $connection->table('passenger_fare_proposals')->insert(array_merge($proposal, ['uuid' => 'proposal-2']));
        } catch (QueryException $e) {
            $duplicateRejected = true;
        }

        $this->assertTrue($duplicateRejected, 'The same driver cannot reuse an idempotency key in one company.');
        $this->assertSame(1, $connection->table('passenger_fare_proposals')->count());

        $migration->down();
        $this->assertFalse(Schema::hasTable('passenger_fare_proposals'));
    }
}
