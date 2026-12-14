<?php

namespace Fleetbase\FleetOps\Support;

use DomainException;
use Fleetbase\FleetOps\Models\PassengerFareProposal;

/**
 * Changes a proposal exactly once. Callers must take the actor UUID and company
 * from authentication, never from the submitted payload.
 */
final class PassengerFareProposalDecisions
{
    public static function decide(string $id, string $decision, string $actor, string $actorUuid, string $companyUuid): PassengerFareProposal
    {
        if ($decision === 'accepted') {
            throw new DomainException('Accept a proposal only together with its priced order.');
        }

        $connection = (new PassengerFareProposal())->getConnection();

        return $connection->transaction(function () use ($id, $decision, $actor, $actorUuid, $companyUuid) {
            $query = PassengerFareProposal::where('uuid', $id)->where('company_uuid', $companyUuid);
            if ($actor === 'customer') {
                $query->where('customer_uuid', $actorUuid);
            } elseif ($actor === 'driver') {
                $query->where('driver_uuid', $actorUuid);
            }
            $proposal = $query->lockForUpdate()->firstOrFail();

            PassengerFareProposalRules::assertDecision(
                $proposal->status,
                $decision,
                $actor,
                $actorUuid,
                $proposal->driver_uuid,
                $proposal->customer_uuid,
                $companyUuid,
                $proposal->company_uuid,
                $proposal->expires_at,
                now()
            );

            $proposal->status     = $decision;
            $proposal->decided_at = now();
            $proposal->version    = (int) $proposal->version + 1;
            $proposal->save();

            return $proposal;
        });
    }
}
