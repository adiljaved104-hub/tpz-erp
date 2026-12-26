<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class UserPasskey extends Model
{
    protected $fillable = ['user_id', 'credential_digest', 'record'];

    protected $hidden = ['record', 'credential_digest'];

    protected $casts = ['record' => 'encrypted:array'];
}
