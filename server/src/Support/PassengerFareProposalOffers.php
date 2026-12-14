<?php

namespace Fleetbase\FleetOps\Support;

use DomainException;
use Fleetbase\FleetOps\Models\Contact;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\PassengerFareProposal;
use InvalidArgumentException;
use Illuminate\Support\Str;

/** Creates a driver offer; fee is supplied by trusted server policy. */
final class PassengerFareProposalOffers
{
    public static function create(
        Driver $driver,
        Contact $customer,
        int $fareAmount,
        int $customerFee,
        array $pickup,
        array $dropoff,
        string $idempotencyKey
    ): PassengerFareProposal {
        if (!$driver->uuid || !$driver->company_uuid || !$customer->uuid || $customer->type !== 'customer' || $customer->company_uuid !== $driver->company_uuid) {
            throw new DomainException('Driver and passenger must belong to the same company.');
        }
        if (!preg_match('/^[A-Za-z0-9_-]{8,100}$/D', $idempotencyKey) || !static::validPoint($pickup) || !static::validPoint($dropoff)) {
            throw new InvalidArgumentException('Invalid route or idempotency key.');
        }

        $total = PassengerFareProposalRules::total($fareAmount, $customerFee, 'BRL');
        $prior = PassengerFareProposal::where('company_uuid', $driver->company_uuid)
            ->where('driver_uuid', $driver->uuid)
            ->where('idempotency_key', $idempotencyKey)
            ->first();

        if ($prior) {
            if ($prior->customer_uuid !== $customer->uuid || $prior->fare_amount !== $fareAmount || $prior->customer_fee !== $customerFee
                || json_decode((string) $prior->getRawOriginal('pickup'), true) != $pickup
                || json_decode((string) $prior->getRawOriginal('dropoff'), true) != $dropoff) {
                throw new DomainException('Idempotency key was already used for different terms.');
            }

            return $prior;
        }

        $proposal = new PassengerFareProposal([
            'company_uuid'    => $driver->company_uuid,
            'driver_uuid'     => $driver->uuid,
            'customer_uuid'   => $customer->uuid,
            'origin'          => PassengerFareProposalRules::DRIVER_INITIATED,
            'currency'        => 'BRL',
            'fare_amount'     => $fareAmount,
            'customer_fee'    => $customerFee,
            'customer_total'  => $total,
            'pickup'          => $pickup,
            'dropoff'         => $dropoff,
            'idempotency_key' => $idempotencyKey,
            'expires_at'      => now()->addMinutes(15),
        ]);
        $proposal->uuid = (string) Str::uuid();
        $proposal->save();

        // refresh() reloads database defaults but clears Eloquent's creation marker.
        // The controller uses that marker to send one notification per new offer.
        $proposal->refresh();
        $proposal->wasRecentlyCreated = true;

        return $proposal;
    }

    private static function validPoint(array $point): bool
    {
        return isset($point['latitude'], $point['longitude'])
            && is_numeric($point['latitude']) && is_numeric($point['longitude'])
            && abs((float) $point['latitude']) <= 90 && abs((float) $point['longitude']) <= 180
            && isset($point['label']) && is_string($point['label']) && trim($point['label']) !== '';
    }
}
