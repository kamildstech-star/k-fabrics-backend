<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CheckoutAttempt extends Model
{
    protected $fillable = ['key_hash', 'owner_hash', 'order_id', 'state', 'expires_at'];

    protected $hidden = ['key_hash', 'owner_hash'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime'];
    }
}
