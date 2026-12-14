<?php

namespace Fleetbase\FleetOps\Support\OrderConfig\Templates;

/** Trips offered by a named driver at a fixed price, accepted by the passenger. */
class DriverFareTemplate extends PassengerTemplate
{
    protected string $key = 'driver_fare';
    protected string $name = 'Driver fare proposal';
    protected string $description = 'Trips offered by a driver at a price accepted before the trip.';

    public function attributes(): array
    {
        $attributes = parent::attributes();
        $attributes['tags'] = ['passenger', 'driver-fare'];
        $attributes['policies']['dispatch']['adhoc']['customer_orders'] = false;
        $attributes['policies']['dispatch']['matching']['vehicle_type'] = false;
        $attributes['policies']['customer']['ordering'] = [
            'payment_methods' => ['cash', 'pix_direct'],
            'require_quote' => true,
            'require_settlement' => [],
        ];
        $attributes['policies']['pricing']['reprice_on_completion'] = false;
        // The driver receives Pix directly; an automatic invoice would imply a second charge.
        $attributes['flow']['completed']['actions'] = array_values(array_filter(
            $attributes['flow']['completed']['actions'],
            fn (array $action) => $action['action'] !== 'send_invoice'
        ));
        // A driver is already selected, so an offer-exhausted event cannot occur.
        $attributes['triggers'] = array_values(array_filter(
            $attributes['triggers'],
            fn (array $trigger) => $trigger['event'] !== 'dispatch.offer_exhausted'
        ));

        return $attributes;
    }
}
