<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class HeaderWeatherSetting extends Model
{
    protected $guarded = [];

    protected $hidden = ['api_key_encrypted'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'provider_approved' => 'boolean', 'offices' => 'array', 'api_key_encrypted' => 'encrypted'];
    }
}
