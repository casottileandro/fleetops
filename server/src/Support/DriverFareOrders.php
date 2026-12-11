<?php

namespace Fleetbase\FleetOps\Support;

use DomainException;
use Fleetbase\FleetOps\Models\Contact;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\OrderConfig;
use Fleetbase\FleetOps\Models\PassengerFareProposal;
use Fleetbase\FleetOps\Models\Payload;
use Fleetbase\FleetOps\Models\Place;
use Fleetbase\FleetOps\Models\PurchaseRate;
use Fleetbase\FleetOps\Models\ServiceQuote;
use Fleetbase\LaravelMysqlSpatial\Types\Point as SpatialPoint;
use Fleetbase\Models\Model;
use Illuminate\Support\Str;

/** Persists a driver's fixed fare as an ordinary FleetOps order and purchased quote. */
final class DriverFareOrders
{
    public static function create(PassengerFareProposal $proposal, string $paymentMethod): array
    {
        $company = $proposal->company_uuid;
        $config = OrderConfig::where('company_uuid', $company)
            ->where('key', 'driver_fare')
            ->where('namespace', 'system:order-config:driver_fare')
            ->first();
        if (!$config || $config->policy('pricing.reprice_on_completion') !== false
            || $config->policy('dispatch.adhoc.customer_orders') !== false
            || !in_array($paymentMethod, (array) $config->policy('customer.ordering.payment_methods'), true)) {
            throw new DomainException('A fixed driver fare order configuration is required.');
        }

        if (!Driver::where('uuid', $proposal->driver_uuid)->where('company_uuid', $company)->exists()
            || !Contact::where('uuid', $proposal->customer_uuid)->where('company_uuid', $company)->where('type', 'customer')->exists()) {
            throw new DomainException('The driver or passenger is no longer available.');
        }

        $pickup = static::place($company, $proposal->pickup);
        $dropoff = static::place($company, $proposal->dropoff);
        $payload = new Payload([
            'company_uuid' => $company,
            'pickup_uuid' => $pickup->uuid,
            'dropoff_uuid' => $dropoff->uuid,
            'current_waypoint_uuid' => $pickup->uuid,
            'payment_method' => $paymentMethod,
        ]);
        static::saveWithId($payload);
        $quote = new ServiceQuote([
            'request_id' => 'driver_fare_' . $proposal->uuid,
            'company_uuid' => $company,
            'payload_uuid' => $payload->uuid,
            'amount' => $proposal->customer_total,
            'currency' => 'BRL',
            'expired_at' => $proposal->expires_at,
            'meta' => ['fare_proposal_uuid' => $proposal->uuid],
        ]);
        static::saveWithId($quote);
        $order = new Order([
            'company_uuid' => $company,
            'customer_uuid' => $proposal->customer_uuid,
            'customer_type' => Contact::class,
            'driver_assigned_uuid' => $proposal->driver_uuid,
            'payload_uuid' => $payload->uuid,
            'order_config_uuid' => $config->uuid,
            'type' => 'driver-fare',
            'status' => $config->getInitialStatusCode(),
            'adhoc' => false,
            'orchestrator_priority' => 50,
            'meta' => ['fare_proposal_uuid' => $proposal->uuid],
        ]);
        static::saveWithId($order);
        $rate = new PurchaseRate([
            'customer_uuid' => $proposal->customer_uuid,
            'customer_type' => Contact::class,
            'company_uuid' => $company,
            'service_quote_uuid' => $quote->uuid,
            'payload_uuid' => $payload->uuid,
            'status' => 'created',
        ]);
        static::saveWithId($rate);
        $order->attachPurchaseRate($rate);
        $order->dispatch();
        // The driver is already selected. Keep the order in the dispatched stage so the
        // Navigator inbox can load it without running a second driver search.
        $order->status = 'dispatched';
        $order->saveQuietly();
        $order->refresh();

        return [$order, $rate, $quote];
    }

    private static function place(string $company, array $point): Place
    {
        if (!isset($point['latitude'], $point['longitude'], $point['label'])
            || !is_numeric($point['latitude']) || !is_numeric($point['longitude'])
            || abs((float) $point['latitude']) > 90 || abs((float) $point['longitude']) > 180
            || !is_string($point['label']) || trim($point['label']) === '') {
            throw new DomainException('The proposed route is invalid.');
        }

        $place = new Place([
            'company_uuid' => $company,
            'name' => trim($point['label']),
            'street1' => trim($point['label']),
            'location' => new SpatialPoint((float) $point['latitude'], (float) $point['longitude']),
        ]);
        static::saveWithId($place);

        return $place;
    }
    private static function saveWithId(Model $model): void
    {
        $model->uuid = (string) Str::uuid();
        $model->public_id = $model::generatePublicId();
        $model->save();
    }
}
