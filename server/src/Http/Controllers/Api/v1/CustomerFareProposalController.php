<?php

namespace Fleetbase\FleetOps\Http\Controllers\Api\v1;

use Fleetbase\FleetOps\Models\PassengerFareProposal;
use Fleetbase\FleetOps\Support\CustomerAuth;
use Fleetbase\FleetOps\Support\PassengerFareProposalDecisions;
use Fleetbase\FleetOps\Support\PassengerFareProposalAcceptance;
use Fleetbase\FleetOps\Support\DriverFareOrders;
use Illuminate\Http\Request;
use DomainException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Fleetbase\Http\Controllers\Controller;

/** The signed-in passenger may read only their own unexpired price proposals. */
class CustomerFareProposalController extends Controller
{
    public function query()
    {
        $customer = CustomerAuth::current();
        $company  = session('company');
        if (!$customer || !$company || $customer->company_uuid !== $company) {
            return response()->apiError('Not authenticated.', 401);
        }

        $rows = PassengerFareProposal::with('order')->where('company_uuid', $company)
            ->where('customer_uuid', $customer->uuid)
            ->where('status', 'pending')
            ->where('expires_at', '>', now())
            ->latest()
            ->limit(20)
            ->get();

        return response()->json(['data' => $rows->map(fn (PassengerFareProposal $row) => static::publicRow($row))->values()]);
    }

    public function find(string $id)
    {
        $customer = CustomerAuth::current();
        $company  = session('company');
        if (!$customer || !$company || $customer->company_uuid !== $company) {
            return response()->apiError('Not authenticated.', 401);
        }

        $row = PassengerFareProposal::with('order')->where('uuid', $id)
            ->where('company_uuid', $company)
            ->where('customer_uuid', $customer->uuid)
            ->where('status', 'pending')
            ->where('expires_at', '>', now())
            ->first();

        return $row ? response()->json(static::publicRow($row)) : response()->apiError('Proposal not found.', 404);
    }


    public function accept(Request $request, string $id)
    {
        $customer = CustomerAuth::current();
        $company = session('company');
        if (!$customer || !$company || $customer->company_uuid !== $company) {
            return response()->apiError('Not authenticated.', 401);
        }

        $paymentMethod = $request->input('payment_method');
        if (!in_array($paymentMethod, ['cash', 'pix_direct'], true)) {
            return response()->apiError('Choose cash or direct Pix for this fare.', 422);
        }

        try {
            $proposal = PassengerFareProposalAcceptance::accept(
                $id, $customer->uuid, $company, $paymentMethod, DriverFareOrders::create(...)
            );
        } catch (ModelNotFoundException $e) {
            return response()->apiError('Proposal not found.', 404);
        } catch (DomainException $e) {
            return response()->apiError($e->getMessage(), 409);
        }

        return response()->json(static::publicRow($proposal->load('order')));
    }

    public function decline(string $id)
    {
        $customer = CustomerAuth::current();
        $company  = session('company');
        if (!$customer || !$company || $customer->company_uuid !== $company) {
            return response()->apiError('Not authenticated.', 401);
        }

        try {
            $proposal = PassengerFareProposalDecisions::decide($id, 'declined', 'customer', $customer->uuid, $company);
        } catch (ModelNotFoundException $e) {
            return response()->apiError('Proposal not found.', 404);
        } catch (DomainException $e) {
            return response()->apiError($e->getMessage(), 409);
        }

        return response()->json(static::publicRow($proposal));
    }

    protected static function publicRow(PassengerFareProposal $row): array
    {
        return [
            'id'           => $row->uuid,
            'origin'       => $row->origin,
            'order_id'     => $row->order?->public_id,
            'status'       => $row->status,
            'fare_amount'  => $row->fare_amount,
            'customer_fee' => $row->customer_fee,
            'total'        => $row->customer_total,
            'currency'     => $row->currency,
            'pickup'       => $row->pickup,
            'dropoff'      => $row->dropoff,
            'expires_at'   => $row->expires_at?->toISOString(),
            'version'      => $row->version,
        ];
    }
}
