<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WhatsAppTemplate extends Model
{
    protected $table = 'whatsapp_templates';
    protected $guarded = ['id'];
    protected $casts = ['variables' => 'array', 'examples' => 'array', 'button' => 'array', 'synced_at' => 'datetime'];
}
