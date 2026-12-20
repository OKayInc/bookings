<?php

namespace App\Domain\Appointments;

use App\Domain\Configuration\ConfigurationCache;
use App\Domain\Galleries\GalleryLimitService;
use App\Domain\Plans\PlanLimitService;
use App\Domain\Plans\PlanStorageService;
use App\Enums\AppointmentVisibility;
use App\Models\AppointmentType;
use App\Models\Organization;
use App\Models\Person;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class AppointmentTypeDuplicationService
{
    public function __construct(
        private readonly PlanLimitService $planLimits,
        private readonly PlanStorageService $planStorage,
        private readonly GalleryLimitService $galleryLimits,
        private readonly ConfigurationCache $cache,
    ) {}

    public function duplicate(AppointmentType $source, ?Person $actor = null): AppointmentType
    {
        $files = [];

        try {
            $copy = DB::transaction(function () use ($source, $actor, &$files): AppointmentType {
                // Serialize slug generation and quota checks with the existing create/upload flows.
                $organization = Organization::query()->whereKey($source->organization_id)->lockForUpdate()->firstOrFail();
                $source = AppointmentType::query()->whereKey($source->getKey())
                    ->where('organization_id', $organization->getKey())->lockForUpdate()->firstOrFail();
                $source->setRelation('organization', $organization);
                $source->load([
                    'shortNoticeFeeRules', 'availabilitySchedules.rules', 'availabilitySchedules.exceptions',
                    'questions.options', 'questions.visibilityConditions.expectedOptions',
                    'questions.numericConstraints', 'questions.resourceRequirementRule.resources',
                    'externalCalendars.connection', 'contractTemplate', 'galleryPhotos',
                ]);
                // This field is written by the calendar settings controller but is not included
                // in the default resources relationship's pivot projection.
                $source->setRelation('resources', $source->resources()->withPivot('calendar_defaults_disabled')->get());

                if ($source->questions->isNotEmpty()) {
                    $this->planLimits->assertCanAddQuestion($organization, $source->questions->count());
                }
                if ($source->galleryPhotos->count() > $this->galleryLimits->forAppointmentType($source)) {
                    throw ValidationException::withMessages(['photos' => 'The copied gallery would exceed your current plan limit.']);
                }
                $logoDisk = (string) config('appointment-types.logo_disk', 'public');
                $this->planStorage->assertCanStore(
                    $organization,
                    $this->planStorage->storedSize($logoDisk, $source->logo_path)
                        + (int) $source->galleryPhotos->sum('file_size')
                        + (int) ($source->contractTemplate?->size_bytes ?? 0),
                );

                [$name, $slug] = $this->copyIdentity($source);
                // Replicate raw persisted configuration, including offline-payment overrides
                // and fields not exposed through the model's fillable array.
                $copy = $this->replica($source);
                $copy->forceFill([
                    'name' => $name,
                    'slug' => $slug,
                    'is_active' => false,
                    'logo_path' => null,
                    'public_token' => $source->visibility === AppointmentVisibility::Unlisted ? Str::random(48) : null,
                ])->save();
                $copy->setRelation('organization', $organization);

                $resourceIds = $organization->resources()->pluck('resources.id')->all();
                $this->copyResourceAndCalendarSelections($source, $copy, $resourceIds);
                $this->copyStaffingRules($source, $copy, $resourceIds);
                $this->copyQuestions($source, $copy, $resourceIds);

                foreach ($source->shortNoticeFeeRules as $rule) {
                    $copy->shortNoticeFeeRules()->save($this->replica($rule));
                }
                foreach ($source->availabilitySchedules as $schedule) {
                    $newSchedule = $this->replica($schedule);
                    $copy->availabilitySchedules()->save($newSchedule);
                    foreach ($schedule->rules as $rule) {
                        $newSchedule->rules()->save($this->replica($rule));
                    }
                    foreach ($schedule->exceptions as $exception) {
                        $newSchedule->exceptions()->save($this->replica($exception));
                    }
                }

                // Only the configured occurrence, not past ticketing/booking history.
                if ($source->ticketing_enabled) {
                    $occurrence = $source->eventOccurrences()->where('is_active', true)
                        ->where('starts_at_utc', '>', now('UTC'))->first()
                        ?? $source->eventOccurrences()->where('is_active', true)->reorder('starts_at_utc', 'desc')->first();
                    if ($occurrence) {
                        $copy->eventOccurrences()->save($this->replica($occurrence));
                    }
                }

                $this->copyAssets($source, $copy, $logoDisk, $actor, $files);

                // Bookings, holds, tickets, invitations, historical contracts and existing
                // coupon campaigns deliberately remain associated with the original.
                return $copy;
            });
        } catch (Throwable $exception) {
            // Filesystem operations are not rolled back by the database.
            foreach (array_reverse($files) as [$disk, $path]) {
                try {
                    Storage::disk($disk)->delete($path);
                } catch (Throwable $cleanupError) {
                    Log::warning('Could not clean up an appointment type duplication file.', [
                        'disk' => $disk, 'path' => $path, 'exception' => $cleanupError->getMessage(),
                    ]);
                }
            }
            throw $exception;
        }

        $this->cache->invalidateAfterCommit($copy->organization_id);

        return $copy;
    }

    private function copyIdentity(AppointmentType $source): array
    {
        for ($number = 1; ; $number++) {
            $nameSuffix = $number === 1 ? ' (Copy)' : " (Copy {$number})";
            $slugSuffix = $number === 1 ? '-copy' : "-copy-{$number}";
            $name = Str::substr($source->name, 0, 180 - Str::length($nameSuffix)).$nameSuffix;
            $slug = rtrim(substr($source->slug, 0, 180 - strlen($slugSuffix)), '-').$slugSuffix;
            if (! AppointmentType::query()->where('organization_id', $source->organization_id)->where('slug', $slug)->exists()) {
                return [$name, $slug];
            }
        }
    }

    private function replica(Model $source): Model
    {
        return $source->replicate()->setRelations([]);
    }

    private function copyResourceAndCalendarSelections(AppointmentType $source, AppointmentType $copy, array $resourceIds): void
    {
        foreach ($source->resources as $resource) {
            $this->assertResourceAvailable($resource->getKey(), $resourceIds);
            $copy->resources()->attach($resource->getKey(), Arr::except(
                $resource->pivot->getAttributes(), ['appointment_type_id', 'resource_id', 'created_at', 'updated_at'],
            ));
        }
        foreach ($source->externalCalendars as $calendar) {
            $connection = $calendar->connection;
            if (! $connection || $connection->organization_id !== $source->organization_id) {
                throw ValidationException::withMessages(['duplicate' => 'An existing calendar selection is no longer available to this organization. Review the original calendar settings first.']);
            }
            $this->assertResourceAvailable($connection->resource_id, $resourceIds);
            $copy->externalCalendars()->attach($calendar->getKey(), [
                'check_availability' => $calendar->pivot->check_availability,
                'create_event' => $calendar->pivot->create_event,
            ]);
        }
    }

    private function copyStaffingRules(AppointmentType $source, AppointmentType $copy, array $resourceIds): void
    {
        foreach (\App\Models\AppointmentTypeStaffingGroup::where('appointment_type_id', $source->getKey())->with('initialResources')->get() as $rule) {
            $newRule = $this->replica($rule)->forceFill(['appointment_type_id' => $copy->getKey()]);
            $newRule->save();
            foreach ($rule->initialResources as $resource) {
                $this->assertResourceAvailable($resource->getKey(), $resourceIds);
                $newRule->initialResources()->attach($resource->getKey());
            }
        }
    }

    private function copyQuestions(AppointmentType $source, AppointmentType $copy, array $resourceIds): void
    {
        $questions = [];
        $options = [];

        // Pass 1: allocate fresh IDs for every attachment and option. The reusable
        // library definition remains shared, but local configuration is independent.
        foreach ($source->questions as $question) {
            $newQuestion = $copy->questions()->save($this->replica($question));
            $questions[bin2hex($question->getKey())] = $newQuestion;

            foreach ($question->options as $option) {
                $newOption = $newQuestion->options()->save($this->replica($option));
                $options[bin2hex($option->getKey())] = $newOption;
            }
        }

        // Pass 2: rewrite every dependency to the duplicated IDs, not the original.
        foreach ($source->questions as $question) {
            $newQuestion = $questions[bin2hex($question->getKey())];

            foreach ($question->visibilityConditions as $condition) {
                $newCondition = $this->replica($condition)->forceFill([
                    'source_question_id' => $this->remap($questions, $condition->source_question_id),
                    'question_option_id' => $this->remap($options, $condition->question_option_id),
                ]);
                $newQuestion->visibilityConditions()->save($newCondition);
                $newCondition->expectedOptions()->sync($condition->expectedOptions->map(
                    fn ($option) => $this->remap($options, $option->getKey()),
                )->all());
            }

            foreach ($question->numericConstraints as $constraint) {
                $newQuestion->numericConstraints()->save($this->replica($constraint)->forceFill([
                    'source_question_id' => $this->remap($questions, $constraint->source_question_id),
                ]));
            }

            if ($rule = $question->resourceRequirementRule) {
                $newRule = $newQuestion->resourceRequirementRule()->save($this->replica($rule)->forceFill([
                    'trigger_option_id' => $this->remap($options, $rule->trigger_option_id),
                    'unavailable_default_option_id' => $this->remap($options, $rule->unavailable_default_option_id),
                ]));
                foreach ($rule->resources as $resource) {
                    $this->assertResourceAvailable($resource->getKey(), $resourceIds);
                    $newRule->resources()->attach($resource->getKey(), [
                        'deposit_amount_minor' => $resource->pivot->deposit_amount_minor,
                    ]);
                }
            }
        }
    }

    private function remap(array $models, ?string $key): ?string
    {
        if ($key === null) {
            return null;
        }
        if (! isset($models[bin2hex($key)])) {
            throw ValidationException::withMessages(['duplicate' => 'A questionnaire dependency points outside this appointment type. Review the original questionnaire first.']);
        }

        return $models[bin2hex($key)]->getKey();
    }

    private function assertResourceAvailable(string $key, array $resourceIds): void
    {
        if (! in_array($key, $resourceIds, true)) {
            throw ValidationException::withMessages(['duplicate' => 'An assigned resource is no longer available to this organization. Review the original resource settings first.']);
        }
    }

    private function copyAssets(AppointmentType $source, AppointmentType $copy, string $logoDisk, ?Person $actor, array &$files): void
    {
        $owner = $copy->organization->uuid.'/'.$copy->uuid;
        if ($source->logo_path) {
            $directory = trim((string) config('appointment-types.logo_directory', 'appointment-types/logos'), '/').'/'.$owner;
            $path = $this->copyFile($logoDisk, $source->logo_path, $directory.'/'.basename($source->logo_path), 'public', $files);
            $copy->forceFill(['logo_path' => $path])->save();
        }
        if ($template = $source->contractTemplate) {
            $directory = trim((string) config('contracts.template_directory', 'contracts/templates'), '/').'/'.$owner;
            $path = $this->copyFile($template->disk, $template->path, $directory.'/'.basename($template->path), 'private', $files);
            $copy->contractTemplates()->save($this->replica($template)->forceFill([
                'path' => $path,
                'uploaded_by_person_id' => $actor?->getKey(),
                'is_active' => true,
                'active_slot' => 1,
                'superseded_at' => null,
            ]));
        }
        $directory = trim((string) config('gallery.directory', 'galleries'), '/').'/'.$copy->organization->uuid.'/appointments/'.$copy->uuid;
        foreach ($source->galleryPhotos as $photo) {
            $path = $this->copyFile($photo->disk, $photo->path, $directory.'/'.basename($photo->path), 'public', $files);
            $thumbnail = match (true) {
                ! $photo->thumbnail_path => null,
                $photo->thumbnail_path === $photo->path => $path,
                default => $this->copyFile($photo->disk, $photo->thumbnail_path, $directory.'/'.basename($photo->thumbnail_path), 'public', $files),
            };
            $copy->galleryPhotos()->save($this->replica($photo)->forceFill([
                'path' => $path,
                'thumbnail_path' => $thumbnail,
            ]));
        }
    }

    private function copyFile(string $disk, string $source, string $destination, string $visibility, array &$files): string
    {
        $storage = Storage::disk($disk);
        if (! $storage->exists($source) || $storage->exists($destination)) {
            throw ValidationException::withMessages(['duplicate' => 'A logo, contract or gallery file could not be copied. Review the original attachments first.']);
        }
        $files[] = [$disk, $destination];
        if (! $storage->copy($source, $destination) || ! $storage->setVisibility($destination, $visibility)) {
            throw new RuntimeException('Unable to copy an appointment type attachment.');
        }

        return $destination;
    }
}
