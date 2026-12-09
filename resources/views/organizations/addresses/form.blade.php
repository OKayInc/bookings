<form method="post" action="{{ route('organizations.addresses.verify', $organization) }}"
    data-organization-address-form data-autocomplete-url="{{ route('organizations.addresses.autocomplete', $organization) }}">
    @csrf
    @if($address)
        <input type="hidden" name="address_uuid" value="{{ $address->uuid }}">
    @endif
    <input type="hidden" name="session_token" value="">
    <div class="field">
        <label for="address-label">Location name</label>
        <input id="address-label" name="label" value="{{ old('label', $address?->label) }}" maxlength="120" required placeholder="Main office, Studio, Branch…">
    </div>
    <div class="field">
        <label for="street-address">Full physical address</label>
        <input id="street-address" name="street_address" value="{{ old('street_address', $address?->formatted_address) }}"
            maxlength="280" required autocomplete="off" aria-describedby="address-help address-suggestion-status">
        <div id="address-help" class="small text-body-secondary">Include street number, street, unit (if applicable), city, region, postal code and country. Suggestions appear as you type.</div>
        <div data-address-suggestions class="border rounded p-2 mt-2" hidden>
            <div data-address-options class="d-grid gap-1"></div>
            <div class="small text-body-secondary text-end mt-2" translate="no">Google Maps</div>
        </div>
        <div id="address-suggestion-status" data-address-status class="small text-body-secondary" role="status" aria-live="polite"></div>
    </div>
    <p class="small text-body-secondary">Address searches and verification are sent to Google Maps. See the <a href="https://policies.google.com/privacy">Google Privacy Policy</a> and <a href="https://maps.google.com/help/terms_maps/">Google Maps Terms</a>.</p>
    <button class="btn btn-primary" type="submit">Verify address</button>
</form>
@push('scripts')
<script src="{{ asset('js/organization-address.js') }}?v=1" defer></script>
@endpush
