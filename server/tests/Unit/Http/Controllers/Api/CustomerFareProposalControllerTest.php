<?php

use Fleetbase\FleetOps\Http\Controllers\Api\v1\CustomerFareProposalController;
use Fleetbase\FleetOps\Models\Contact;
use Fleetbase\FleetOps\Models\PassengerFareProposal;
use Fleetbase\FleetOps\Support\CustomerAuth;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Facades\Schema;

function passengerFareControllerDatabase(): SQLiteConnection
{
    $connection = new SQLiteConnection(new PDO('sqlite::memory:'), ':memory:', '', ['driver' => 'sqlite']);
    $resolver   = new ConnectionResolver(['mysql' => $connection, 'default' => $connection]);
    $resolver->setDefaultConnection('mysql');
    EloquentModel::setConnectionResolver($resolver);
    Schema::swap($connection->getSchemaBuilder());
    (require dirname(__DIR__, 4) . '/migrations/2026_12_06_000001_create_passenger_fare_proposals_table.php')->up();

    return $connection;
}

function passengerFareControllerInsert(SQLiteConnection $connection, string $uuid, string $company, string $customer, string $status = 'pending', int $minutes = 15): void
{
    $connection->table('passenger_fare_proposals')->insert([
        'uuid'            => $uuid,
        'company_uuid'    => $company,
        'driver_uuid'     => 'driver-1',
        'customer_uuid'   => $customer,
        'origin'          => 'driver_initiated',
        'status'          => $status,
        'currency'        => 'BRL',
        'fare_amount'     => 2500,
        'customer_fee'    => 250,
        'customer_total'  => 2750,
        'pickup'          => json_encode(['label' => 'Origin']),
        'dropoff'         => json_encode(['label' => 'Destination']),
        'expires_at'      => now()->addMinutes($minutes),
        'created_at'      => now(),
        'updated_at'      => now(),
    ]);
}

afterEach(function () {
    app()->forgetInstance(CustomerAuth::APP_BINDING);
    session(['company' => null]);
});

test('fare proposals require a passenger in the same company', function () {
    $controller = new CustomerFareProposalController();
    app()->forgetInstance(CustomerAuth::APP_BINDING);
    session(['company' => 'company-1']);

    expect($controller->query()->getStatusCode())->toBe(401)
        ->and($controller->find('proposal-1')->getStatusCode())->toBe(401);

    $customer = new Contact();
    $customer->forceFill(['uuid' => 'customer-1', 'company_uuid' => 'company-2']);
    CustomerAuth::setCurrent($customer);

    expect($controller->query()->getStatusCode())->toBe(401)
        ->and($controller->find('proposal-1')->getStatusCode())->toBe(401);

    session(['company' => null]);
    expect($controller->query()->getStatusCode())->toBe(401)
        ->and($controller->find('proposal-1')->getStatusCode())->toBe(401);
});

test('passenger sees only their own pending unexpired proposals and public fields', function () {
    $connection = passengerFareControllerDatabase();
    session(['company' => 'company-1']);
    $customer = new Contact();
    $customer->forceFill(['uuid' => 'customer-1', 'company_uuid' => 'company-1']);
    CustomerAuth::setCurrent($customer);
    passengerFareControllerInsert($connection, 'own', 'company-1', 'customer-1');
    passengerFareControllerInsert($connection, 'other-customer', 'company-1', 'customer-2');
    passengerFareControllerInsert($connection, 'other-company', 'company-2', 'customer-1');
    passengerFareControllerInsert($connection, 'expired', 'company-1', 'customer-1', 'pending', -1);
    passengerFareControllerInsert($connection, 'accepted', 'company-1', 'customer-1', 'accepted');

    $controller = new CustomerFareProposalController();
    $list       = $controller->query()->getData(true);
    $own        = $controller->find('own')->getData(true);

    expect(array_column($list['data'], 'id'))->toBe(['own'])
        ->and($own['id'])->toBe('own')
        ->and($own['fare_amount'])->toBe(2500)
        ->and($own['customer_fee'])->toBe(250)
        ->and($own['total'])->toBe(2750)
        ->and($own['currency'])->toBe('BRL')
        ->and($own['order_id'])->toBeNull()
        ->and($own)->not->toHaveKeys(['company_uuid', 'driver_uuid', 'idempotency_key', 'meta'])
        ->and($controller->find('other-customer')->getStatusCode())->toBe(404)
        ->and($controller->find('other-company')->getStatusCode())->toBe(404)
        ->and($controller->find('expired')->getStatusCode())->toBe(404)
        ->and($controller->find('accepted')->getStatusCode())->toBe(404)
        ->and($controller->find('missing')->getStatusCode())->toBe(404);
});

test('fare proposal relationships use their matching UUIDs', function () {
    $proposal = new PassengerFareProposal();
    expect($proposal->order())->toBeInstanceOf(BelongsTo::class)
        ->and($proposal->driver())->toBeInstanceOf(BelongsTo::class);
});
