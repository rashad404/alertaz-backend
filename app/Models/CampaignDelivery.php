<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CampaignDelivery extends Model
{
    protected $guarded = ['id'];
    protected $casts = ['payload' => 'array'];
    public function campaign() { return $this->belongsTo(Campaign::class); }
}
