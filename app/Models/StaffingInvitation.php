<?php

namespace App\Models;

use App\Models\Concerns\HasBinaryUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StaffingInvitation extends Model
{
    use HasBinaryUuid;

    protected $fillable = [
        'staffing_request_id', 'resource_id', 'person_id', 'invited_by_person_id', 'origin', 'owns_allocation', 'status',
        'response_token_hash', 'expires_at_utc', 'notification_sent_at_utc', 'responded_at_utc', 'response_note',
    ];
    protected $hidden = ['id', 'staffing_request_id', 'resource_id', 'person_id', 'invited_by_person_id', 'response_token_hash'];
    protected $appends = ['uuid'];

    protected function casts(): array
    {
        return ['owns_allocation' => 'boolean', 'expires_at_utc' => 'immutable_datetime', 'notification_sent_at_utc' => 'immutable_datetime', 'responded_at_utc' => 'immutable_datetime'];
    }

    public function request(): BelongsTo { return $this->belongsTo(StaffingRequest::class, 'staffing_request_id'); }
    public function resource(): BelongsTo { return $this->belongsTo(Resource::class); }
    public function person(): BelongsTo { return $this->belongsTo(Person::class); }
    public function invitedBy(): BelongsTo { return $this->belongsTo(Person::class, 'invited_by_person_id'); }
}
