@php
    $isPersonResource = old('type', $resource?->type ?? 'person') === 'person';
@endphp
<div class="row">
<div class="field"><label>Name</label><input name="name" value="{{ old('name', $resource?->name) }}" required></div>
<div class="field"><label>Type</label><select id="resource-type" name="type">@foreach(['person','room','equipment','vehicle','other'] as $type)<option value="{{ $type }}" @selected(old('type', $resource?->type ?? 'person') === $type)>{{ ucfirst($type) }}</option>@endforeach</select></div>
</div>
<div class="field" id="equipment-inventory-field">
<input type="hidden" name="quantity_enabled" value="0">
<label class="inline-check"><input id="quantity_enabled" name="quantity_enabled" type="checkbox" value="1" @checked(old('quantity_enabled', $resource?->quantity_enabled ?? false))> Track a quantity of identical pieces</label>
<div id="equipment-inventory-quantity-field">
<label for="inventory_quantity">Equipment stock</label>
<input id="inventory_quantity" name="inventory_quantity" type="number" min="1" max="{{ config('equipment.max_inventory_quantity', 100000) }}" value="{{ old('inventory_quantity', $resource?->inventory_quantity ?? 1) }}">
<div class="muted">The number of identical physical pieces that can be allocated across overlapping appointments.</div>
</div>
</div>
<div class="field" id="resource-deposit-field" @if(old('type', $resource?->type ?? 'person') === 'person') hidden @endif>
<label for="default_deposit">Default refundable deposit ({{ $organization->currency }}) <span class="muted">optional</span></label>
<input id="default_deposit" name="default_deposit" @disabled(old('type', $resource?->type ?? 'person') === 'person') inputmode="decimal" value="{{ old('default_deposit', $resource?->deposit_amount_minor === null ? '' : app(\App\Domain\Money\MoneyService::class)->decimal((int) $resource->deposit_amount_minor, $organization->currency)) }}" placeholder="0.00">
<div class="muted">Used when a question assignment has no deposit override. For quantity-tracked equipment, this amount applies to each reserved piece. Leave blank for no default deposit.</div>
</div>
<div class="field" id="responsible-user-field" @if($isPersonResource) hidden @endif>
    <label for="responsible-user">Responsible user (optional)</label>
    <select id="responsible-user" name="responsible_user_uuid" @disabled($isPersonResource)>
        <option value="">None — assign automatically</option>
        @foreach($members as $member)
            @if($member->user)
                <option value="{{ $member->user->uuid }}" @selected(old('responsible_user_uuid', $resource?->responsibleUser?->uuid) === $member->user->uuid)>{{ $member->full_name }} — {{ $member->user->email }}</option>
            @endif
        @endforeach
    </select>
    <div class="muted">This user approves availability by email. Their own calendar stays free. Changes apply to new reservations.</div>
</div>
<div class="field" id="resource-person-field" @if(! $isPersonResource) hidden @endif>
<label>Linked organization member (optional)</label>
<select id="resource-person" name="person_uuid" @disabled(! $isPersonResource)><option value="">None</option>@foreach($members as $member)<option value="{{ $member->uuid }}" @selected(old('person_uuid', $selectedPersonUuid) === $member->uuid)>{{ $member->full_name }} — {{ $member->user?->email ?: $member->primary_email }} — {{ ucfirst((string) $member->pivot->role) }}</option>@endforeach</select>
<div class="muted">Only active members of {{ $organization->name }} can be linked. A person may own another organization and still be an employee here.</div>
@if($pendingMemberInvitations->isNotEmpty())
<div class="muted mt-1">Waiting for acceptance: {{ $pendingMemberInvitations->pluck('email')->join(', ') }}. They become selectable after accepting the invitation.</div>
@endif
</div>
<div class="field" id="resource-timezone-field" @if(! $isPersonResource) hidden @endif><label>Timezone override (optional)</label><select id="resource-timezone" name="timezone" @disabled(! $isPersonResource)><option value="">Use organization timezone</option>@foreach($timezones as $timezone)<option value="{{ $timezone }}" @selected(old('timezone', $resource?->timezone) === $timezone)>{{ $timezone }}</option>@endforeach</select></div>
<div class="field"><label>Default appointment requirement</label><select name="default_requirement" required>
<option value="required" @selected(old('default_requirement', ($resource?->is_required_by_default ?? true) ? 'required' : 'optional') === 'required')>Required</option>
<option value="optional" @selected(old('default_requirement', ($resource?->is_required_by_default ?? true) ? 'required' : 'optional') === 'optional')>Optional</option>
</select><div class="muted">Appointment types in the owning organization inherit this setting unless they explicitly override it.</div></div>

<div class="field" id="resource-holiday-field" @if(! $isPersonResource) hidden @endif>
<label>Holiday calendar</label>
<div class="checkbox-list"><label><input id="enforce-resource-holidays" type="checkbox" name="enforce_holidays" value="1" @checked(old('enforce_holidays', $resourceHolidayEnforced)) @disabled(! $isPersonResource)> Enforce official and bank holidays for this resource</label></div>
<select id="resource-holiday-region" name="holiday_region" @disabled(! $isPersonResource)>
<option value="">Choose a country or region</option>
@foreach($holidayRegions as $code => $label)<option value="{{ $code }}" @selected(old('holiday_region', $resourceHolidayRegion) === $code)>{{ $label }}</option>@endforeach
</select>
<div class="muted">The resource becomes unavailable on every listed official or bank holiday in this region. This setting belongs to {{ $organization->name }}; another organization sharing the resource can choose differently.@if($suggestedHolidayRegion) Suggested from the effective timezone: {{ $holidayRegions[$suggestedHolidayRegion] }}.@endif</div>
</div>
<div class="field checkbox-list"><label><input type="checkbox" name="is_active" value="1" @checked(old('is_active', $resource?->is_active ?? true))> Active</label></div>

@if($shareableOrganizations->isNotEmpty())
<div class="field">
<label>Share with other organizations you own</label>
<div class="checkbox-list">
@foreach($shareableOrganizations as $shareOrganization)
<label><input type="checkbox" name="shared_organization_uuids[]" value="{{ $shareOrganization->uuid }}" @checked(in_array($shareOrganization->getKey(), $sharedOrganizationKeys, true) || in_array($shareOrganization->uuid, old('shared_organization_uuids', []), true))> {{ $shareOrganization->name }}</label>
@endforeach
</div>
<div class="muted">Sharing makes this same physical/staff resource selectable in those organizations. Each organization keeps its own availability schedule.</div>
</div>
@endif

@push('scripts')
<script>
(() => {
    const type = document.getElementById('resource-type');
    const personField = document.getElementById('resource-person-field');
    const personSelect = document.getElementById('resource-person');
    const timezoneField = document.getElementById('resource-timezone-field');
    const timezone = document.getElementById('resource-timezone');
    const holidayField = document.getElementById('resource-holiday-field');
    const enforce = document.getElementById('enforce-resource-holidays');
    const region = document.getElementById('resource-holiday-region');
    if (type) {
        const refreshPersonSettings = () => {
            const isPerson = type.value === 'person';
            document.getElementById('responsible-user-field').hidden = isPerson;
            document.getElementById('responsible-user').disabled = isPerson;
            [personField, timezoneField, holidayField].forEach(field => {
                if (field) field.hidden = !isPerson;
            });
            [personSelect, timezone, enforce, region].forEach(control => {
                if (control) control.disabled = !isPerson;
            });
            if (region && enforce) region.required = isPerson && enforce.checked;
        };
        type.addEventListener('change', refreshPersonSettings);
        if (enforce) enforce.addEventListener('change', refreshPersonSettings);
        refreshPersonSettings();
    }

    const depositField = document.getElementById('resource-deposit-field');
    const deposit = document.getElementById('default_deposit');
    if (type && depositField && deposit) {
        const refreshDeposit = () => {
            const person = type.value === 'person';
            depositField.hidden = person;
            deposit.disabled = person;
            if (person) deposit.value = '0';
        };
        type.addEventListener('change', refreshDeposit);
        refreshDeposit();
    }
    const inventoryField = document.getElementById('equipment-inventory-field');
    const quantityEnabled = document.getElementById('quantity_enabled');
    const inventoryQuantityField = document.getElementById('equipment-inventory-quantity-field');
    const inventory = document.getElementById('inventory_quantity');
    if (type && inventoryField && quantityEnabled && inventoryQuantityField && inventory) {
        const refreshInventory = () => {
            const equipment = type.value === 'equipment';
            inventoryField.hidden = !equipment;
            quantityEnabled.disabled = !equipment;
            inventoryQuantityField.hidden = !equipment || !quantityEnabled.checked;
            inventory.disabled = !equipment || !quantityEnabled.checked;
            inventory.required = equipment && quantityEnabled.checked;
        };
        type.addEventListener('change', refreshInventory);
        quantityEnabled.addEventListener('change', refreshInventory);
        refreshInventory();
    }
})();
</script>
@endpush
