<?php

namespace Fleetbase\FleetOps\Support;

use Closure;
use DomainException;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\PassengerFareProposal;
use Fleetbase\FleetOps\Models\PurchaseRate;
use Fleetbase\FleetOps\Models\ServiceQuote;

/** Commits an accepted driver offer only together with its priced order. */
final class PassengerFareProposalAcceptance
{
    /**
     * The trusted order builder returns the persisted order, its purchased rate and quote.
     * A failure anywhere rolls back both the order and the proposal decision.
     */
    public static function accept(string $id, string $customerUuid, string $companyUuid, string $paymentMethod, Closure $createOrder): PassengerFareProposal
    {
        if (!in_array($paymentMethod, ['cash', 'pix_direct'], true)) {
            throw new DomainException('This payment method is not available for a driver fare.');
        }

        return (new PassengerFareProposal())->getConnection()->transaction(function () use ($id, $customerUuid, $companyUuid, $paymentMethod, $createOrder) {
            $proposal = PassengerFareProposal::where('uuid', $id)
                ->where('company_uuid', $companyUuid)
                ->where('customer_uuid', $customerUuid)
                ->lockForUpdate()
                ->firstOrFail();

            PassengerFareProposalRules::assertDecision(
                $proposal->status, 'accepted', 'customer', $customerUuid,
                $proposal->driver_uuid, $proposal->customer_uuid, $companyUuid,
                $proposal->company_uuid, $proposal->expires_at, now()
            );

            if ($proposal->origin !== PassengerFareProposalRules::DRIVER_INITIATED
                || $proposal->order_uuid || $proposal->currency !== 'BRL'
                || $proposal->customer_fee !== 0 || $proposal->customer_total !== $proposal->fare_amount) {
                throw new DomainException('This fare proposal cannot create a fixed-price trip.');
            }

            [$order, $rate, $quote] = $createOrder($proposal, $paymentMethod);
            if (!$order instanceof Order || !$rate instanceof PurchaseRate || !$quote instanceof ServiceQuote
                || !$order->exists || !$rate->exists || !$quote->exists
                || !$order->uuid || !$rate->uuid || !$quote->uuid
                || $order->company_uuid !== $companyUuid || $order->customer_uuid !== $customerUuid
                || $order->driver_assigned_uuid !== $proposal->driver_uuid || $order->type !== 'driver_fare'
                || !$order->payload_uuid || !$order->order_config_uuid
                || $order->purchase_rate_uuid !== $rate->uuid || $rate->service_quote_uuid !== $quote->uuid
                || $rate->company_uuid !== $companyUuid || $rate->customer_uuid !== $customerUuid
                || $quote->company_uuid !== $companyUuid || $quote->payload_uuid !== $order->payload_uuid
                || (int) $quote->amount !== $proposal->customer_total || $quote->currency !== 'BRL') {
                throw new DomainException('The accepted trip was not saved with the proposed price.');
            }

            $proposal->order_uuid = $order->uuid;
            $proposal->status = 'accepted';
            $proposal->decided_at = now();
            $proposal->version = (int) $proposal->version + 1;
            $proposal->save();

            return $proposal;
        });
    }
}
