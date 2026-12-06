<?php

namespace App\Events;

use App\Models\WhatsAppInboundMessage;

// Future satis.az forwarding subscribes here, after the signed payload is stored.
class WhatsAppMessageReceived
{
    public function __construct(public WhatsAppInboundMessage $message) {}
}
