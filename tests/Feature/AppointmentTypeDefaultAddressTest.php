<?php

namespace Tests\Feature;

use App\Enums\MembershipRole;
use App\Enums\MembershipStatus;
use App\Models\AppointmentType;
use App\Models\Organization;
use App\Models\OrganizationAddress;
use App\Models\OrganizationMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AppointmentTypeDefaultAddressTest extends TestCase
{
    use RefreshDatabase;

    public function test_offline_type_can_select_change_and_remove_an_organization_address(): void
    {
        $organization = $this->ownerContext();
        $first = $this->address($organization, 'Main studio');
        $second = $this->address($organization, 'Second studio');
        $other = $this->address(Organization::factory()->create(), 'Foreign office');

        $this->get(route('appointment-types.create'))->assertOk()
            ->assertSee('Default address (optional)')
            ->assertSee('No default address')
            ->assertSee('Main studio')
            ->assertSee('Second studio')
            ->assertDontSee('Foreign office');

        $this->post(route('appointment-types.store'), [
            ...$this->payload(), 'default_address_uuid' => $first->uuid,
        ])->assertRedirect(route('appointment-types.index'));

        $type = $organization->appointmentTypes()->sole();
        $this->assertSame($first->getKey(), $type->default_address_id);
        $this->assertSame($first->uuid, $type->defaultAddress->uuid);
        $this->assertArrayNotHasKey('default_address_id', $type->toArray());

        $edit = $this->get(route('appointment-types.edit', $type))->assertOk();
        $edit->assertSee('id="default-address-field"', false)
            ->assertSee('value="'.$first->uuid.'" selected', false)
            ->assertSee("setSectionState(document.getElementById('default-address-field'), !onlineAppointment)", false)
            ->assertDontSee($other->uuid);

        $this->put(route('appointment-types.update', $type), [
            ...$this->payload(), 'default_address_uuid' => $second->uuid,
        ])->assertRedirect(route('appointment-types.index'));
        $this->assertSame($second->getKey(), $type->fresh()->default_address_id);

        // Legacy forms may omit the new field without clearing a saved default.
        $this->put(route('appointment-types.update', $type), $this->payload())
            ->assertRedirect(route('appointment-types.index'));
        $this->assertSame($second->getKey(), $type->fresh()->default_address_id);

        $this->put(route('appointment-types.update', $type), [
            ...$this->payload(), 'default_address_uuid' => '',
        ])->assertRedirect(route('appointment-types.index'));
        $this->assertNull($type->fresh()->default_address_id);
    }

    public function test_no_default_is_required_even_without_any_organization_addresses(): void
    {
        $organization = $this->ownerContext();
        $this->get(route('appointment-types.create'))->assertOk()
            ->assertSee('No organization addresses have been added yet.');
        $this->post(route('appointment-types.store'), $this->payload())
            ->assertRedirect(route('appointment-types.index'));
        $type = $organization->appointmentTypes()->sole();
        $this->assertNull($type->default_address_id);
        $this->get(route('appointment-types.edit', $type))->assertOk()
            ->assertSee('No default address');
    }

    public function test_online_type_hides_the_selector_and_clears_or_ignores_submitted_addresses(): void
    {
        $organization = $this->ownerContext();
        $address = $this->address($organization, 'Studio');
        $this->post(route('appointment-types.store'), [
            ...$this->payload(), 'default_address_uuid' => $address->uuid,
        ])->assertRedirect(route('appointment-types.index'));
        $type = $organization->appointmentTypes()->sole();

        $this->put(route('appointment-types.update', $type), [
            ...$this->payload(), 'is_online' => '1', 'meeting_provider' => 'jitsi',
            'default_address_uuid' => $address->uuid,
        ])->assertRedirect(route('appointment-types.index'));
        $type->refresh();
        $this->assertTrue($type->is_online);
        $this->assertNull($type->default_address_id);
        $this->get(route('appointment-types.edit', $type))->assertOk()
            ->assertSee('id="default-address-field" style="display:none;', false)
            ->assertSee('name="default_address_uuid" disabled', false);

        $this->put(route('appointment-types.update', $type), $this->payload())
            ->assertRedirect(route('appointment-types.index'));
        $this->assertFalse($type->fresh()->is_online);
        $this->assertNull($type->fresh()->default_address_id);

        $this->post(route('appointment-types.store'), [
            ...$this->payload(), 'name' => 'Online session',
            'is_online' => '1', 'meeting_provider' => 'jitsi',
            'default_address_uuid' => $address->uuid,
        ])->assertRedirect(route('appointment-types.index'));
        $online = $organization->appointmentTypes()->where('name', 'Online session')->sole();
        $this->assertNull($online->default_address_id);
    }

    public function test_foreign_missing_and_malformed_address_ids_cannot_be_saved(): void
    {
        $organization = $this->ownerContext();
        $foreign = $this->address(Organization::factory()->create(), 'Foreign studio');
        $local = $this->address($organization, 'Local studio');
        $this->post(route('appointment-types.store'), [
            ...$this->payload(), 'default_address_uuid' => $local->uuid,
        ])->assertRedirect(route('appointment-types.index'));
        $type = $organization->appointmentTypes()->sole();
        foreach ([$foreign->uuid, (string) Str::uuid(), 'invalid-id'] as $invalid) {
            $this->post(route('appointment-types.store'), [
                ...$this->payload(), 'name' => 'Rejected', 'default_address_uuid' => $invalid,
            ])->assertSessionHasErrors('default_address_uuid');
            $this->put(route('appointment-types.update', $type), [
                ...$this->payload(), 'default_address_uuid' => $invalid,
            ])->assertSessionHasErrors('default_address_uuid');
            $this->assertSame($local->getKey(), $type->fresh()->default_address_id);
        }
        $this->assertSame(1, $organization->appointmentTypes()->count());
    }

    public function test_duplication_preserves_the_reference_and_deleting_address_clears_both_defaults(): void
    {
        $organization = $this->ownerContext();
        $address = $this->address($organization, 'Studio');
        $this->post(route('appointment-types.store'), [
            ...$this->payload(), 'default_address_uuid' => $address->uuid,
        ])->assertRedirect(route('appointment-types.index'));
        $type = $organization->appointmentTypes()->sole();

        $this->post(route('appointment-types.duplicate', $type))->assertSessionHas('success');
        $copy = $organization->appointmentTypes()->where('slug', 'session-copy')->sole();
        $this->assertSame($address->getKey(), $copy->default_address_id);
        $this->assertFalse($copy->is_active);
        $this->assertSame(1, $organization->addresses()->count());

        $this->delete(route('organizations.addresses.destroy', [$organization, $address]))
            ->assertRedirect(route('organizations.addresses.index', $organization));
        $this->assertNull($type->fresh()->default_address_id);
        $this->assertNull($copy->fresh()->default_address_id);
        $this->assertSame(2, $organization->appointmentTypes()->count());
    }

    private function ownerContext(): Organization
    {
        $user = User::factory()->create();
        $organization = Organization::factory()->create(['currency' => 'CAD']);
        OrganizationMembership::create([
            'organization_id' => $organization->getKey(),
            'person_id' => $user->person_id,
            'role' => MembershipRole::Owner,
            'status' => MembershipStatus::Active,
        ]);
        $this->actingAs($user)->withSession(['active_organization_uuid' => $organization->uuid]);

        return $organization;
    }

    private function address(Organization $organization, string $label): OrganizationAddress
    {
        return $organization->addresses()->create([
            'label' => $label,
            'formatted_address' => '123 Main Street, Ottawa, ON, Canada',
            'google_place_id' => (string) Str::uuid(),
            'verified_at' => now(),
        ]);
    }

    private function payload(): array
    {
        return [
            'name' => 'Session', 'visibility' => 'public', 'attendance_mode' => 'single',
            'duration_mode' => 'fixed', 'duration_unit' => 'minute', 'duration_value' => 60,
            'buffer_before_minutes' => 0, 'buffer_after_minutes' => 0,
            'pricing_mode' => 'free', 'is_online' => '0', 'is_active' => '1',
        ];
    }
}
