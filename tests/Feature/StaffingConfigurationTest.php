<?php

namespace Tests\Feature;

use App\Enums\MembershipRole;
use App\Enums\MembershipStatus;
use App\Models\AppointmentType;
use App\Models\AppointmentTypeStaffingGroup;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Resource;
use App\Models\ResourceGroup;
use App\Models\StaffingInvitation;
use App\Models\StaffingRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class StaffingConfigurationTest extends TestCase
{
    use RefreshDatabase;

    public function test_roster_membership_is_independent_of_type_assignments_and_sends_no_invitations(): void
    {
        Notification::fake();
        $organization = $this->ownerContext();
        $type = $this->type($organization);
        $first = $this->person($organization, 'Help1');
        $second = $this->person($organization, 'Help2');
        $third = $this->person($organization, 'Help3');
        $type->resources()->attach([$first->getKey() => ['requirement_mode' => 'optional', 'is_required' => false], $second->getKey() => ['requirement_mode' => 'optional', 'is_required' => false]]);
        $this->post(route('resource-groups.store'), $this->groupPayload() + [
            'members' => [$first->uuid, $second->uuid, $third->uuid],
            'automatic_members' => [$third->uuid],
            'priorities' => [$first->uuid => 10, $second->uuid => 20, $third->uuid => 30],
        ])->assertSessionHasNoErrors();
        $group = ResourceGroup::sole();
        $this->assertCount(3, $group->members);
        $this->assertSame('manual', $group->escalation_mode);
        $this->assertFalse($type->resources()->whereKey($third->getKey())->exists());
        $this->get(route('resource-groups.edit', $group))->assertOk()->assertSee('Help3');
        $this->get(route('appointment-types.staffing.edit', $type))->assertOk()->assertSee('No on-demand groups are configured');

        $this->post(route('appointment-types.staffing.store', $type), [
            'group_uuid' => $group->uuid, 'minimum_staff' => 0, 'desired_staff' => 1,
            'initial_resources' => [$first->uuid, $second->uuid],
        ])->assertSessionHasNoErrors();
        $rule = AppointmentTypeStaffingGroup::sole();
        $this->assertSame(0, $rule->minimum_staff);
        $this->assertSame(1, $rule->desired_staff);
        $this->assertCount(2, $rule->initialResources);
        $this->assertCount(3, $group->fresh()->members);
        $this->assertSame(2, $type->resources()->count());
        $this->assertSame(0, StaffingRequest::count());
        Notification::assertNothingSent();
        $this->get(route('appointment-types.staffing.edit', [$type, 'group' => $group->uuid]))->assertOk()->assertSee('Help1, Help2');
    }

    public function test_configuration_is_scoped_to_authorized_organization_and_rejects_foreign_members(): void
    {
        $organization = $this->ownerContext();
        $other = Organization::factory()->create();
        $outsider = $this->person($other, 'Outside');
        $foreignGroup = $this->group($other);
        $this->post(route('resource-groups.store'), $this->groupPayload() + ['members' => [$outsider->uuid]])->assertSessionHasErrors('members');
        $this->get(route('resource-groups.edit', $foreignGroup))->assertNotFound();
        $this->put(route('resource-groups.update', $foreignGroup), $this->groupPayload())->assertNotFound();
        $type = $this->type($organization);
        $this->post(route('appointment-types.staffing.store', $type), [
            'group_uuid' => $foreignGroup->uuid, 'minimum_staff' => 0, 'desired_staff' => 1,
        ])->assertSessionHasErrors('group_uuid');
        $this->get(route('appointment-types.staffing.edit', $this->type($other)))->assertNotFound();

        $member = User::factory()->create();
        OrganizationMembership::create(['organization_id' => $organization->getKey(), 'person_id' => $member->person_id, 'role' => MembershipRole::Employee, 'status' => MembershipStatus::Active]);
        $this->actingAs($member)->get(route('resource-groups.index'))->assertForbidden();
        $this->post(route('appointment-types.staffing.store', $type), [])->assertForbidden();
    }

    public function test_minimum_desired_and_initial_resource_constraints_are_validated(): void
    {
        $organization = $this->ownerContext();
        $type = $this->type($organization);
        $required = $this->person($organization, 'Required');
        $standby = $this->person($organization, 'Standby');
        $type->resources()->attach($required, ['requirement_mode' => 'required', 'is_required' => true]);
        $group = $this->group($organization, [$required, $standby]);
        $endpoint = route('appointment-types.staffing.store', $type);
        $this->post($endpoint, ['group_uuid' => $group->uuid, 'minimum_staff' => 2, 'desired_staff' => 1])->assertSessionHasErrors('desired_staff');
        $this->post($endpoint, ['group_uuid' => $group->uuid, 'minimum_staff' => 0, 'desired_staff' => 1, 'initial_resources' => [$standby->uuid]])->assertSessionHasErrors('initial_resources');
        $this->post($endpoint, ['group_uuid' => $group->uuid, 'minimum_staff' => 0, 'desired_staff' => 1, 'initial_resources' => [$required->uuid]])->assertSessionHasErrors('initial_resources');
        $required->organizations()->updateExistingPivot($organization->getKey(), ['is_required_by_default' => false]);
        $type->resources()->updateExistingPivot($required->getKey(), ['requirement_mode' => 'inherit', 'is_required' => false]);
        $this->post($endpoint, ['group_uuid' => $group->uuid, 'minimum_staff' => 0, 'desired_staff' => 1, 'initial_resources' => [$required->uuid]])->assertSessionHasErrors('initial_resources');
        $this->assertSame(0, AppointmentTypeStaffingGroup::count());
    }

    public function test_complete_legacy_replacement_groups_can_opt_in_without_rewriting_assignments(): void
    {
        $organization = $this->ownerContext();
        $type = $this->type($organization);
        $first = $this->person($organization, 'One');
        $second = $this->person($organization, 'Two');
        foreach ([$first, $second] as $resource) {
            $type->resources()->attach($resource, ['requirement_mode' => 'replacement', 'is_required' => true, 'replacement_group' => 'Help']);
        }
        $group = $this->group($organization, [$first, $second]);
        $payload = ['group_uuid' => $group->uuid, 'minimum_staff' => 1, 'desired_staff' => 1];
        $this->post(route('appointment-types.staffing.store', $type), $payload + ['initial_resources' => [$first->uuid]])->assertSessionHasErrors('initial_resources');
        $this->post(route('appointment-types.staffing.store', $type), $payload + ['initial_resources' => [$first->uuid, $second->uuid]])->assertSessionHasNoErrors();
        $rule = AppointmentTypeStaffingGroup::sole();
        $this->assertSame('Help', $rule->legacy_replacement_group);
        $this->assertSame(['replacement', 'replacement'], $type->resources()->get()->pluck('pivot.requirement_mode')->all());
    }

    public function test_a_person_cannot_fill_two_initial_groups_using_resource_aliases(): void
    {
        $organization = $this->ownerContext();
        $type = $this->type($organization);
        $first = $this->person($organization, 'One');
        $alias = Resource::create(['organization_id' => $organization->getKey(), 'person_id' => $first->person_id, 'type' => 'person', 'name' => 'Alias', 'is_active' => true]);
        foreach ([$first, $alias] as $resource) {
            $type->resources()->attach($resource, ['requirement_mode' => 'optional', 'is_required' => false]);
        }
        $group = $this->group($organization, [$first], 'Help');
        $secondGroup = $this->group($organization, [$alias], 'Camera');
        $endpoint = route('appointment-types.staffing.store', $type);
        $this->post($endpoint, ['group_uuid' => $group->uuid, 'minimum_staff' => 0, 'desired_staff' => 1, 'initial_resources' => [$first->uuid]])->assertSessionHasNoErrors();
        $this->post($endpoint, ['group_uuid' => $secondGroup->uuid, 'minimum_staff' => 0, 'desired_staff' => 1, 'initial_resources' => [$alias->uuid]])->assertSessionHasErrors('initial_resources');
    }

    public function test_roster_and_type_edits_do_not_silently_break_initial_configuration(): void
    {
        $organization = $this->ownerContext();
        $type = $this->type($organization);
        $helper = $this->person($organization, 'Helper');
        $type->resources()->attach($helper, ['requirement_mode' => 'optional', 'is_required' => false]);
        $group = $this->group($organization, [$helper]);
        $this->post(route('appointment-types.staffing.store', $type), ['group_uuid' => $group->uuid, 'minimum_staff' => 0, 'desired_staff' => 1, 'initial_resources' => [$helper->uuid]])->assertSessionHasNoErrors();
        $rule = AppointmentTypeStaffingGroup::sole();
        $this->put(route('resource-groups.update', $group), $this->groupPayload())->assertSessionHasErrors('members');
        $this->assertSame(1, $group->members()->count());
        $this->put(route('appointment-types.update', $type), $this->typePayload())->assertSessionHasErrors('resource_uuids');
        $this->assertSame(1, $type->resources()->count());
        $this->delete(route('appointment-types.staffing.destroy', [$type, $rule]))->assertSessionHasNoErrors();
        $this->assertSame(1, $group->members()->count());
        $this->assertSame(1, $type->resources()->count());
        $this->put(route('resource-groups.update', $group), $this->groupPayload())->assertSessionHasNoErrors();
        $this->assertSame(0, $group->members()->count());
    }

    public function test_type_duplication_copies_configuration_without_copying_requests(): void
    {
        $organization = $this->ownerContext();
        $type = $this->type($organization);
        $helper = $this->person($organization, 'Helper');
        $type->resources()->attach($helper, ['requirement_mode' => 'optional', 'is_required' => false]);
        $group = $this->group($organization, [$helper]);
        $rule = AppointmentTypeStaffingGroup::create(['appointment_type_id' => $type->getKey(), 'resource_group_id' => $group->getKey(), 'minimum_staff' => 1, 'desired_staff' => 2]);
        $rule->initialResources()->attach($helper);
        $this->post(route('appointment-types.duplicate', $type))->assertSessionHasNoErrors()->assertSessionHas('success');
        $copy = $organization->appointmentTypes()->where('slug', 'session-copy')->sole();
        $copyRule = AppointmentTypeStaffingGroup::where('appointment_type_id', $copy->getKey())->sole();
        $this->assertNotSame($rule->uuid, $copyRule->uuid);
        $this->assertSame($group->getKey(), $copyRule->resource_group_id);
        $this->assertSame(1, $copyRule->minimum_staff);
        $this->assertSame(2, $copyRule->desired_staff);
        $this->assertSame($helper->getKey(), $copyRule->initialResources()->sole()->getKey());
        $this->assertFalse($copy->is_active);
        $this->assertSame(0, StaffingRequest::count());
    }

    public function test_conditional_question_cannot_take_a_staffing_initial_candidate(): void
    {
        $organization = $this->ownerContext();
        $type = $this->type($organization);
        $helper = $this->person($organization, 'Helper');
        $type->resources()->attach($helper, ['requirement_mode' => 'optional', 'is_required' => false]);
        $group = $this->group($organization, [$helper]);
        $rule = AppointmentTypeStaffingGroup::create(['appointment_type_id' => $type->getKey(), 'resource_group_id' => $group->getKey(), 'minimum_staff' => 0, 'desired_staff' => 1]);
        $rule->initialResources()->attach($helper);
        $question = $type->questions()->create(['type' => 'radio', 'label' => 'More help?', 'is_required' => true, 'is_active' => true, 'position' => 1]);
        $no = $question->options()->create(['label' => 'No', 'value' => 'no', 'position' => 0, 'is_active' => true]);
        $yes = $question->options()->create(['label' => 'Yes', 'value' => 'yes', 'position' => 1, 'is_active' => true]);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('on-demand staffing');
        app(\App\Domain\Resources\ConditionalResourceRequirementService::class)->sync($type, $question, [
            'resource_requirement_enabled' => true, 'resource_requirement_trigger_option_index' => 1,
            'resource_unavailable_default_option_index' => 0, 'resource_requirement_fulfillment_mode' => 'all',
            'resource_requirement_group_name' => 'Help question', 'resource_requirement_resource_uuids' => [$helper->uuid],
        ], [0 => $no, 1 => $yes]);
    }

    public function test_staffing_history_prevents_resource_deletion_but_organization_deletion_cleans_its_own_requests(): void
    {
        $organization = $this->ownerContext();
        $helper = $this->person($organization, 'Helper');
        $invitation = $this->historicalInvitation($organization, $helper);
        $this->delete(route('resources.destroy', $helper))->assertSessionHasErrors('resource');
        $this->assertTrue($helper->fresh()->exists);
        app(\App\Domain\Organizations\OrganizationDeletionService::class)->delete($organization);
        $this->assertNull($invitation->fresh());
        $this->assertNull($helper->fresh());
    }

    public function test_organization_deletion_preserves_another_organizations_staffing_history(): void
    {
        $ownerOrganization = $this->ownerContext();
        $helper = $this->person($ownerOrganization, 'Shared helper');
        $recipient = Organization::factory()->create();
        $helper->organizations()->attach($recipient);
        $invitation = $this->historicalInvitation($recipient, $helper);
        try {
            app(\App\Domain\Organizations\OrganizationDeletionService::class)->delete($ownerOrganization);
            $this->fail('Deleted an organization whose resource has another organization’s staffing history.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertStringContainsString('staffing history', $exception->getMessage());
        }
        $this->assertNotNull($ownerOrganization->fresh());
        $this->assertNotNull($invitation->fresh());
    }

    private function historicalInvitation(Organization $organization, Resource $resource): StaffingInvitation
    {
        $type = $this->type($organization);
        $start = now('UTC')->addWeek();
        $appointment = $type->appointments()->create([
            'organization_id' => $organization->getKey(), 'starts_at_utc' => $start, 'ends_at_utc' => $start->copy()->addHour(),
            'blocked_starts_at_utc' => $start, 'blocked_ends_at_utc' => $start->copy()->addHour(),
            'scheduling_timezone' => 'UTC', 'duration_value' => 60, 'capacity' => 1, 'status' => 'scheduled',
        ]);
        $group = $this->group($organization, [$resource]);
        $request = StaffingRequest::create([
            'organization_id' => $organization->getKey(), 'appointment_id' => $appointment->getKey(), 'resource_group_id' => $group->getKey(),
            'group_name' => 'Help', 'minimum_staff' => 0, 'desired_staff' => 1, 'escalation_mode' => 'manual',
            'response_timeout_minutes' => 120, 'cutoff_minutes' => 60, 'max_invitations' => 20,
            'starts_at_utc' => $appointment->starts_at_utc, 'ends_at_utc' => $appointment->ends_at_utc, 'status' => 'action_required',
        ]);
        return $request->invitations()->create(['resource_id' => $resource->getKey(), 'person_id' => $resource->person_id, 'status' => 'declined', 'origin' => 'on_demand']);
    }

    private function ownerContext(): Organization
    {
        $owner = User::factory()->create();
        $organization = Organization::factory()->create(['currency' => 'CAD']);
        OrganizationMembership::create(['organization_id' => $organization->getKey(), 'person_id' => $owner->person_id, 'role' => MembershipRole::Owner, 'status' => MembershipStatus::Active]);
        $this->actingAs($owner)->withSession(['active_organization_uuid' => $organization->uuid]);
        return $organization;
    }

    private function type(Organization $organization): AppointmentType
    {
        return $organization->appointmentTypes()->create($this->typePayload() + ['slug' => 'session', 'capacity' => 1]);
    }

    private function typePayload(): array
    {
        return ['name' => 'Session', 'visibility' => 'public', 'attendance_mode' => 'single', 'duration_mode' => 'fixed', 'duration_unit' => 'minute', 'duration_value' => 60, 'buffer_before_minutes' => 0, 'buffer_after_minutes' => 0, 'pricing_mode' => 'free', 'email_verification_mode' => 'none', 'is_active' => true];
    }

    private function group(Organization $organization, array $resources = [], string $name = 'Help'): ResourceGroup
    {
        $group = ResourceGroup::create(['organization_id' => $organization->getKey(), ...$this->groupPayload(), 'name' => $name]);
        $group->members()->attach(array_map(fn (Resource $resource) => $resource->getKey(), $resources));
        return $group;
    }

    private function groupPayload(): array
    {
        return ['name' => 'Help', 'is_active' => true, 'escalation_mode' => 'manual', 'response_timeout_minutes' => 120, 'cutoff_minutes' => 60, 'max_invitations' => 20];
    }

    private function person(Organization $organization, string $name): Resource
    {
        $user = User::factory()->create();
        return Resource::create(['organization_id' => $organization->getKey(), 'person_id' => $user->person_id, 'type' => 'person', 'name' => $name, 'is_active' => true]);
    }
}
