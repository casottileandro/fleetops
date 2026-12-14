<?php

use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\PassengerFareProposal;
use Fleetbase\FleetOps\Models\PurchaseRate;
use Fleetbase\FleetOps\Models\ServiceQuote;
use Fleetbase\FleetOps\Support\PassengerFareProposalAcceptance;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Facades\Schema;

function fareAcceptanceDatabase(): SQLiteConnection
{
    $db = new SQLiteConnection(new PDO('sqlite::memory:'), ':memory:', '', ['driver' => 'sqlite']);
    $resolver = new ConnectionResolver(['mysql' => $db, 'default' => $db]);
    $resolver->setDefaultConnection('mysql');
    EloquentModel::setConnectionResolver($resolver);
    Schema::swap($db->getSchemaBuilder());
    (require dirname(__DIR__, 3) . '/migrations/2026_12_06_000001_create_passenger_fare_proposals_table.php')->up();

    $db->getSchemaBuilder()->create('orders', function ($table) {
        $table->string('uuid')->primary();
        $table->string('company_uuid');
        $table->string('customer_uuid');
        $table->string('driver_assigned_uuid');
        $table->string('type');
        $table->string('payload_uuid');
        $table->string('order_config_uuid');
        $table->string('purchase_rate_uuid');
        $table->softDeletes();
    });
    $db->getSchemaBuilder()->create('purchase_rates', function ($table) {
        $table->string('uuid')->primary();
        $table->string('company_uuid');
        $table->string('customer_uuid');
        $table->string('service_quote_uuid');
        $table->softDeletes();
    });
    $db->getSchemaBuilder()->create('service_quotes', function ($table) {
        $table->string('uuid')->primary();
        $table->string('company_uuid');
        $table->string('payload_uuid');
        $table->bigInteger('amount');
        $table->string('currency');
        $table->softDeletes();
    });
    $db->getSchemaBuilder()->create('acceptance_markers', function ($table) {
        $table->increments('id');
        $table->string('proposal_uuid');
    });
    $db->table('passenger_fare_proposals')->insert([
        'uuid' => 'proposal-1',
        'company_uuid' => 'company-1',
        'driver_uuid' => 'driver-1',
        'customer_uuid' => 'customer-1',
        'origin' => 'driver_initiated',
        'status' => 'pending',
        'currency' => 'BRL',
        'fare_amount' => 2500,
        'customer_fee' => 0,
        'customer_total' => 2500,
        'pickup' => json_encode(['latitude' => -20.4, 'longitude' => -42.9, 'label' => 'Oratórios']),
        'dropoff' => json_encode(['latitude' => -20.4, 'longitude' => -42.8, 'label' => 'Ponte Nova']),
        'expires_at' => now()->addMinutes(15),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return $db;
}

function fareAcceptanceBuilder(SQLiteConnection $db, int $amount = 2500): Closure
{
    return function (PassengerFareProposal $proposal, string $paymentMethod) use ($db, $amount): array {
        if (!in_array($paymentMethod, ['cash', 'pix_direct'], true)) {
            throw new LogicException('Unexpected payment method.');
        }
        $db->table('acceptance_markers')->insert(['proposal_uuid' => $proposal->uuid]);
        $db->table('service_quotes')->insert([
            'uuid' => 'quote-1', 'company_uuid' => 'company-1',
            'payload_uuid' => 'payload-1', 'amount' => $amount, 'currency' => 'BRL',
        ]);
        $db->table('purchase_rates')->insert([
            'uuid' => 'rate-1', 'company_uuid' => 'company-1',
            'customer_uuid' => 'customer-1', 'service_quote_uuid' => 'quote-1',
        ]);
        $db->table('orders')->insert([
            'uuid' => 'order-1', 'company_uuid' => 'company-1',
            'customer_uuid' => 'customer-1', 'driver_assigned_uuid' => 'driver-1',
            'type' => 'driver-fare', 'payload_uuid' => 'payload-1',
            'order_config_uuid' => 'config-1', 'purchase_rate_uuid' => 'rate-1',
        ]);

        return [
            Order::withoutGlobalScopes()->where('uuid', 'order-1')->first(),
            PurchaseRate::withoutGlobalScopes()->where('uuid', 'rate-1')->first(),
            ServiceQuote::withoutGlobalScopes()->where('uuid', 'quote-1')->first(),
        ];
    };
}

test('acceptance commits only with the matching order and exactly quoted fare', function () {
    $db = fareAcceptanceDatabase();
    $accepted = PassengerFareProposalAcceptance::accept('proposal-1', 'customer-1', 'company-1', 'pix_direct', fareAcceptanceBuilder($db));

    expect($accepted->status)->toBe('accepted')
        ->and($accepted->order_uuid)->toBe('order-1')
        ->and($accepted->version)->toBe(2)
        ->and($accepted->decided_at)->not->toBeNull()
        ->and($db->table('orders')->count())->toBe(1)
        ->and($db->table('service_quotes')->value('amount'))->toBe(2500);
    expect(fn () => PassengerFareProposalAcceptance::accept('proposal-1', 'customer-1', 'company-1', 'pix_direct', fareAcceptanceBuilder($db)))
        ->toThrow(DomainException::class);
    expect($db->table('orders')->count())->toBe(1);
});

test('invalid payment or another customer never starts order creation', function () {
    $db = fareAcceptanceDatabase();
    $builder = fareAcceptanceBuilder($db);
    expect(fn () => PassengerFareProposalAcceptance::accept('proposal-1', 'customer-1', 'company-1', 'card', $builder))
        ->toThrow(DomainException::class);
    expect(fn () => PassengerFareProposalAcceptance::accept('proposal-1', 'customer-2', 'company-1', 'cash', $builder))
        ->toThrow(ModelNotFoundException::class);
    expect(fn () => PassengerFareProposalAcceptance::accept('proposal-1', 'customer-1', 'company-2', 'cash', $builder))
        ->toThrow(ModelNotFoundException::class);
    expect($db->table('acceptance_markers')->count())->toBe(0);
});

test('a pending proposal linked to an existing order cannot create another trip', function () {
    $db = fareAcceptanceDatabase();
    $db->table('passenger_fare_proposals')->where('uuid', 'proposal-1')->update(['order_uuid' => 'existing-order']);

    expect(fn () => PassengerFareProposalAcceptance::accept('proposal-1', 'customer-1', 'company-1', 'cash', fareAcceptanceBuilder($db)))
        ->toThrow(DomainException::class);
    expect($db->table('acceptance_markers')->count())->toBe(0);
});

test('a failed order or mismatched amount rolls back every write and keeps the offer pending', function () {
    $db = fareAcceptanceDatabase();
    $throws = function (PassengerFareProposal $proposal) use ($db) {
        $db->table('acceptance_markers')->insert(['proposal_uuid' => $proposal->uuid]);
        throw new RuntimeException('Order insert failed.');
    };
    expect(fn () => PassengerFareProposalAcceptance::accept('proposal-1', 'customer-1', 'company-1', 'cash', $throws))
        ->toThrow(RuntimeException::class);
    expect($db->table('acceptance_markers')->count())->toBe(0);

    expect(fn () => PassengerFareProposalAcceptance::accept('proposal-1', 'customer-1', 'company-1', 'cash', fareAcceptanceBuilder($db, 2600)))
        ->toThrow(DomainException::class);
    expect($db->table('orders')->count())->toBe(0)
        ->and($db->table('purchase_rates')->count())->toBe(0)
        ->and($db->table('service_quotes')->count())->toBe(0)
        ->and($db->table('passenger_fare_proposals')->value('status'))->toBe('pending');
});
