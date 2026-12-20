<?php

namespace App\Http\Controllers;

use App\Domain\Resources\ResourceRequirementService;
use App\Models\AppointmentType;
use App\Models\AppointmentTypeStaffingGroup;
use App\Models\Resource;
use App\Models\ResourceGroup;
use App\Support\Organizations\OrganizationContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AppointmentTypeStaffingController extends Controller
{
    public function edit(Request $request, AppointmentType $appointmentType, OrganizationContext $context): View
    {
        $this->ensureAccess($appointmentType, $context);
        $groups = ResourceGroup::where('organization_id', $appointmentType->organization_id)->with('members')->orderBy('name')->get();
        $rules = AppointmentTypeStaffingGroup::where('appointment_type_id', $appointmentType->getKey())->with(['group', 'initialResources'])->get();
        $selectedGroup = $groups->firstWhere('uuid', old('group_uuid', $request->query('group'))) ?? $groups->firstWhere('is_active', true);
        $selectedRule = $selectedGroup === null ? null : $rules->firstWhere('resource_group_id', $selectedGroup->getKey());

        return view('appointment-types.staffing', [
            'appointmentType' => $appointmentType,
            'groups' => $groups,
            'rules' => $rules,
            'selectedGroup' => $selectedGroup,
            'selectedRule' => $selectedRule,
            'resources' => $appointmentType->resources()->with('person')->orderBy('resources.name')->get(),
        ]);
    }

    public function store(Request $request, AppointmentType $appointmentType, OrganizationContext $context): RedirectResponse
    {
        $this->ensureAccess($appointmentType, $context);
        $data = $request->validate([
            'group_uuid' => ['required', 'uuid'],
            'minimum_staff' => ['required', 'integer', 'between:0,100'],
            'desired_staff' => ['required', 'integer', 'between:1,100', 'gte:minimum_staff'],
            'initial_resources' => ['sometimes', 'array', 'max:100'],
            'initial_resources.*' => ['required', 'uuid', 'distinct'],
        ]);

        DB::transaction(function () use ($appointmentType, $data): void {
            $type = AppointmentType::whereKey($appointmentType->getKey())->lockForUpdate()->firstOrFail();
            $group = ResourceGroup::where('organization_id', $type->organization_id)->whereUuid($data['group_uuid'])
                ->where('is_active', true)->lockForUpdate()->first();
            if ($group === null) {
                throw ValidationException::withMessages(['group_uuid' => 'Choose an active resource group in this organization.']);
            }
            $rule = AppointmentTypeStaffingGroup::where('appointment_type_id', $type->getKey())->where('resource_group_id', $group->getKey())->first();
            $resources = $type->resources()->with('person')->get()->keyBy('uuid');
            $memberIds = $group->members()->pluck('resources.id')->all();
            $selected = collect($data['initial_resources'] ?? [])->map(function (string $uuid) use ($resources, $memberIds): Resource {
                $resource = $resources->get($uuid);
                if ($resource === null || $resource->type !== 'person' || blank($resource->person?->primary_email)
                    || ! in_array($resource->getKey(), $memberIds, true)) {
                    throw ValidationException::withMessages(['initial_resources' => 'Initial candidates must be people with email, assigned to this appointment type and members of the selected organization group.']);
                }
                return $resource;
            });
            $requirements = app(ResourceRequirementService::class);
            if ($selected->pluck('person_id')->unique()->count() !== $selected->count()) {
                throw ValidationException::withMessages(['initial_resources' => 'Choose each person only once, even if they have more than one resource.']);
            }
            $legacyNames = [];
            foreach ($selected as $resource) {
                if ($resource->conditionalRequirementRules()->whereHas('question', fn ($q) => $q->where('appointment_type_id', $type->getKey()))->exists()) {
                    throw ValidationException::withMessages(['initial_resources' => 'A resource used by a conditional question must keep its separate assignment.']);
                }
                if ($requirements->isReplacement($resource)) {
                    $legacyNames[Str::lower(Str::squish($resource->pivot->replacement_group))] = Str::squish($resource->pivot->replacement_group);
                } elseif ($resource->pivot->requirement_mode !== 'optional') {
                    throw ValidationException::withMessages(['initial_resources' => 'Set initial candidates explicitly to Optional, or choose a complete existing replacement group. Inherited defaults and individually required duties keep their separate confirmation.']);
                }
            }
            if (count($legacyNames) > 1) {
                throw ValidationException::withMessages(['initial_resources' => 'Map one existing replacement group at a time.']);
            }
            $legacyName = $legacyNames === [] ? null : reset($legacyNames);
            if ($legacyName !== null) {
                $legacyResources = $resources->filter(fn (Resource $resource): bool => $requirements->isReplacement($resource)
                    && Str::lower(Str::squish($resource->pivot->replacement_group)) === Str::lower($legacyName));
                if ($legacyResources->count() !== $selected->count()
                    || $legacyResources->pluck('uuid')->diff($selected->pluck('uuid'))->isNotEmpty()) {
                    throw ValidationException::withMessages(['initial_resources' => 'Select every member of the existing replacement group, without mixing other optional resources.']);
                }
            }
            $otherRules = AppointmentTypeStaffingGroup::where('appointment_type_id', $type->getKey());
            if ($rule !== null) {
                $otherRules->whereKeyNot($rule->getKey());
            }
            if ($selected->isNotEmpty() && $otherRules->whereHas('initialResources', fn ($q) => $q->whereIn('resources.person_id', $selected->pluck('person_id')->all()))->exists()) {
                throw ValidationException::withMessages(['initial_resources' => 'An initial candidate can fill only one staffing group in this appointment type.']);
            }
            $rule ??= new AppointmentTypeStaffingGroup(['appointment_type_id' => $type->getKey(), 'resource_group_id' => $group->getKey()]);
            $rule->fill(['minimum_staff' => (int) $data['minimum_staff'], 'desired_staff' => (int) $data['desired_staff'], 'legacy_replacement_group' => $legacyName])->save();
            $rule->initialResources()->sync($selected->map->getKey()->all());
        }, 3);

        return back()->with('success', 'On-demand staffing saved for new appointments. Existing appointments were not changed.');
    }

    public function destroy(AppointmentType $appointmentType, AppointmentTypeStaffingGroup $staffingRule, OrganizationContext $context): RedirectResponse
    {
        $this->ensureAccess($appointmentType, $context);
        abort_unless(hash_equals($appointmentType->getKey(), $staffingRule->appointment_type_id), 404);
        DB::transaction(function () use ($appointmentType, $staffingRule): void {
            AppointmentType::whereKey($appointmentType->getKey())->lockForUpdate()->firstOrFail();
            $staffingRule->delete();
        });

        return back()->with('success', 'On-demand staffing removed from this appointment type. Existing appointments keep their staffing requests.');
    }

    private function ensureAccess(AppointmentType $type, OrganizationContext $context): void
    {
        abort_unless(hash_equals($context->organization()->getKey(), $type->organization_id), 404);
        $this->authorize('manageScheduling', $context->organization());
    }
}
