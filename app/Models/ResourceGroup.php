<?php

namespace App\Models;

use App\Models\Concerns\HasBinaryUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ResourceGroup extends Model
{
    use HasBinaryUuid;

    protected $fillable = ['organization_id', 'name', 'is_active', 'escalation_mode', 'response_timeout_minutes', 'cutoff_minutes', 'max_invitations'];
    protected $attributes = ['is_active' => true, 'escalation_mode' => 'manual', 'response_timeout_minutes' => 120, 'cutoff_minutes' => 60, 'max_invitations' => 20];
    protected $hidden = ['id', 'organization_id'];
    protected $appends = ['uuid'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'response_timeout_minutes' => 'integer', 'cutoff_minutes' => 'integer', 'max_invitations' => 'integer'];
    }

    public function organization(): BelongsTo { return $this->belongsTo(Organization::class); }
    public function members(): BelongsToMany
    {
        return $this->belongsToMany(Resource::class, 'resource_group_members')
            ->withPivot('priority', 'automatic_eligible')->withTimestamps();
    }
    public function staffingRules(): HasMany { return $this->hasMany(AppointmentTypeStaffingGroup::class); }
    public function staffingRequests(): HasMany { return $this->hasMany(StaffingRequest::class); }
}
