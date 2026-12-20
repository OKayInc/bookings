<?php

namespace App\Http\Controllers;

use App\Models\Organization;
use App\Models\Resource;
use App\Models\ResourceGroup;
use App\Support\Organizations\OrganizationContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ResourceGroupController extends Controller
{
    public function index(OrganizationContext $context): View
    {
        $organization = $context->organization();
        $this->authorize('manageScheduling', $organization);

        return view('resource-groups.index', [
            'groups' => ResourceGroup::where('organization_id', $organization->getKey())->withCount('members')->orderBy('name')->paginate(25),
        ]);
    }

    public function create(OrganizationContext $context): View
    {
        $this->authorize('manageScheduling', $context->organization());

        return view('resource-groups.form', $this->formData($context->organization(), null));
    }

    public function store(Request $request, OrganizationContext $context): RedirectResponse
    {
        $organization = $context->organization();
        $this->authorize('manageScheduling', $organization);
        $group = $this->save($request, $organization, null);

        return redirect()->route('resource-groups.edit', $group)->with('success', 'Resource group created. Choose it in an appointment type’s on-demand staffing settings when needed.');
    }

    public function edit(ResourceGroup $resourceGroup, OrganizationContext $context): View
    {
        $this->ensureAccess($resourceGroup, $context);

        return view('resource-groups.form', $this->formData($context->organization(), $resourceGroup));
    }

    public function update(Request $request, ResourceGroup $resourceGroup, OrganizationContext $context): RedirectResponse
    {
        $this->ensureAccess($resourceGroup, $context);
        $this->save($request, $context->organization(), $resourceGroup);

        return back()->with('success', 'Resource group saved. Existing appointments keep their staffing requirements and invitation settings.');
    }

    private function ensureAccess(ResourceGroup $group, OrganizationContext $context): void
    {
        abort_unless(hash_equals($context->organization()->getKey(), $group->organization_id), 404);
        $this->authorize('manageScheduling', $context->organization());
    }

    private function formData(Organization $organization, ?ResourceGroup $group): array
    {
        return [
            'group' => $group?->load('members'),
            'resources' => $organization->resources()->where('resources.type', 'person')
                ->whereHas('person', fn ($q) => $q->whereNotNull('primary_email')->where('primary_email', '!=', ''))
                ->with('person')->orderBy('resources.name')->get(),
        ];
    }

    private function save(Request $request, Organization $organization, ?ResourceGroup $group): ResourceGroup
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'is_active' => ['nullable', 'boolean'],
            'escalation_mode' => ['required', 'in:manual,automatic'],
            'response_timeout_minutes' => ['required', 'integer', 'between:1,10080'],
            'cutoff_minutes' => ['required', 'integer', 'between:0,10080'],
            'max_invitations' => ['required', 'integer', 'between:1,100'],
            'members' => ['sometimes', 'array', 'max:500'],
            'members.*' => ['required', 'uuid', 'distinct'],
            'priorities' => ['sometimes', 'array', 'max:500'],
            'priorities.*' => ['required', 'integer', 'between:0,100000'],
            'automatic_members' => ['sometimes', 'array', 'max:500'],
            'automatic_members.*' => ['required', 'uuid', 'distinct'],
        ]);
        $name = Str::squish($data['name']);
        if ($name === '') {
            throw ValidationException::withMessages(['name' => 'Enter a group name.']);
        }

        return DB::transaction(function () use ($request, $organization, $group, $data, $name): ResourceGroup {
            Organization::whereKey($organization->getKey())->lockForUpdate()->firstOrFail();
            $duplicate = ResourceGroup::where('organization_id', $organization->getKey())->where('name', $name);
            if ($group !== null) {
                $duplicate->whereKeyNot($group->getKey());
            }
            if ($duplicate->exists()) {
                throw ValidationException::withMessages(['name' => 'This organization already has a group with that name.']);
            }

            $resources = $this->formData($organization, null)['resources']->keyBy('uuid');
            $members = [];
            foreach ($data['members'] ?? [] as $uuid) {
                $resource = $resources->get($uuid);
                if ($resource === null) {
                    throw ValidationException::withMessages(['members' => 'Choose people resources available to this organization with a contact email.']);
                }
                $members[$resource->getKey()] = [
                    'priority' => (int) ($data['priorities'][$uuid] ?? 100),
                    'automatic_eligible' => in_array($uuid, $data['automatic_members'] ?? [], true),
                ];
            }

            // A roster edit never silently rewrites appointment-type selections.
            if ($group !== null) {
                $configured = DB::table('appointment_type_staffing_candidates as candidates')
                    ->join('appointment_type_staffing_groups as rules', 'rules.id', '=', 'candidates.staffing_rule_id')
                    ->where('rules.resource_group_id', $group->getKey())->pluck('candidates.resource_id')->all();
                if (array_diff($configured, array_keys($members)) !== []) {
                    throw ValidationException::withMessages(['members' => 'Remove this person from the appointment type’s initial staffing candidates before removing their group membership. Existing appointments will be kept.']);
                }
            }

            $group ??= new ResourceGroup(['organization_id' => $organization->getKey()]);
            $group->fill([
                'name' => $name,
                'is_active' => $request->boolean('is_active'),
                'escalation_mode' => $data['escalation_mode'],
                'response_timeout_minutes' => (int) $data['response_timeout_minutes'],
                'cutoff_minutes' => (int) $data['cutoff_minutes'],
                'max_invitations' => (int) $data['max_invitations'],
            ])->save();
            $group->members()->sync($members);

            return $group;
        }, 3);
    }
}
