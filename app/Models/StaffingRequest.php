<?php

namespace App\Models;

use App\Models\Concerns\HasBinaryUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StaffingRequest extends Model
{
    use HasBinaryUuid;

    protected $fillable = [
        'organization_id', 'appointment_id', 'resource_group_id', 'group_name', 'minimum_staff', 'desired_staff',
        'escalation_mode', 'response_timeout_minutes', 'cutoff_minutes', 'max_invitations', 'legacy_replacement_group',
        'starts_at_utc', 'ends_at_utc', 'status', 'activated_at_utc', 'closed_at_utc', 'automatic_paused',
    ];
    protected $hidden = ['id', 'organization_id', 'appointment_id', 'resource_group_id'];
    protected $appends = ['uuid'];

    protected function casts(): array
    {
        return [
            'minimum_staff' => 'integer', 'desired_staff' => 'integer', 'response_timeout_minutes' => 'integer',
            'cutoff_minutes' => 'integer', 'max_invitations' => 'integer', 'automatic_paused' => 'boolean',
            'starts_at_utc' => 'immutable_datetime', 'ends_at_utc' => 'immutable_datetime',
            'activated_at_utc' => 'immutable_datetime', 'closed_at_utc' => 'immutable_datetime',
        ];
    }

    public function organization(): BelongsTo { return $this->belongsTo(Organization::class); }
    public function appointment(): BelongsTo { return $this->belongsTo(Appointment::class); }
    public function group(): BelongsTo { return $this->belongsTo(ResourceGroup::class, 'resource_group_id'); }
    public function invitations(): HasMany { return $this->hasMany(StaffingInvitation::class); }
    public function filledCount(): int { return $this->invitations()->where('status', 'accepted')->count(); }
    public function pendingCount(): int { return $this->invitations()->where('status', 'pending')->count(); }
    public function vacancies(): int { return max(0, $this->desired_staff - $this->filledCount()); }
}
