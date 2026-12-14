<?php

namespace Fleetbase\FleetOps\Http\Controllers\Api\v1;

use DomainException;
use Fleetbase\FleetOps\Models\Contact;
use Fleetbase\FleetOps\Notifications\PassengerFareProposed;
use Fleetbase\FleetOps\Support\PassengerFareProposalDecisions;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Fleetbase\FleetOps\Support\DriverToken;
use Fleetbase\FleetOps\Support\NavigatorSettings;
use Fleetbase\FleetOps\Support\PassengerFareProposalOffers;
use Fleetbase\Http\Controllers\Controller;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Illuminate\Support\Facades\Log;

/** A signed-in driver proposes a fare to a passenger in the same organization. */
class DriverFareProposalController extends Controller
{
    public function create(Request $request)
    {
        $driver = DriverToken::driver($request);
        $company = session('company');
        if (!$driver || !$company || $driver->company_uuid !== $company) {
            return response()->apiError('Driver authentication required.', 401);
        }

        $settings = NavigatorSettings::get($company);
        if (!$settings['allowDriverCreateOrders']) {
            return response()->apiError('Driver fare proposals are disabled.', 403);
        }

        $customerId = $request->input('customer_id');
        if (!is_string($customerId) || $customerId === '') {
            return response()->apiError('A passenger is required.', 422);
        }
        $customer = Contact::where('company_uuid', $company)
            ->where('type', 'customer')
            ->where('public_id', $customerId)
            ->first();
        if (!$customer) {
            return response()->apiError('Passenger not found.', 404);
        }

        $fare = $request->input('fare_amount');
        $pickup = $request->input('pickup');
        $dropoff = $request->input('dropoff');
        $key = $request->header('Idempotency-Key');
        if (!is_int($fare) || !is_array($pickup) || !is_array($dropoff) || !is_string($key)) {
            return response()->apiError('Invalid fare, route or idempotency key.', 422);
        }

        try {
            // The passenger has not selected a payment method; no card fee can be quoted yet.
            $proposal = PassengerFareProposalOffers::create($driver, $customer, $fare, 0, $pickup, $dropoff, $key);
        } catch (InvalidArgumentException $e) {
            return response()->apiError($e->getMessage(), 422);
        } catch (DomainException $e) {
            return response()->apiError($e->getMessage(), 409);
        // @codeCoverageIgnoreStart
        } catch (QueryException $e) {
            // A simultaneous request with the same key can lose the database unique-key race.
            if (!in_array((int) ($e->errorInfo[1] ?? 0), [19, 1062], true)) {
                throw $e;
            }
            try {
                $proposal = PassengerFareProposalOffers::create($driver, $customer, $fare, 0, $pickup, $dropoff, $key);
            } catch (DomainException $conflict) {
                return response()->apiError($conflict->getMessage(), 409);
            }
        }
        // @codeCoverageIgnoreEnd

        if ($proposal->wasRecentlyCreated) {
            try {
                $customer->notify(new PassengerFareProposed($proposal));
            } catch (\Throwable $e) {
                if (app()->environment('testing')) {
                    throw $e;
                }
                // The proposal remains available through the passenger's pending-offers API.
                Log::warning('Unable to queue passenger fare proposal notification', [
                    'proposal' => $proposal->uuid,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return response()->json([
            'id' => $proposal->uuid,
            'status' => $proposal->status,
            'customer_id' => $customer->public_id,
            'fare_amount' => $proposal->fare_amount,
            'customer_fee' => $proposal->customer_fee,
            'total' => $proposal->customer_total,
            'currency' => $proposal->currency,
            'pickup' => $proposal->pickup,
            'dropoff' => $proposal->dropoff,
            'expires_at' => $proposal->expires_at?->toISOString(),
        ]);
    }
    public function revoke(Request $request, string $id)
    {
        $driver = DriverToken::driver($request);
        $company = session('company');
        if (!$driver || !$company || $driver->company_uuid !== $company) {
            return response()->apiError('Driver authentication required.', 401);
        }

        try {
            $proposal = PassengerFareProposalDecisions::decide($id, 'revoked', 'driver', $driver->uuid, $company);
        } catch (ModelNotFoundException $e) {
            return response()->apiError('Proposal not found.', 404);
        } catch (DomainException $e) {
            return response()->apiError($e->getMessage(), 409);
        }

        return response()->json(['id' => $proposal->uuid, 'status' => $proposal->status, 'version' => $proposal->version]);
    }
}
