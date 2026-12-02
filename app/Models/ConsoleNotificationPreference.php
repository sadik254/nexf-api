<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ConsoleNotificationPreference extends Model
{
    protected $fillable = ['actor_type', 'actor_id', 'kind', 'email', 'bell'];
    protected function casts(): array { return ['email' => 'boolean', 'bell' => 'boolean']; }
}
