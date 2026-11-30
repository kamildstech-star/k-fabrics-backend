<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderShipmentEvent extends Model
{
    protected $fillable = ['staff_id', 'event', 'details'];

    protected $casts = ['details' => 'array'];

    public function operator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'staff_id');
    }
}
