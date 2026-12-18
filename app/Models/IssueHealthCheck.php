<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class IssueHealthCheck extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['checked_at' => 'immutable_datetime'];
    }
}
