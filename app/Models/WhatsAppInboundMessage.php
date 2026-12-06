<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WhatsAppInboundMessage extends Model
{
    protected $table = 'whatsapp_inbound_messages';
    protected $guarded = ['id'];
    protected $casts = ['payload' => 'array', 'received_at' => 'datetime'];
}
