<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrderRefundParcel extends Model
{
    protected $table = 'order_refund_parcels';
    protected $fillable = ['order_id', 'store_group_id', 'amount'];
    protected function casts(): array { return ['amount' => 'decimal:2']; }
}
