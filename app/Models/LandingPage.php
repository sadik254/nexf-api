<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LandingPage extends Model
{
    protected $fillable = ['slug', 'enabled', 'headline', 'payload'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'payload' => 'array'];
    }

    public function activityLabel(): string
    {
        return $this->headline ?: $this->slug;
    }
}
