<?php

namespace Fleetbase\FleetOps\Notifications;

use Fleetbase\FleetOps\Models\PassengerFareProposal;
use Fleetbase\Push\Concerns\PushesToApps;
use Fleetbase\Push\Contracts\SendsToPushApps;
use Fleetbase\Push\PushAppChannel;
use Fleetbase\Support\PushNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use NotificationChannels\Apn\ApnChannel;
use NotificationChannels\Fcm\FcmChannel;

/** Alerts the passenger to open their authenticated list of pending offers. */
class PassengerFareProposed extends Notification implements ShouldQueue, SendsToPushApps
{
    use Queueable;
    use PushesToApps;

    public static string $name = 'Passenger Fare Proposed';
    public static string $description = 'Notify a passenger of a new driver fare proposal.';
    public static string $package = 'fleet-ops';

    public string $title = 'Nova proposta de corrida';
    public string $message = 'Um motorista enviou um valor. Abra o aplicativo para aceitar ou recusar.';
    public array $data;

    public function __construct(PassengerFareProposal $proposal)
    {
        $this->data = ['type' => 'fare_proposal', 'id' => $proposal->uuid];
        $this->afterCommit();
    }

    public function via($notifiable): array
    {
        return [FcmChannel::class, ApnChannel::class, PushAppChannel::class];
    }

    // Provider-specific message conversion requires live push credentials and is validated on devices.
    // @codeCoverageIgnoreStart
    public function toFcm($notifiable)
    {
        return PushNotification::createFcmMessage($this->title, $this->message, $this->data);
    }

    public function toApn($notifiable)
    {
        return PushNotification::createApnMessage($this->title, $this->message, $this->data, 'view_fare_proposal');
    }
    // @codeCoverageIgnoreEnd
}
