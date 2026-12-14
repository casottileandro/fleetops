<?php

use Fleetbase\FleetOps\Support\PassengerFareProposalRules as Rules;
use PHPUnit\Framework\TestCase;

class PassengerFareProposalRulesTest extends TestCase
{
    public function testTotalRequiresPositiveCentsAndChecksOverflow(): void
    {
        $this->assertSame(2750, Rules::total(2500, 250, 'BRL'));

        foreach ([0, -1] as $fare) {
            try {
                Rules::total($fare, 0, 'BRL');
                $this->fail('Invalid fare should be rejected.');
            } catch (InvalidArgumentException $e) {
                $this->assertSame('Invalid fare proposal terms.', $e->getMessage());
            }
        }

        foreach ([[2500, -1, 'BRL'], [2500, 0, 'USD']] as [$fare, $fee, $currency]) {
            try {
                Rules::total($fare, $fee, $currency);
                $this->fail('Invalid fee or currency should be rejected.');
            } catch (InvalidArgumentException $e) {
                $this->assertSame('Invalid fare proposal terms.', $e->getMessage());
            }
        }

        $this->assertSame(1000000000, Rules::total(1000000000, 0, 'BRL'));
        $this->expectException(InvalidArgumentException::class);
        Rules::total(1, PHP_INT_MAX, 'BRL');
    }

    public function testPassengerCanAcceptAndOwnerDriverCanRevoke(): void
    {
        $this->expectNotToPerformAssertions();
        $expires = new DateTimeImmutable('2026-12-06T15:00:00+00:00');
        $now     = new DateTimeImmutable('2026-12-06T14:00:00+00:00');

        Rules::assertDecision('pending', 'accepted', 'customer', 'customer-1', 'driver-1', 'customer-1', 'company-1', 'company-1', $expires, $now);
        Rules::assertDecision('pending', 'revoked', 'driver', 'driver-1', 'driver-1', 'customer-1', 'company-1', 'company-1', $expires, $now);
    }

    public function testExpiredCrossCompanyAndWrongActorDecisionsAreRejected(): void
    {
        $future = new DateTimeImmutable('2026-12-06T15:00:00+00:00');
        $now    = new DateTimeImmutable('2026-12-06T14:00:00+00:00');
        $cases  = [
            ['pending', 'accepted', 'customer', 'other-customer', 'company-1', 'company-1', $future],
            ['pending', 'accepted', 'driver', 'driver-1', 'company-1', 'company-1', $future],
            ['pending', 'revoked', 'driver', 'other-driver', 'company-1', 'company-1', $future],
            ['accepted', 'declined', 'customer', 'customer-1', 'company-1', 'company-1', $future],
            ['pending', 'accepted', 'customer', 'customer-1', 'other-company', 'company-1', $future],
            ['pending', 'accepted', 'customer', 'customer-1', 'company-1', 'company-1', $now],
        ];

        foreach ($cases as [$status, $decision, $actor, $actorUuid, $company, $proposalCompany, $expires]) {
            try {
                Rules::assertDecision($status, $decision, $actor, $actorUuid, 'driver-1', 'customer-1', $company, $proposalCompany, $expires, $now);
                $this->fail('Invalid decision should be rejected.');
            } catch (DomainException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }
}
