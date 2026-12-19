<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class IssueReport extends Model
{
    public function getDisplayReferenceAttribute(): string
    {
        return 'ISS-'.str_pad((string) $this->getKey(), 6, '0', STR_PAD_LEFT);
    }

    protected $guarded = [];

    protected function casts(): array
    {
        return ['resolved_at' => 'datetime', 'confirmed_at' => 'datetime', 'due_at' => 'datetime',
            'last_notified_at' => 'datetime', 'escalated_at' => 'datetime',
            'first_occurred_at' => 'datetime', 'last_occurred_at' => 'datetime', 'occurrence_count' => 'integer'];
    }

    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reporter_user_id');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_user_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(IssueEvent::class);
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(IssueAttachment::class);
    }
}
