<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ReferralRewardRecovery extends Model
{
    protected $fillable = ['order_id', 'customer_id', 'target_amount', 'recovered_reward', 'recovered_withdrawable'];

    protected function casts(): array
    {
        return ['target_amount' => 'decimal:2', 'recovered_reward' => 'decimal:2', 'recovered_withdrawable' => 'decimal:2'];
    }
}
