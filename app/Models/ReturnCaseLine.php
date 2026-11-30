<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReturnCaseLine extends Model
{
    protected $fillable = ['order_item_id', 'requested_quantity', 'received_quantity', 'restocked_quantity'];

    protected function casts(): array
    {
        return [
            'requested_quantity' => 'integer', 'received_quantity' => 'integer', 'restocked_quantity' => 'integer',
        ];
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class, 'order_item_id');
    }
}
