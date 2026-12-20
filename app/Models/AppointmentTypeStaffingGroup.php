<?php

namespace App\Models;

use App\Models\Concerns\HasBinaryUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class AppointmentTypeStaffingGroup extends Model
{
    use HasBinaryUuid;

    protected $fillable = ['appointment_type_id', 'resource_group_id', 'minimum_staff', 'desired_staff', 'legacy_replacement_group'];
    protected $hidden = ['id', 'appointment_type_id', 'resource_group_id'];
    protected $appends = ['uuid'];

    protected function casts(): array { return ['minimum_staff' => 'integer', 'desired_staff' => 'integer']; }
    public function appointmentType(): BelongsTo { return $this->belongsTo(AppointmentType::class); }
    public function group(): BelongsTo { return $this->belongsTo(ResourceGroup::class, 'resource_group_id'); }
    public function initialResources(): BelongsToMany
    {
        return $this->belongsToMany(Resource::class, 'appointment_type_staffing_candidates', 'staffing_rule_id', 'resource_id');
    }
}
