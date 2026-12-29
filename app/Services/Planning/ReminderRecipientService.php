<?php

namespace App\Services\Planning;

use App\Models\CalendarEvent;
use App\Models\GallerySpace;
use App\Models\User;
use App\Services\Auth\PristupDoGalerie;

/** Recheck access at delivery time. A reminder can outlive an invitation or a role. */
final class ReminderRecipientService
{
    public function __construct(private readonly PristupDoGalerie $access) {}

    public function member(?int $spaceId, ?int $userId): ?User
    {
        if (! $spaceId || ! $userId) {
            return null;
        }

        $space = GallerySpace::with(['members' => fn ($members) => $members->whereKey($userId)])
            ->find($spaceId);

        return $space ? $this->access->dvojice($space)->firstWhere('id', $userId) : null;
    }

    /** A private event is visible only to its creator and invited participants. */
    public function forEvent(CalendarEvent $event, ?int $userId): ?User
    {
        if (in_array($event->status, ['completed', 'cancelled'], true)) {
            return null;
        }

        $userId ??= (int) $event->created_by;
        if (! $userId || ($event->is_private && (int) $event->created_by !== $userId
            && ! $event->participants()->whereKey($userId)->exists())) {
            return null;
        }

        return $this->member($event->gallery_space_id, $userId);
    }
}
