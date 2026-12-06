<?php

namespace Fleetbase\FleetOps\Support;

use DateTimeInterface;
use DomainException;
use InvalidArgumentException;

/**
 * Rules shared by proposals initiated by a driver and by a passenger request.
 * The API must derive the actor and organization from authenticated sessions;
 * these checks are repeated under a database row lock when a decision is saved.
 */
final class PassengerFareProposalRules
{
    public const DRIVER_INITIATED = 'driver_initiated';
    public const PASSENGER_REQUEST = 'passenger_request';

    public static function total(int $fareAmount, int $customerFee, string $currency, int $maximumFare): int
    {
        if ($currency !== 'BRL' || $fareAmount <= 0 || $maximumFare <= 0 || $fareAmount > $maximumFare || $customerFee < 0 || $customerFee > $maximumFare) {
            throw new InvalidArgumentException('Invalid fare proposal terms.');
        }

        if ($customerFee > PHP_INT_MAX - $fareAmount) {
            throw new InvalidArgumentException('Fare proposal total exceeds the supported range.');
        }

        return $fareAmount + $customerFee;
    }

    /** Only the driver who owns the offer may revoke it; only its passenger may answer it. */
    public static function assertDecision(
        string $status,
        string $decision,
        string $actor,
        string $actorUuid,
        string $driverUuid,
        string $customerUuid,
        string $companyUuid,
        string $proposalCompanyUuid,
        DateTimeInterface $expiresAt,
        DateTimeInterface $now
    ): void {
        if ($companyUuid !== $proposalCompanyUuid || !$actorUuid) {
            throw new DomainException('Fare proposal is not available to this account.');
        }

        if ($status !== 'pending') {
            throw new DomainException('Fare proposal was already decided.');
        }

        if ($expiresAt <= $now) {
            throw new DomainException('Fare proposal has expired.');
        }

        if ($actor === 'customer' && $actorUuid === $customerUuid && in_array($decision, ['accepted', 'declined'], true)) {
            return;
        }

        if ($actor === 'driver' && $actorUuid === $driverUuid && $decision === 'revoked') {
            return;
        }

        throw new DomainException('Fare proposal decision is not allowed.');
    }
}
