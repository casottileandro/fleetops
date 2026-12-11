<?php

use Fleetbase\FleetOps\Support\DriverFareOrders;
use Fleetbase\FleetOps\Http\Controllers\Api\v1\CustomerFareProposalController;
use Fleetbase\FleetOps\Models\Contact;
use Fleetbase\FleetOps\Support\CustomerAuth;
use Illuminate\Http\Request;
use Fleetbase\FleetOps\Support\PassengerFareProposalAcceptance;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Database\Connection;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Facades\Schema;

// The isolated Pest bootstrap has no Laravel Bus helper. Production dispatches the
// OrderDispatched event after commit; this fixture checks the persisted state only.
if (!function_exists('dispatch')) {
    function dispatch($job)
    {
        return new class {
            public function afterCommit(): void
            {
            }
        };
    }
}

function driverFareOrderDatabase(bool $mysql = false): Connection
{
    if ($mysql) {
        $database = getenv('FARE_MYSQL_DATABASE') ?: 'fleetops_fare_test';
        $pdo = new PDO(
            'mysql:host=' . (getenv('FARE_MYSQL_HOST') ?: '127.0.0.1') . ';port=' . (getenv('FARE_MYSQL_PORT') ?: '3306') . ';dbname=' . $database,
            getenv('FARE_MYSQL_USER') ?: 'root',
            getenv('FARE_MYSQL_PASSWORD') ?: '',
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        $db = new MySqlConnection($pdo, $database, '', ['driver' => 'mysql', 'database' => $database]);
    } else {
        $pdo = new PDO('sqlite::memory:');
        foreach (['ST_GeomFromText', 'ST_PointFromText'] as $function) {
            $pdo->sqliteCreateFunction($function, fn ($wkt, $srid = 0, $axisOrder = null) => $wkt);
        }
        $db = new SQLiteConnection($pdo, ':memory:', '', ['driver' => 'sqlite']);
    }
    $resolver = new ConnectionResolver(['mysql' => $db, 'default' => $db]);
    $resolver->setDefaultConnection('mysql');
    EloquentModel::setConnectionResolver($resolver);
    Schema::swap($db->getSchemaBuilder());
    (require dirname(__DIR__, 3) . '/migrations/2026_12_06_000001_create_passenger_fare_proposals_table.php')->up();

    $schema = $db->getSchemaBuilder();
    $schema->create('order_configs', function ($table) {
        $table->increments('id');
        $table->string('uuid')->unique();
        $table->string('public_id')->nullable();
        $table->string('company_uuid');
        $table->string('key');
        $table->string('namespace');
        $table->text('policies')->nullable();
        $table->text('flow')->nullable();
        $table->text('meta')->nullable();
        $table->text('triggers')->nullable();
        $table->softDeletes();
        $table->timestamps();
    });
    $schema->create('users', function ($table) {
        $table->increments('id');
        $table->string('uuid')->unique();
        $table->string('company_uuid');
        $table->softDeletes();
    });
    $schema->create('drivers', function ($table) {
        $table->increments('id');
        $table->string('uuid')->unique();
        $table->string('company_uuid');
        $table->string('user_uuid');
        $table->softDeletes();
    });
    $schema->create('contacts', function ($table) {
        $table->increments('id');
        $table->string('uuid')->unique();
        $table->string('company_uuid');
        $table->string('type');
        $table->softDeletes();
    });
    $schema->create('places', function ($table) {
        $table->increments('id');
        $table->string('uuid')->unique();
        $table->string('public_id')->nullable()->unique();
        $table->string('company_uuid');
        $table->string('name')->nullable();
        $table->string('street1')->nullable();
        $table->text('location')->nullable();
        $table->softDeletes();
        $table->timestamps();
    });
    if ($mysql) {
        $db->statement('ALTER TABLE places MODIFY location POINT NULL');
    }
    $schema->create('payloads', function ($table) {
        $table->increments('id');
        $table->string('uuid')->unique();
        $table->string('public_id')->nullable()->unique();
        $table->string('company_uuid');
        $table->string('pickup_uuid')->nullable();
        $table->string('dropoff_uuid')->nullable();
        $table->string('current_waypoint_uuid')->nullable();
        $table->string('payment_method')->nullable();
        $table->softDeletes();
        $table->timestamps();
    });
    $schema->create('service_quotes', function ($table) {
        $table->increments('id');
        $table->string('uuid')->unique();
        $table->string('public_id')->nullable()->unique();
        $table->string('request_id')->nullable();
        $table->string('company_uuid');
        $table->string('payload_uuid');
        $table->string('service_rate_uuid')->nullable();
        $table->bigInteger('amount');
        $table->string('currency');
        $table->text('meta')->nullable();
        $table->string('expired_at')->nullable();
        $table->softDeletes();
        $table->timestamps();
    });
    $schema->create('purchase_rates', function ($table) {
        $table->increments('id');
        $table->string('uuid')->unique();
        $table->string('public_id')->nullable()->unique();
        $table->string('customer_uuid');
        $table->string('customer_type')->nullable();
        $table->string('company_uuid');
        $table->string('service_quote_uuid');
        $table->string('payload_uuid')->nullable();
        $table->string('status')->nullable();
        $table->text('meta')->nullable();
        $table->string('transaction_uuid')->nullable();
        $table->softDeletes();
        $table->timestamps();
    });
    $schema->create('orders', function ($table) {
        $table->increments('id');
        $table->string('uuid')->unique();
        $table->string('public_id')->nullable()->unique();
        $table->string('company_uuid');
        $table->string('customer_uuid');
        $table->string('customer_type');
        $table->string('driver_assigned_uuid');
        $table->string('payload_uuid');
        $table->string('order_config_uuid');
        $table->string('purchase_rate_uuid')->nullable();
        $table->string('transaction_uuid')->nullable();
        $table->string('type');
        $table->string('status');
        $table->boolean('dispatched')->default(false);
        $table->timestamp('dispatched_at')->nullable();
        $table->boolean('adhoc')->default(false);
        $table->integer('orchestrator_priority')->default(50);
        $table->text('meta')->nullable();
        $table->softDeletes();
        $table->timestamps();
    });

    $db->table('users')->insert(['uuid' => 'user-1', 'company_uuid' => 'company-1']);
    $db->table('drivers')->insert(['uuid' => 'driver-1', 'company_uuid' => 'company-1', 'user_uuid' => 'user-1']);
    $db->table('contacts')->insert(['uuid' => 'customer-1', 'company_uuid' => 'company-1', 'type' => 'customer']);
    $db->table('order_configs')->insert([
        'uuid' => 'config-1',
        'company_uuid' => 'company-1',
        'key' => 'driver_fare',
        'namespace' => 'system:order-config:driver_fare',
        'policies' => json_encode([
            'pricing' => ['reprice_on_completion' => false],
            'dispatch' => ['adhoc' => ['customer_orders' => false]],
            'customer' => ['ordering' => ['payment_methods' => ['cash', 'pix_direct']]],
        ]),
        'meta' => json_encode(['lifecycle' => ['initial' => 'created']]),
    ]);
    $db->table('passenger_fare_proposals')->insert([
        'uuid' => 'proposal-1', 'company_uuid' => 'company-1',
        'driver_uuid' => 'driver-1', 'customer_uuid' => 'customer-1',
        'origin' => 'driver_initiated', 'status' => 'pending',
        'currency' => 'BRL', 'fare_amount' => 2500, 'customer_fee' => 0, 'customer_total' => 2500,
        'pickup' => json_encode(['latitude' => -20.4, 'longitude' => -42.9, 'label' => 'Oratórios']),
        'dropoff' => json_encode(['latitude' => -20.4, 'longitude' => -42.8, 'label' => 'Ponte Nova']),
        'expires_at' => now()->addMinutes(15), 'created_at' => now(), 'updated_at' => now(),
    ]);

    return $db;
}

test('a direct Pix acceptance builds the route and buys exactly the proposed fare', function () {
    $db = driverFareOrderDatabase();
    $build = function ($proposal, $method) {
        [$order, $rate, $quote] = DriverFareOrders::create($proposal, $method);
        expect([
            $order->exists, $rate->exists, $quote->exists,
            $order->company_uuid, $order->customer_uuid, $order->driver_assigned_uuid, $order->type,
            $order->payload_uuid, $order->order_config_uuid, $order->purchase_rate_uuid,
            $rate->uuid, $rate->service_quote_uuid, $quote->uuid,
            $rate->company_uuid, $rate->customer_uuid,
            $quote->company_uuid, $quote->payload_uuid, (int) $quote->amount, $quote->currency,
        ])->toBe([
            true, true, true,
            'company-1', 'customer-1', 'driver-1', 'driver-fare',
            $order->payload_uuid, 'config-1', $rate->uuid,
            $rate->uuid, $quote->uuid, $quote->uuid,
            'company-1', 'customer-1',
            'company-1', $order->payload_uuid, 2500, 'BRL',
        ]);

        return [$order, $rate, $quote];
    };
    $accepted = PassengerFareProposalAcceptance::accept('proposal-1', 'customer-1', 'company-1', 'pix_direct', $build);
    $order = $db->table('orders')->first();
    $rate = $db->table('purchase_rates')->first();
    $quote = $db->table('service_quotes')->first();
    $payload = $db->table('payloads')->first();

    expect($accepted->order_uuid)->toBe($order->uuid)
        ->and($accepted->status)->toBe('accepted')
        ->and($order->driver_assigned_uuid)->toBe('driver-1')
        ->and($order->type)->toBe('driver-fare')
        ->and($order->dispatched)->toBe(1)
        ->and($order->status)->toBe('dispatched')
        ->and($order->adhoc)->toBe(0)
        ->and($payload->payment_method)->toBe('pix_direct')
        ->and($db->table('places')->count())->toBe(2)
        ->and($payload->pickup_uuid)->not->toBe($payload->dropoff_uuid)
        ->and($quote->amount)->toBe(2500)
        ->and($quote->currency)->toBe('BRL')
        ->and($rate->service_quote_uuid)->toBe($quote->uuid)
        ->and($order->purchase_rate_uuid)->toBe($rate->uuid)
        ->and($order->transaction_uuid)->toBeNull();
});

test('bad fixed-fare policy, missing actor or route leaves the offer pending', function () {
    $db = driverFareOrderDatabase();
    $accept = fn () => PassengerFareProposalAcceptance::accept('proposal-1', 'customer-1', 'company-1', 'cash', DriverFareOrders::create(...));
    $db->table('order_configs')->update(['policies' => json_encode(['pricing' => ['reprice_on_completion' => true]])]);
    expect($accept)->toThrow(DomainException::class);
    $db->table('order_configs')->update(['policies' => json_encode([
        'pricing' => ['reprice_on_completion' => false],
        'dispatch' => ['adhoc' => ['customer_orders' => false]],
        'customer' => ['ordering' => ['payment_methods' => ['cash', 'pix_direct']]],
    ])]);
    $db->table('drivers')->delete();
    expect($accept)->toThrow(DomainException::class);
    $db->table('drivers')->insert(['uuid' => 'driver-1', 'company_uuid' => 'company-1', 'user_uuid' => 'user-1']);
    $db->table('passenger_fare_proposals')->update(['dropoff' => json_encode(['latitude' => 999, 'longitude' => -42.8, 'label' => 'Bad'])]);
    expect($accept)->toThrow(DomainException::class);
    expect($db->table('orders')->count())->toBe(0)
        ->and($db->table('places')->count())->toBe(0)
        ->and($db->table('passenger_fare_proposals')->value('status'))->toBe('pending');
});

test('the signed-in passenger accepts only their own fare once and receives the order id', function () {
    $controller = new CustomerFareProposalController();
    $request = Request::create('/v1/customers/fare-proposals/proposal-1/accept', 'POST', ['payment_method' => 'pix_direct']);
    app()->forgetInstance(CustomerAuth::APP_BINDING);
    expect($controller->accept($request, 'proposal-1')->getStatusCode())->toBe(401);

    $db = driverFareOrderDatabase();
    session(['company' => 'company-1']);
    $customer = new Contact();
    $customer->forceFill(['uuid' => 'customer-1', 'company_uuid' => 'company-1']);
    CustomerAuth::setCurrent($customer);
    $wrongPayment = Request::create('/v1/customers/fare-proposals/proposal-1/accept', 'POST', ['payment_method' => 'card']);
    expect($controller->accept($wrongPayment, 'proposal-1')->getStatusCode())->toBe(422)
        ->and($controller->accept($request, 'missing')->getStatusCode())->toBe(404);

    $other = new Contact();
    $other->forceFill(['uuid' => 'customer-2', 'company_uuid' => 'company-1']);
    CustomerAuth::setCurrent($other);
    expect($controller->accept($request, 'proposal-1')->getStatusCode())->toBe(404);
    CustomerAuth::setCurrent($customer);

    $accepted = $controller->accept($request, 'proposal-1');
    expect($accepted->getStatusCode())->toBe(200)
        ->and($accepted->getData(true)['status'])->toBe('accepted')
        ->and($accepted->getData(true)['order_id'])->toBe($db->table('orders')->value('public_id'))
        ->and($accepted->getData(true)['fare_amount'])->toBe(2500)
        ->and($accepted->getData(true)['total'])->toBe(2500)
        ->and($controller->accept($request, 'proposal-1')->getStatusCode())->toBe(409)
        ->and($db->table('orders')->count())->toBe(1);

    app()->forgetInstance(CustomerAuth::APP_BINDING);
    session(['company' => null]);
});

test('real MySQL persists both route points and the purchased fixed fare', function () {
    if (getenv('FARE_MYSQL_SPATIAL_TEST') !== '1') {
        test()->markTestSkipped('This test runs against the disposable MySQL CI service.');
    }

    $db = driverFareOrderDatabase(true);
    $accepted = PassengerFareProposalAcceptance::accept(
        'proposal-1', 'customer-1', 'company-1', 'pix_direct', DriverFareOrders::create(...)
    );
    $order = $db->table('orders')->where('uuid', $accepted->order_uuid)->first();
    $payload = $db->table('payloads')->where('uuid', $order->payload_uuid)->first();
    $pickup = $db->table('places')->where('uuid', $payload->pickup_uuid)
        ->selectRaw('name, ST_AsText(location) as point, ST_IsValid(location) as valid')->first();
    $dropoff = $db->table('places')->where('uuid', $payload->dropoff_uuid)
        ->selectRaw('name, ST_AsText(location) as point, ST_IsValid(location) as valid')->first();

    expect($accepted->status)->toBe('accepted')
        ->and($order->type)->toBe('driver-fare')
        ->and($order->driver_assigned_uuid)->toBe('driver-1')
        ->and($order->dispatched)->toBe(1)
        ->and($order->status)->toBe('dispatched')
        ->and($order->purchase_rate_uuid)->toBe($db->table('purchase_rates')->value('uuid'))
        ->and($db->table('service_quotes')->value('amount'))->toBe(2500)
        ->and($payload->payment_method)->toBe('pix_direct')
        ->and($pickup->name)->toBe('Oratórios')
        ->and($dropoff->name)->toBe('Ponte Nova')
        ->and((int) $pickup->valid)->toBe(1)
        ->and((int) $dropoff->valid)->toBe(1)
        ->and($pickup->point)->not->toBe($dropoff->point);
});
