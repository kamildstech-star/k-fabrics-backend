<?php

namespace App\Services;

use App\Models\Order;

class CustomerOrderStatus
{
    /**
     * Only predefined public labels are allowed. Staff notes remain private.
     */
    public static function details(Order $order): array
    {
        return [
            'rto_state' => array_key_exists($order->rto_state ?? '', Order::RTO_STATES) ? $order->rto_state : null,
            'cod_settlement_pending' => $order->payment_method === 'cod'
                && $order->order_status === 'delivered' && $order->payment_status === 'pending',
            'cod_confirmation_expires_at' => $order->payment_method === 'cod' && $order->order_status === 'pending'
                ? $order->cod_confirmation_expires_at?->toISOString()
                : null,
            'cancellation_reason_code' => $order->order_status === 'cancelled'
                ? match ($order->cancelled_reason) {
                    OrderLifecycle::COD_EXPIRY_REASON => 'cod_confirmation_expired',
                    OrderLifecycle::WHATSAPP_CANCEL_REASON => 'customer_cancelled',
                    default => 'order_cancelled',
                }
                : null,
        ];
    }
}
