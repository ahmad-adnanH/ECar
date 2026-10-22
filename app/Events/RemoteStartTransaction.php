<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class RemoteStartTransaction implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public $chargerId;
    public $payload;

    public function __construct($chargerId, $payload)
    {
        $this->chargerId = $chargerId;
        $this->payload = $payload;
    }

    // تحديد القناة التي سيستمع إليها الشاحن
    public function broadcastOn(): array
    {
        return [
            new Channel('charger.' . $this->chargerId),
        ];
    }

    // تحديد اسم الحدث كما يتوقعه بروتوكول OCPP
    public function broadcastAs(): string
    {
        return 'RemoteStartTransaction';
    }
}
