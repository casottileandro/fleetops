<?php

use Fleetbase\FleetOps\Http\Controllers\Api\v1\DriverFareProposalController;
use Fleetbase\FleetOps\Models\Contact;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Notifications\PassengerFareProposed;
use Fleetbase\FleetOps\Support\NavigatorSettings;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Contracts\Notifications\Dispatcher as NotificationDispatcher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Log;

function driverFareDatabase(): SQLiteConnection
{
    $db = new SQLiteConnection(new PDO('sqlite::memory:'), ':memory:', '', ['driver' => 'sqlite']);
    $resolver = new ConnectionResolver(['mysql' => $db, 'default' => $db]);
    $resolver->setDefaultConnection('mysql');
    EloquentModel::setConnectionResolver($resolver);
    Schema::swap($db->getSchemaBuilder());
    (require dirname(__DIR__, 5) . '/migrations/2026_12_06_000001_create_passenger_fare_proposals_table.php')->up();
    $db->getSchemaBuilder()->create('settings', function ($table) {
        $table->increments('id');
        $table->string('key')->unique();
        $table->text('value')->nullable();
    });
    $db->getSchemaBuilder()->create('contacts', function ($table) {
        $table->string('uuid')->primary();
        $table->string('company_uuid');
        $table->string('public_id');
        $table->string('type');
        $table->softDeletes();
    });

    return $db;
}

function driverFareRequest(array $input = [], bool $signedIn = true): Request
{
    $request = Request::create('/v1/navigator/fare-proposals', 'POST', $input);
    $request->headers->set('Idempotency-Key', 'driver-offer-123');
    $request->attributes->set('fleetops.person_token', $signedIn);
    if ($signedIn) {
        $driver = new Driver();
        $driver->forceFill(['uuid' => 'driver-1', 'company_uuid' => 'company-1']);
        $request->attributes->set('fleetops.token_driver', $driver);
    }

    return $request;
}

function driverFareInput(): array
{
    return [
        'customer_id' => 'contact-1',
        'fare_amount' => 2500,
        'pickup' => ['latitude' => -20.4, 'longitude' => -42.9, 'label' => 'Oratórios'],
        'dropoff' => ['latitude' => -20.4, 'longitude' => -42.8, 'label' => 'Ponte Nova'],
    ];
}

afterEach(function () {
    session(['company' => null]);
});

test('driver offers are disabled by default and require a person token', function () {
    $db = driverFareDatabase();
    session(['company' => 'company-1']);
    $controller = new DriverFareProposalController();

    expect($controller->create(driverFareRequest(driverFareInput(), false))->getStatusCode())->toBe(401)
        ->and($controller->create(driverFareRequest(driverFareInput()))->getStatusCode())->toBe(403)
        ->and(NavigatorSettings::normalize([])['allowDriverCreateOrders'])->toBeFalse();

    $db->table('settings')->insert(['key' => NavigatorSettings::PREFIX . 'company-1', 'value' => json_encode([
        'allowDriverCreateOrders' => true,
    ])]);
    expect($controller->create(driverFareRequest(driverFareInput()))->getStatusCode())->toBe(404);
});

test('driver proposes a fare only to a passenger in their company and repeats safely', function () {
    $db = driverFareDatabase();
    Notification::fake();
    app()->instance(NotificationDispatcher::class, Notification::getFacadeRoot());
    $db->table('settings')->insert(['key' => NavigatorSettings::PREFIX . 'company-1', 'value' => json_encode([
        'allowDriverCreateOrders' => true,
    ])]);
    $db->table('contacts')->insert([
        ['uuid' => 'customer-1', 'company_uuid' => 'company-1', 'public_id' => 'contact-1', 'type' => 'customer'],
        ['uuid' => 'customer-2', 'company_uuid' => 'company-2', 'public_id' => 'contact-2', 'type' => 'customer'],
        ['uuid' => 'vendor-1', 'company_uuid' => 'company-1', 'public_id' => 'vendor-1', 'type' => 'vendor'],
    ]);
    session(['company' => 'company-1']);
    $controller = new DriverFareProposalController();
    $input = driverFareInput();
    $response = $controller->create(driverFareRequest($input));
    expect($response->getStatusCode())->toBe(200)
        ->and($response->getData(true)['fare_amount'])->toBe(2500)
        ->and($response->getData(true)['customer_fee'])->toBe(0)
        ->and($response->getData(true)['total'])->toBe(2500)
        ->and($response->getData(true)['currency'])->toBe('BRL')
        ->and($response->getData(true))->not->toHaveKeys(['company_uuid', 'driver_uuid', 'idempotency_key'])
        ->and($controller->create(driverFareRequest($input))->getData(true)['id'])->toBe($response->getData(true)['id'])
        ->and($db->table('passenger_fare_proposals')->count())->toBe(1);
    Notification::assertCount(1);
    Notification::assertSentTo(
        Contact::where('uuid', 'customer-1')->first(),
        PassengerFareProposed::class,
        fn (PassengerFareProposed $notification) => $notification->data === [
            'type' => 'fare_proposal',
            'id' => $response->getData(true)['id'],
        ]
    );

    $changed = $input;
    $changed['fare_amount'] = 3000;
    expect($controller->create(driverFareRequest($changed))->getStatusCode())->toBe(409);
    $highFare = driverFareRequest([...$input, 'fare_amount' => 100000000]);
    $highFare->headers->set('Idempotency-Key', 'high-fare-offer-123');
    expect($controller->create($highFare)->getStatusCode())->toBe(200);
    $changed['fare_amount'] = '2500';
    expect($controller->create(driverFareRequest($changed))->getStatusCode())->toBe(422);
    $changed = $input;
    $changed['customer_id'] = 'contact-2';
    expect($controller->create(driverFareRequest($changed))->getStatusCode())->toBe(404);
    $changed['customer_id'] = 'vendor-1';
    expect($controller->create(driverFareRequest($changed))->getStatusCode())->toBe(404);
    $changed['customer_id'] = null;
    expect($controller->create(driverFareRequest($changed))->getStatusCode())->toBe(422);
    $changed = $input;
    $changed['pickup']['latitude'] = 200;
    expect($controller->create(driverFareRequest($changed))->getStatusCode())->toBe(422);
    $request = driverFareRequest($input);
    $request->headers->remove('Idempotency-Key');
    expect($controller->create($request)->getStatusCode())->toBe(422);
});

test('the offer stays available when the notification dispatcher fails', function () {
    $db = driverFareDatabase();
    $db->table('settings')->insert(['key' => NavigatorSettings::PREFIX . 'company-1', 'value' => json_encode([
        'allowDriverCreateOrders' => true,
    ])]);
    $db->table('contacts')->insert([
        'uuid' => 'customer-1', 'company_uuid' => 'company-1', 'public_id' => 'contact-1', 'type' => 'customer',
    ]);
    app()->instance(NotificationDispatcher::class, new class {
        public function send($notifiables, $notification): void
        {
            throw new RuntimeException('Push queue unavailable.');
        }
    });
    $logger = new class {
        public int $warnings = 0;

        public function warning(string $message, array $context): void
        {
            $this->warnings++;
        }
    };
    Log::swap($logger);
    session(['company' => 'company-1']);

    $response = (new DriverFareProposalController())->create(driverFareRequest(driverFareInput()));
    expect($response->getStatusCode())->toBe(200)
        ->and($db->table('passenger_fare_proposals')->count())->toBe(1)
        ->and($logger->warnings)->toBe(1);
});

test('only the offering driver can revoke a pending proposal', function () {
    $controller = new DriverFareProposalController();
    expect($controller->revoke(driverFareRequest([], false), 'own')->getStatusCode())->toBe(401);

    $db = driverFareDatabase();
    $insert = function (string $id, string $company, string $driver, int $minutes = 15) use ($db) {
        $db->table('passenger_fare_proposals')->insert([
            'uuid' => $id,
            'company_uuid' => $company,
            'driver_uuid' => $driver,
            'customer_uuid' => 'customer-1',
            'origin' => 'driver_initiated',
            'status' => 'pending',
            'currency' => 'BRL',
            'fare_amount' => 2500,
            'customer_fee' => 0,
            'customer_total' => 2500,
            'pickup' => json_encode(['latitude' => -20.4, 'longitude' => -42.9, 'label' => 'Oratórios']),
            'dropoff' => json_encode(['latitude' => -20.4, 'longitude' => -42.8, 'label' => 'Ponte Nova']),
            'expires_at' => now()->addMinutes($minutes),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    };
    $insert('own', 'company-1', 'driver-1');
    $insert('another-driver', 'company-1', 'driver-2');
    $insert('another-company', 'company-2', 'driver-1');
    $insert('expired', 'company-1', 'driver-1', -1);
    session(['company' => 'company-1']);

    expect($controller->revoke(driverFareRequest(), 'another-driver')->getStatusCode())->toBe(404)
        ->and($controller->revoke(driverFareRequest(), 'another-company')->getStatusCode())->toBe(404)
        ->and($controller->revoke(driverFareRequest(), 'expired')->getStatusCode())->toBe(409);

    $revoked = $controller->revoke(driverFareRequest(), 'own');
    expect($revoked->getStatusCode())->toBe(200)
        ->and($revoked->getData(true))->toBe(['id' => 'own', 'status' => 'revoked', 'version' => 2])
        ->and($controller->revoke(driverFareRequest(), 'own')->getStatusCode())->toBe(409)
        ->and($db->table('passenger_fare_proposals')->where('uuid', 'own')->value('status'))->toBe('revoked');
});
