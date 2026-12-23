<?php

namespace Tests\Feature;

use App\Enums\MembershipRole;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AppointmentTypeIndexSearchTest extends TestCase
{
    use RefreshDatabase;

    public function test_name_sort_search_filters_and_organization_isolation(): void
    {
        $user = User::factory()->create();
        $org = Organization::factory()->create();
        $org->memberships()->create(['person_id' => $user->person_id, 'role' => MembershipRole::Manager, 'status' => 'active']);
        $this->actingAs($user)->withSession(['active_organization_uuid' => $org->uuid]);
        $z = $org->appointmentTypes()->create(['name' => 'Zulu', 'slug' => 'zulu', 'is_active' => false, 'visibility' => 'public']);
        $a = $org->appointmentTypes()->create(['name' => 'Alpha 100%', 'slug' => 'alpha', 'description' => 'Portrait session', 'is_active' => true, 'visibility' => 'public']);
        Organization::factory()->create()->appointmentTypes()->create(['name' => 'Private outsider', 'slug' => 'outsider']);
        $this->get(route('appointment-types.index'))->assertOk()
            ->assertViewHas('appointmentTypes', fn ($types) => $types->pluck('uuid')->all() === [$a->uuid, $z->uuid])
            ->assertDontSee('Private outsider');
        $this->get(route('appointment-types.index', ['sort' => 'name', 'direction' => 'desc']))->assertOk()
            ->assertViewHas('appointmentTypes', fn ($types) => $types->pluck('uuid')->all() === [$z->uuid, $a->uuid]);
        foreach (['%', 'Portrait', 'alpha'] as $q) {
            $this->get(route('appointment-types.index', ['q' => $q, 'status' => 'active', 'visibility' => 'public', 'contract' => 'none']))->assertOk()
                ->assertViewHas('appointmentTypes', fn ($types) => $types->pluck('uuid')->all() === [$a->uuid]);
        }
        $this->get(route('appointment-types.index', ['q' => 'Portrait', 'status' => 'inactive']))->assertOk()
            ->assertViewHas('appointmentTypes', fn ($types) => $types->isEmpty());
        foreach (['access', 'duration', 'price', 'attendance', 'resources', 'contract', 'status'] as $sort) {
            foreach (['asc', 'desc'] as $direction) {
                $this->get(route('appointment-types.index', compact('sort', 'direction')))->assertOk();
            }
        }
        foreach ([['sort' => 'invalid'], ['direction' => 'invalid'], ['q' => ['invalid']], ['status' => 'invalid'], ['visibility' => 'invalid'], ['attendance' => 'invalid'], ['contract' => 'invalid']] as $query) {
            $this->getJson(route('appointment-types.index', $query))->assertUnprocessable();
        }
    }
}
