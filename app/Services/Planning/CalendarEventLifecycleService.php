<?php

namespace App\Services\Planning;

use App\Models\CalendarEvent;
use App\Models\GallerySpace;
use App\Support\Cas;
use Illuminate\Support\Facades\DB;

/** Keeps elapsed plans out of active calendar, weekly and dashboard views. */
class CalendarEventLifecycleService
{
    public function __construct(private readonly AutomationRegistryService $automations) {}

    public function completeElapsedPlans(array $spaceIds): int
    {
        $spaceIds = array_values(array_unique(array_filter($spaceIds)));
        if ($spaceIds === []) {
            return 0;
        }

        $enabled = GallerySpace::whereIn('id', $spaceIds)->get(['id', 'settings'])
            ->filter(fn (GallerySpace $space) => $this->automations->enabled($space))
            ->pluck('id');
        if ($enabled->isEmpty()) {
            return 0;
        }

        $elapsed = CalendarEvent::query()
            ->whereIn('gallery_space_id', $enabled)
            ->whereIn('status', ['planned', 'confirmed'])
            // Praha, ne server: v UTC by po půlnoci uzavření čekalo na doběhnutí UTC dne.
            ->whereRaw('COALESCE(ends_at, starts_at) < ?', [Cas::dnes()]);

        $completed = 0;
        foreach ((clone $elapsed)->pluck('id') as $id) {
            $completed += DB::transaction(function () use ($elapsed, $id): int {
                // Recheck the date, status and manual override after concurrent edits.
                $event = (clone $elapsed)->whereKey($id)->lockForUpdate()->first();
                if (! $event || ($event->metadata['keep_open_after_end'] ?? false)) {
                    return 0;
                }
                // A series is one row. The end of its first occurrence is not
                // the end of the series or its remaining reminders.
                $rule = $event->recurrence_rule;
                if (! empty($rule['frequency']) && (empty($rule['until']) || substr($rule['until'], 0, 10) >= Cas::dnes()->toDateString())) {
                    return 0;
                }
                $metadata = is_array($event->metadata) ? $event->metadata : [];
                $metadata['auto_completed_at'] = Cas::ted()->toIso8601String();
                $metadata['auto_completed_reason'] = 'Termín skončil před dnešním dnem.';
                $event->update(['status' => 'completed', 'metadata' => $metadata]);
                $event->tasks()->whereNull('completed_at')->update(['completed_at' => now(), 'updated_at' => now()]);
                $event->reminders()->where('status', 'pending')->update(['status' => 'dismissed', 'dismissed_at' => now(), 'updated_at' => now()]);

                return 1;
            });
        }

        return $completed;
    }
}
