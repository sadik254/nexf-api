<?php

namespace App\Services;

/** Allocates a parcel-level amount to its lines without inventing kept items. */
class PartialDeliveryAccountingService
{
    /**
     * @param array<int|string, int> $lineWeights Original line values in paisa, keyed by line ID.
     * @return array<int|string, int> Allocated paisa, keyed by line ID.
     */
    public function allocate(int $amount, array $lineWeights): array
    {
        $weights = array_map(fn ($weight) => max(0, (int) $weight), $lineWeights);
        $allocations = array_fill_keys(array_keys($weights), 0);
        $amount = max(0, $amount);
        $total = array_sum($weights);
        if ($amount === 0 || $total === 0) return $allocations;

        $remainders = [];
        foreach ($weights as $key => $weight) {
            [$allocations[$key], $remainders[$key]] = $this->multiplyDivide($amount, $weight, $total);
        }
        arsort($remainders, SORT_NUMERIC);
        $remaining = $amount - array_sum($allocations);
        foreach (array_keys($remainders) as $key) {
            if ($remaining-- <= 0) break;
            $allocations[$key]++;
        }

        return $allocations;
    }

    /** Exact quotient and remainder without overflowing the product. */
    private function multiplyDivide(int $amount, int $weight, int $total): array
    {
        $quotient = 0;
        $remainder = 0;
        $partQuotient = intdiv($amount, $total);
        $partRemainder = $amount % $total;
        while ($weight > 0) {
            if ($weight % 2 === 1) {
                $quotient += $partQuotient;
                if ($remainder >= $total - $partRemainder) {
                    $remainder -= $total - $partRemainder;
                    $quotient++;
                } else {
                    $remainder += $partRemainder;
                }
            }
            $weight = intdiv($weight, 2);
            if ($weight === 0) break;
            $partQuotient *= 2;
            if ($partRemainder >= $total - $partRemainder) {
                $partRemainder -= $total - $partRemainder;
                $partQuotient++;
            } else {
                $partRemainder *= 2;
            }
        }
        return [$quotient, $remainder];
    }
}
