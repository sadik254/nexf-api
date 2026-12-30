<?php

namespace App\Services;

class CourierDeliveryResultService
{
    public function reportedAt(mixed $value, $fallback): \Carbon\CarbonImmutable
    {
        try {
            return is_string($value) && trim($value) !== ''
                ? \Carbon\CarbonImmutable::parse($value, 'Asia/Dhaka')->utc()
                : \Carbon\CarbonImmutable::parse($fallback)->utc();
        } catch (\Throwable) {
            return \Carbon\CarbonImmutable::parse($fallback)->utc();
        }
    }

    /** Classifies only final Steadfast statuses; a null amount remains unknown. */
    public function classify(string $status, int $prepaidPaisa, ?int $collectedPaisa, int $highestDeliveryChargePaisa): ?string
    {
        $status = strtolower(trim($status));
        if ($status === 'cancelled') return 'not_received';
        if ($status !== 'partial_delivered') return null;
        if ($collectedPaisa !== null && $prepaidPaisa <= 0 && $collectedPaisa <= $highestDeliveryChargePaisa) return 'not_received';
        return 'partial';
    }
}
