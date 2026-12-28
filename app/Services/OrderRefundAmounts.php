<?php

namespace App\Services;

class OrderRefundAmounts
{
    /** All inputs and outputs are paisa to keep the refund limit exact. */
    public function remaining(int $prepaid, int $cancellationCredits, int $returnRefunds): int
    {
        return max(0, $prepaid - max(0, $cancellationCredits) - max(0, $returnRefunds));
    }

    /** @return array{withdrawable: int, reward: int} */
    public function split(int $amount, int $withdrawablePaid, int $withdrawableAlreadyReturned): array
    {
        $withdrawable = min(max(0, $amount), max(0, $withdrawablePaid - $withdrawableAlreadyReturned));
        return ['withdrawable' => $withdrawable, 'reward' => max(0, $amount - $withdrawable)];
    }
}
