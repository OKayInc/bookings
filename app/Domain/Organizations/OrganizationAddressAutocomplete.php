<?php

namespace App\Domain\Organizations;

use App\Domain\Questionnaires\AddressValidationService;
use App\Models\Organization;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class OrganizationAddressAutocomplete
{
    public function __construct(private readonly AddressValidationService $validation) {}

    /** @return list<string> */
    public function suggest(Organization $organization, string $input, string $sessionToken): array
    {
        $response = Http::timeout((int) config('questionnaire.google.timeout_seconds', 8))
            ->acceptJson()
            ->withHeaders([
                'X-Goog-Api-Key' => $this->validation->apiKey($organization),
                'X-Goog-FieldMask' => 'suggestions.placePrediction.text.text',
            ])
            ->post(config('questionnaire.google.places_autocomplete_url'), [
                'input' => $input,
                'sessionToken' => $sessionToken,
                'includedPrimaryTypes' => ['street_address', 'premise', 'subpremise'],
            ]);

        if (! $response->successful()) {
            throw new RuntimeException('Address suggestions are temporarily unavailable. Enter the complete address manually.');
        }

        return collect($response->json('suggestions', []))
            ->map(fn ($suggestion) => data_get($suggestion, 'placePrediction.text.text'))
            ->filter(fn ($text) => is_string($text) && $text !== '')
            ->unique()
            ->take(5)
            ->values()
            ->all();
    }
}
