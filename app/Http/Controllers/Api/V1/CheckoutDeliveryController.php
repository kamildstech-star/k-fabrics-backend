<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\CheckoutDelivery;
use Illuminate\Http\JsonResponse;

class CheckoutDeliveryController extends Controller
{
    public function __invoke(CheckoutDelivery $delivery): JsonResponse
    {
        return response()->json(['data' => $delivery->options()])->header('Cache-Control', 'no-store');
    }
}
