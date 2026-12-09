<?php

namespace Tests\Feature;

use App\Enums\MembershipRole;
use App\Enums\MembershipStatus;
use App\Models\Organization;
use App\Models\OrganizationConferenceSetting;
use App\Models\OrganizationMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class OrganizationAddressTest extends TestCase
{
    use RefreshDatabase;

    private const CONFIRMED = '123 Main Street, Ottawa, ON K1A 0A1, Canada';

    protected function setUp(): void
    {
        parent::setUp();
        config(['questionnaire.google.api_key' => 'test-key']);
        Http::preventStrayRequests();
    }

    public function test_organization_can_have_zero_or_multiple_verified_addresses_and_manage_them(): void
    {
        [$user, $organization] = $this->organization();
        $this->actingAs($user);

        $this->get(route('organizations.index'))->assertOk()
            ->assertSee(route('organizations.addresses.index', $organization));
        $this->get(route('organizations.addresses.index', $organization))->assertOk()
            ->assertSee('No addresses saved');
        $this->fakeValidation();
        $token = (string) Str::uuid();
        $response = $this->post(route('organizations.addresses.verify', $organization), [
            'label' => 'Studio',
            'street_address' => '123 main st ottawa',
            'session_token' => $token,
            'formatted_address' => 'client forged address',
            'google_place_id' => 'client forged place',
        ])->assertOk()->assertSee(self::CONFIRMED);
        $this->assertCount(0, $organization->addresses);
        $confirmation = $response->viewData('pending')['token'];
        Http::assertSent(fn ($request) => $request['sessionToken'] === $token
            && $request['address']['addressLines'] === ['123 main st ottawa']);
        $this->post(route('organizations.addresses.confirm', $organization), [
            'confirmation_token' => $confirmation,
            'formatted_address' => 'forged',
        ])->assertRedirect(route('organizations.addresses.index', $organization));

        $address = $organization->addresses()->sole();
        $this->assertSame('Studio', $address->label);
        $this->assertSame(self::CONFIRMED, $address->formatted_address);
        $this->assertSame('place-test', $address->google_place_id);
        $this->assertNotNull($address->verified_at);
        $this->post(route('organizations.addresses.confirm', $organization), [
            'confirmation_token' => $confirmation,
        ])->assertSessionHasErrors('street_address');
        $this->assertSame(1, $organization->addresses()->count());

        $this->confirmAddress($organization, 'Second office');
        $this->assertSame(2, $organization->addresses()->count());
        $this->get(route('organizations.addresses.index', $organization))->assertSee('Second office')->assertSee('Studio');
        $this->get(route('organizations.addresses.edit', [$organization, $address]))->assertOk()->assertSee('Studio');
        $this->confirmAddress($organization, 'Updated studio', $address->uuid);
        $this->assertSame('Updated studio', $address->fresh()->label);
        $this->assertSame(2, $organization->addresses()->count());

        $this->delete(route('organizations.addresses.destroy', [$organization, $address]))
            ->assertRedirect(route('organizations.addresses.index', $organization));
        $this->assertSame(1, $organization->addresses()->count());
        $organization->delete();
        $this->assertDatabaseCount('organization_addresses', 0);
    }

    public function test_incomplete_unconfirmed_and_postal_box_addresses_are_rejected(): void
    {
        [$user, $organization] = $this->organization();
        $this->actingAs($user);
        $this->fakeValidation(['addressComplete' => false, 'validationGranularity' => 'ROUTE']);
        $this->from(route('organizations.addresses.index', $organization))
            ->post(route('organizations.addresses.verify', $organization), [
                'label' => 'Studio', 'street_address' => 'Main Street',
            ])->assertSessionHasErrors('street_address');
        $this->assertSame(0, $organization->addresses()->count());
    }

    public function test_postal_boxes_are_rejected_even_when_complete(): void
    {
        [$user, $organization] = $this->organization();
        $this->actingAs($user);
        $this->fakeValidation([], ['poBox' => true]);
        $this->post(route('organizations.addresses.verify', $organization), [
            'label' => 'Postal box', 'street_address' => 'PO BOX 123',
        ])->assertSessionHasErrors('street_address');
        $this->assertSame(0, $organization->addresses()->count());
    }

    public function test_unconfirmed_address_is_rejected(): void
    {
        [$user, $organization] = $this->organization();
        $this->actingAs($user);
        $this->fakeValidation(['hasUnconfirmedComponents' => true]);
        $this->post(route('organizations.addresses.verify', $organization), [
            'label' => 'Studio', 'street_address' => '123 main',
        ])->assertSessionHasErrors('street_address');
        $this->assertSame(0, $organization->addresses()->count());
    }

    public function test_api_failure_and_missing_key_never_save_unverified_addresses(): void
    {
        [$user, $organization] = $this->organization();
        $this->actingAs($user);
        Http::fake(['https://addressvalidation.googleapis.com/*' => Http::response([], 503)]);
        $this->post(route('organizations.addresses.verify', $organization), [
            'label' => 'Studio', 'street_address' => '123 Main',
        ])->assertSessionHasErrors('street_address');
        config(['questionnaire.google.api_key' => null]);
        $this->post(route('organizations.addresses.verify', $organization), [
            'label' => 'Studio', 'street_address' => '123 Main',
        ])->assertSessionHasErrors('street_address');
        $this->assertSame(0, $organization->addresses()->count());
    }

    public function test_autocomplete_uses_organization_key_and_returns_only_suggestions(): void
    {
        [$user, $organization] = $this->organization(MembershipRole::Administrator);
        OrganizationConferenceSetting::create([
            'organization_id' => $organization->getKey(), 'google_maps_api_key' => 'organization-key',
        ]);
        Http::fake(['https://places.googleapis.com/*' => Http::response([
            'suggestions' => [
                ['placePrediction' => ['text' => ['text' => self::CONFIRMED], 'placeId' => 'not-returned']],
                ['queryPrediction' => ['text' => ['text' => 'not-an-address']]],
            ],
        ])]);
        $token = (string) Str::uuid();
        $this->actingAs($user)->postJson(route('organizations.addresses.autocomplete', $organization), [
            'input' => '123 main', 'session_token' => $token,
        ])->assertOk()->assertExactJson(['suggestions' => [self::CONFIRMED]]);
        Http::assertSent(fn ($request) => $request->hasHeader('X-Goog-Api-Key', 'organization-key')
            && $request['sessionToken'] === $token);
    }

    public function test_autocomplete_and_verification_have_independent_rate_limits(): void
    {
        [$user, $organization] = $this->organization();
        $this->actingAs($user);
        $this->fakeValidation();
        Http::fake(['https://places.googleapis.com/*' => Http::response(['suggestions' => []])]);
        $autocomplete = route('organizations.addresses.autocomplete', $organization);
        $verify = route('organizations.addresses.verify', $organization);
        $search = ['input' => '123 Main', 'session_token' => (string) Str::uuid()];
        $address = ['label' => 'Studio', 'street_address' => '123 Main'];

        // A full minute's autocomplete allowance must not consume verification attempts.
        for ($i = 0; $i < 60; $i++) {
            $this->postJson($autocomplete, $search)->assertOk();
        }
        $this->postJson($autocomplete, $search)->assertStatus(429);

        for ($i = 0; $i < 20; $i++) {
            $this->post($verify, $address)->assertOk();
        }
        $this->post($verify, $address)->assertStatus(429);

        $this->travel(61)->seconds();
        $this->postJson($autocomplete, $search)->assertOk();
        $this->post($verify, $address)->assertOk();
    }

    public function test_cross_organization_access_and_employee_permissions_are_enforced(): void
    {
        [$owner, $organization] = $this->organization();
        [$other, $foreign] = $this->organization();
        [$employee, $employeeOrg] = $this->organization(MembershipRole::Employee);
        $this->fakeValidation();
        $this->actingAs($other);
        $this->confirmAddress($foreign, 'Foreign studio');
        $foreignAddress = $foreign->addresses()->sole();

        $this->actingAs($owner);
        $this->get(route('organizations.addresses.index', $foreign))->assertForbidden();
        $this->postJson(route('organizations.addresses.autocomplete', $foreign), [
            'input' => '123 main', 'session_token' => (string) Str::uuid(),
        ])->assertForbidden();
        $this->get(route('organizations.addresses.edit', [$organization, $foreignAddress]))->assertNotFound();
        $this->delete(route('organizations.addresses.destroy', [$organization, $foreignAddress]))->assertNotFound();
        $this->post(route('organizations.addresses.verify', $organization), [
            'address_uuid' => $foreignAddress->uuid,
            'label' => 'Forged edit', 'street_address' => '123 main',
        ])->assertNotFound();
        $this->actingAs($employee)->get(route('organizations.addresses.index', $employeeOrg))->assertForbidden();
        $this->assertSame('Foreign studio', $foreignAddress->fresh()->label);
    }

    public function test_confirmation_expires_and_cannot_be_used_in_another_organization(): void
    {
        [$user, $organization] = $this->organization();
        $other = Organization::factory()->create();
        OrganizationMembership::create([
            'organization_id' => $other->getKey(), 'person_id' => $user->person_id,
            'role' => MembershipRole::Owner, 'status' => MembershipStatus::Active,
        ]);
        $this->actingAs($user);
        $this->fakeValidation();
        $response = $this->post(route('organizations.addresses.verify', $organization), [
            'label' => 'Studio', 'street_address' => '123 Main',
        ])->assertOk();
        $token = $response->viewData('pending')['token'];
        $this->post(route('organizations.addresses.confirm', $other), ['confirmation_token' => $token])
            ->assertSessionHasErrors('street_address');
        $this->travel(11)->minutes();
        $this->post(route('organizations.addresses.confirm', $organization), ['confirmation_token' => $token])
            ->assertSessionHasErrors('street_address');
        $this->assertDatabaseCount('organization_addresses', 0);
    }

    private function fakeValidation(array $verdict = [], array $metadata = []): void
    {
        Http::fake(['https://addressvalidation.googleapis.com/*' => Http::response([
            'result' => [
                'verdict' => array_replace([
                    'addressComplete' => true, 'validationGranularity' => 'PREMISE',
                ], $verdict),
                'address' => ['formattedAddress' => self::CONFIRMED],
                'geocode' => ['placeId' => 'place-test'],
                'metadata' => $metadata,
            ],
        ])]);
    }

    private function confirmAddress(Organization $organization, string $label, ?string $addressUuid = null): void
    {
        $response = $this->post(route('organizations.addresses.verify', $organization), [
            'address_uuid' => $addressUuid,
            'label' => $label, 'street_address' => '123 main',
        ])->assertOk();
        $this->post(route('organizations.addresses.confirm', $organization), [
            'confirmation_token' => $response->viewData('pending')['token'],
        ])->assertRedirect(route('organizations.addresses.index', $organization));
    }

    private function organization(MembershipRole $role = MembershipRole::Owner): array
    {
        $user = User::factory()->create();
        $organization = Organization::factory()->create();
        OrganizationMembership::create([
            'organization_id' => $organization->getKey(), 'person_id' => $user->person_id,
            'role' => $role, 'status' => MembershipStatus::Active,
        ]);

        return [$user, $organization];
    }
}
