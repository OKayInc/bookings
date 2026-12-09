<?php

namespace App\Http\Controllers;

use App\Domain\Configuration\ConfigurationCache;
use App\Domain\Organizations\OrganizationAddressAutocomplete;
use App\Domain\Questionnaires\AddressValidationService;
use App\Models\Organization;
use App\Models\OrganizationAddress;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use RuntimeException;

class OrganizationAddressController extends Controller
{
    private const CONFIRMATION = 'organization_address_confirmation';

    public function index(Organization $organization): View
    {
        $this->authorize('update', $organization);

        return view('organizations.addresses.index', [
            'organization' => $organization,
            'addresses' => $organization->addresses()->get(),
        ]);
    }

    public function edit(Organization $organization, string $address): View
    {
        $this->authorize('update', $organization);

        return view('organizations.addresses.edit', [
            'organization' => $organization,
            'address' => $this->address($organization, $address),
        ]);
    }

    public function autocomplete(Request $request, Organization $organization, OrganizationAddressAutocomplete $autocomplete): JsonResponse
    {
        $this->authorize('update', $organization);
        $data = $request->validate([
            'input' => ['required', 'string', 'min:4', 'max:280'],
            'session_token' => ['required', 'uuid'],
        ]);

        try {
            $suggestions = $autocomplete->suggest($organization, $data['input'], $data['session_token']);
        } catch (ConnectionException|RuntimeException $e) {
            return response()->json(['message' => 'Address suggestions are unavailable. Enter the complete address manually.'], 503);
        }

        return response()->json(['suggestions' => $suggestions])->header('Cache-Control', 'no-store');
    }

    public function verify(Request $request, Organization $organization, AddressValidationService $validation): View
    {
        $this->authorize('update', $organization);
        $request->session()->forget(self::CONFIRMATION);
        $data = $request->validate([
            'address_uuid' => ['nullable', 'uuid'],
            'label' => ['required', 'string', 'max:120'],
            'street_address' => ['required', 'string', 'max:280'],
            'session_token' => ['nullable', 'uuid'],
        ]);
        $address = isset($data['address_uuid']) ? $this->address($organization, $data['address_uuid']) : null;

        try {
            $verified = $validation->validate($data['street_address'], null, $organization, $data['session_token'] ?? null);
        } catch (ConnectionException|RuntimeException $e) {
            throw ValidationException::withMessages([
                'street_address' => $e instanceof ConnectionException
                    ? 'The address validation service is temporarily unavailable. Please try again.'
                    : $e->getMessage(),
            ]);
        }

        $verdict = $verified['verdict'];
        if (! ($verdict['addressComplete'] ?? false)
            || ! in_array($verdict['validationGranularity'] ?? null, ['PREMISE', 'SUB_PREMISE'], true)
            || in_array($verdict['possibleNextAction'] ?? null, ['FIX', 'CONFIRM_ADD_SUBPREMISES'], true)
            || $verified['is_po_box']) {
            throw ValidationException::withMessages([
                'street_address' => 'Enter a complete physical building address, including the unit number if applicable. Postal boxes and incomplete addresses cannot be saved.',
            ]);
        }

        $pending = [
            'token' => (string) Str::uuid(),
            'user' => $request->user()->uuid,
            'organization' => $organization->uuid,
            'address_uuid' => $address?->uuid,
            'label' => $data['label'],
            'formatted_address' => $verified['formatted_address'],
            'google_place_id' => $verified['place_id'],
            'expires_at' => now()->addMinutes(10)->timestamp,
            'verified_at' => now()->toISOString(),
        ];
        $request->session()->put(self::CONFIRMATION, $pending);
        $request->session()->flashInput([
            'label' => $data['label'],
            'street_address' => $data['street_address'],
        ]);

        return view('organizations.addresses.confirm', [
            'organization' => $organization,
            'address' => $address,
            'pending' => $pending,
            'original' => $data['street_address'],
        ]);
    }

    public function confirm(Request $request, Organization $organization): RedirectResponse
    {
        $this->authorize('update', $organization);
        $data = $request->validate(['confirmation_token' => ['required', 'uuid']]);
        $pending = $request->session()->get(self::CONFIRMATION);

        if (! is_array($pending)
            || ! hash_equals($pending['token'], $data['confirmation_token'])
            || $pending['user'] !== $request->user()->uuid
            || $pending['organization'] !== $organization->uuid
            || $pending['expires_at'] <= now()->timestamp) {
            return redirect()->route('organizations.addresses.index', $organization)
                ->withErrors(['street_address' => 'Address confirmation expired or is invalid. Verify the address again.']);
        }

        $request->session()->forget(self::CONFIRMATION);
        $attributes = [
            'label' => $pending['label'],
            'formatted_address' => $pending['formatted_address'],
            'google_place_id' => $pending['google_place_id'],
            'verified_at' => $pending['verified_at'],
        ];

        if ($pending['address_uuid']) {
            $this->address($organization, $pending['address_uuid'])->update($attributes);
        } else {
            $organization->addresses()->create($attributes);
        }

        return redirect()->route('organizations.addresses.index', $organization)
            ->with('success', 'Verified address saved.');
    }

    public function destroy(Organization $organization, string $address): RedirectResponse
    {
        $this->authorize('update', $organization);
        $this->address($organization, $address)->delete();
        app(ConfigurationCache::class)->invalidateAfterCommit($organization->getKey());

        return redirect()->route('organizations.addresses.index', $organization)
            ->with('success', 'Address removed.');
    }

    private function address(Organization $organization, string $uuid): OrganizationAddress
    {
        return $organization->addresses()->whereUuid($uuid)->firstOrFail();
    }
}
