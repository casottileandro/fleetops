<?php

namespace Fleetbase\FleetOps\Models;

use Fleetbase\Casts\Json;
use Fleetbase\Models\Model;
use Fleetbase\Traits\HasUuid;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A pending driver price, distinct from an accepted ServiceQuote/PurchaseRate.
 * Only the proposal service may change its status and purchase a quote.
 */
class PassengerFareProposal extends Model
{
    use HasUuid;

    protected $table = 'passenger_fare_proposals';

    protected $fillable = [
        'company_uuid', 'driver_uuid', 'customer_uuid', 'order_uuid', 'service_rate_uuid',
        'origin', 'currency', 'fare_amount', 'customer_fee', 'customer_total',
        'pickup', 'dropoff', 'idempotency_key', 'expires_at', 'meta',
    ];

    protected $casts = [
        'pickup' => Json::class,
        'dropoff' => Json::class,
        'meta' => Json::class,
        'fare_amount' => 'integer',
        'customer_fee' => 'integer',
        'customer_total' => 'integer',
        'version' => 'integer',
        'expires_at' => 'datetime',
        'decided_at' => 'datetime',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_uuid', 'uuid');
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class, 'driver_uuid', 'uuid');
    }
}
