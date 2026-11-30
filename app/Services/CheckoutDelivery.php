<?php

namespace App\Services;

use Illuminate\Validation\ValidationException;

class CheckoutDelivery
{
    public function options(): array
    {
        $cities = $this->cities();

        return [
            'coverage_mode' => $cities === [] ? 'manual' : 'verified_list',
            'cities' => array_values($cities),
            'standard_fee' => Money::publicAmount((int) config('checkout.shipping_fee_minor')),
            'free_shipping_at' => Money::publicAmount((int) config('checkout.free_shipping_at_minor')),
        ];
    }

    public function canonicalCity(string $value): string
    {
        $label = $this->clean($value);
        $cities = $this->cities();

        if ($cities === []) {
            if ($label === '') {
                throw ValidationException::withMessages(['city' => 'Enter your delivery city.']);
            }

            return $label;
        }

        $id = $this->id($label);
        if (! isset($cities[$id])) {
            throw ValidationException::withMessages(['city' => 'Delivery is not available for this city. Choose a supported city.']);
        }

        return $cities[$id]['label'];
    }

    private function cities(): array
    {
        $configured = config('checkout.delivery_cities', '');
        $labels = is_array($configured) ? $configured : explode(',', (string) $configured);
        $cities = [];
        foreach ($labels as $label) {
            if (! is_string($label)) {
                continue;
            }
            $label = $this->clean($label);
            $id = $this->id($label);
            if ($id !== '' && mb_strlen($label) <= 100 && ! isset($cities[$id])) {
                $cities[$id] = ['id' => $id, 'label' => $label];
            }
        }

        return $cities;
    }

    private function clean(string $value): string
    {
        return trim(preg_replace('/[\p{Z}\s]+/u', ' ', $value) ?? '');
    }

    private function id(string $value): string
    {
        return implode('-', preg_split('/[^\p{L}\p{M}\p{N}]+/u', mb_strtolower($value), -1, PREG_SPLIT_NO_EMPTY) ?: []);
    }
}
