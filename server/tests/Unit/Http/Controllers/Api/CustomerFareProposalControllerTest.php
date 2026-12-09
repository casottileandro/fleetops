<?php

use Fleetbase\FleetOps\Http\Controllers\Api\v1\CustomerFareProposalController;
use Fleetbase\FleetOps\Models\Contact;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\PassengerFareProposal;
use Fleetbase\FleetOps\Support\CustomerAuth;
use Fleetbase\FleetOps\Support\PassengerFareProposalDecisions;
use Fleetbase\FleetOps\Support\PassengerFareProposalOffers;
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
    (require dirname(__DIR__, 5) . '/migrations/2026_12_06_000001_create_passenger_fare_proposals_table.php')->up();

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

test('a passenger accepts a proposal once with an incremented version', function () {
    $connection = passengerFareControllerDatabase();
    passengerFareControllerInsert($connection, 'offer', 'company-1', 'customer-1');

    $accepted = PassengerFareProposalDecisions::decide('offer', 'accepted', 'customer', 'customer-1', 'company-1');

    expect($accepted->status)->toBe('accepted')
        ->and($accepted->version)->toBe(2)
        ->and($accepted->decided_at)->not->toBeNull()
        ->and($connection->table('passenger_fare_proposals')->where('uuid', 'offer')->value('status'))->toBe('accepted');

    expect(fn () => PassengerFareProposalDecisions::decide('offer', 'accepted', 'customer', 'customer-1', 'company-1'))
        ->toThrow(DomainException::class);
});

test('only the intended passenger or driver can decide a pending proposal', function () {
    $connection = passengerFareControllerDatabase();
    passengerFareControllerInsert($connection, 'decline', 'company-1', 'customer-1');
    passengerFareControllerInsert($connection, 'revoke', 'company-1', 'customer-1');
    passengerFareControllerInsert($connection, 'expired', 'company-1', 'customer-1', 'pending', -1);

    expect(fn () => PassengerFareProposalDecisions::decide('decline', 'accepted', 'customer', 'customer-2', 'company-1'))
        ->toThrow(Illuminate\Database\Eloquent\ModelNotFoundException::class);
    expect(fn () => PassengerFareProposalDecisions::decide('decline', 'accepted', 'customer', 'customer-1', 'company-2'))
        ->toThrow(Illuminate\Database\Eloquent\ModelNotFoundException::class);
    expect(fn () => PassengerFareProposalDecisions::decide('expired', 'accepted', 'customer', 'customer-1', 'company-1'))
        ->toThrow(DomainException::class);
    expect(fn () => PassengerFareProposalDecisions::decide('revoke', 'revoked', 'driver', 'driver-2', 'company-1'))
        ->toThrow(Illuminate\Database\Eloquent\ModelNotFoundException::class);

    $declined = PassengerFareProposalDecisions::decide('decline', 'declined', 'customer', 'customer-1', 'company-1');
    $revoked  = PassengerFareProposalDecisions::decide('revoke', 'revoked', 'driver', 'driver-1', 'company-1');
    expect($declined->status)->toBe('declined')
        ->and($revoked->status)->toBe('revoked')
        ->and($connection->table('passenger_fare_proposals')->where('uuid', 'expired')->value('status'))->toBe('pending');
});

test('a driver offer is scoped, priced in cents and idempotent', function () {
    $connection = passengerFareControllerDatabase();
    $driver = new Driver();
    $driver->forceFill(['uuid' => 'driver-1', 'company_uuid' => 'company-1']);
    $customer = new Contact();
    $customer->forceFill(['uuid' => 'customer-1', 'company_uuid' => 'company-1', 'type' => 'customer']);
    $pickup = ['latitude' => -20.4, 'longitude' => -42.9, 'label' => 'Oratórios'];
    $dropoff = ['latitude' => -20.4, 'longitude' => -42.8, 'label' => 'Ponte Nova'];

    $offer = fn (int $fare = 2500, ?array $origin = null, string $key = 'offer-key-1') =>
        PassengerFareProposalOffers::create($driver, $customer, $fare, 250, 10000, $origin ?? $pickup, $dropoff, $key);

    $first = $offer();
    $retry = $offer();

    expect($first->uuid)->toBe($retry->uuid)
        ->and($first->company_uuid)->toBe('company-1')
        ->and($first->driver_uuid)->toBe('driver-1')
        ->and($first->customer_uuid)->toBe('customer-1')
        ->and($first->customer_total)->toBe(2750)
        ->and($first->status)->toBe('pending')
        ->and($first->expires_at->greaterThan(now()))->toBeTrue()
        ->and($connection->table('passenger_fare_proposals')->count())->toBe(1);
    expect(fn () => $offer(3000))->toThrow(DomainException::class);
    expect(fn () => $offer(2500, ['latitude' => 999, 'longitude' => -42.9, 'label' => 'Bad']))
        ->toThrow(InvalidArgumentException::class);
    expect(fn () => $offer(2500, $pickup, 'short'))->toThrow(InvalidArgumentException::class);
    expect(fn () => $offer(20000, $pickup, 'different-key'))->toThrow(InvalidArgumentException::class);

    $customer->company_uuid = 'company-2';
    expect(fn () => $offer(2500, $pickup, 'different-key'))->toThrow(DomainException::class);
});

test('passenger declines only their own pending proposal', function () {
    $controller = new CustomerFareProposalController();
    expect($controller->decline('offer')->getStatusCode())->toBe(401);

    $connection = passengerFareControllerDatabase();
    passengerFareControllerInsert($connection, 'offer', 'company-1', 'customer-1');
    passengerFareControllerInsert($connection, 'another', 'company-1', 'customer-2');
    passengerFareControllerInsert($connection, 'foreign', 'company-2', 'customer-1');
    passengerFareControllerInsert($connection, 'expired-offer', 'company-1', 'customer-1', 'pending', -1);
    $customer = new Contact();
    $customer->forceFill(['uuid' => 'customer-1', 'company_uuid' => 'company-1']);
    session(['company' => 'company-1']);
    CustomerAuth::setCurrent($customer);

    $declined = $controller->decline('offer');
    expect($declined->getStatusCode())->toBe(200)
        ->and($declined->getData(true)['status'])->toBe('declined')
        ->and($declined->getData(true)['version'])->toBe(2)
        ->and($controller->query()->getData(true)['data'])->toBe([])
        ->and($controller->decline('offer')->getStatusCode())->toBe(409)
        ->and($controller->decline('another')->getStatusCode())->toBe(404)
        ->and($controller->decline('foreign')->getStatusCode())->toBe(404)
        ->and($controller->decline('expired-offer')->getStatusCode())->toBe(409)
        ->and($connection->table('passenger_fare_proposals')->where('uuid', 'another')->value('status'))->toBe('pending');
});
