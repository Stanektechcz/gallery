<?php

namespace App\Console\Commands;

use App\Models\CalendarEvent;
use App\Models\EventReminder;
use App\Notifications\EventReminderNotification;
use App\Notifications\GalleryNotification;
use App\Services\Notifications\WebPushService;
use App\Services\Planning\ReminderRecipientService;
use App\Support\TrasyPrototypu;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class DeliverPlanningRemindersCommand extends Command
{
    protected $signature = 'gallery:deliver-reminders {--limit=100 : Maximum number of due reminders}';

    protected $description = 'Deliver due calendar reminders and release due time capsules.';

    public function handle(ReminderRecipientService $recipients): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $reminders = EventReminder::where('status', 'pending')->where('remind_at', '<=', now())
            ->orderBy('remind_at')->orderBy('id')->limit($limit)->get();

        foreach ($reminders as $reminder) {
            $claimed = EventReminder::whereKey($reminder->id)->where('status', 'pending')
                ->where('event_id', $reminder->event_id)->where('channel', $reminder->channel)
                ->where('remind_at', $reminder->remind_at)->where('user_id', $reminder->user_id)
                ->update(['status' => 'processing', 'updated_at' => now()]);
            if (! $claimed) {
                continue;
            }
            try {
                $event = $reminder->event;
                $recipient = $event ? $recipients->forEvent($event, $reminder->user_id) : null;
                if (! $recipient || $this->alreadyHandled($reminder, $event)) {
                    $reminder->update(['status' => 'dismissed', 'dismissed_at' => now(), 'last_error' => null]);

                    continue;
                }
                $recipient->notify(new EventReminderNotification($event, $reminder->channel, $reminder->id));

                // Push is the convenience on top: the in-app notification above is the
                // reliable channel, so a push failure must never fail the reminder.
                app(WebPushService::class)->sendToUser($recipient, [
                    'title' => $event->is_private ? 'Soukromá připomínka' : ($event->title ?: 'Připomínka'),
                    'body' => $event->is_private ? 'Podrobnosti najdete v kalendáři.' : $this->pushBody($event),
                    // Obrazovka aplikace (`TrasyPrototypu::url`); detail události adresu nemá.
                    'url' => TrasyPrototypu::url('calendar'),
                    'tag' => 'event-'.$event->uuid,
                    // Připomínku si na tenhle čas nastavil sám — tiché hodiny ji nezastaví.
                    'i_v_tichu' => true,
                ]);
                $reminder->update(['status' => 'delivered', 'delivered_at' => now(), 'last_error' => null]);
                DB::table('reminder_delivery_logs')->insert(['event_reminder_id' => $reminder->id, 'channel' => $reminder->channel, 'status' => 'delivered', 'created_at' => now()]);
            } catch (\Throwable $exception) {
                report($exception);
                $reminder->update(['status' => 'failed', 'last_error' => mb_substr($exception->getMessage(), 0, 2000)]);
                DB::table('reminder_delivery_logs')->insert(['event_reminder_id' => $reminder->id, 'channel' => $reminder->channel, 'status' => 'failed', 'detail' => mb_substr($exception->getMessage(), 0, 2000), 'created_at' => now()]);
            }
        }

        $todoCount = 0;
        if (Schema::hasTable('shared_todos')) {
            $dueTodos = DB::table('shared_todos')->whereNotIn('status', ['completed', 'cancelled'])
                ->whereNull('calendar_event_id')->whereNotNull('remind_at')->where('remind_at', '<=', now())
                ->where(fn ($query) => $query->whereNull('last_reminded_at')->orWhereColumn('last_reminded_at', '<', 'remind_at'));
            foreach ((clone $dueTodos)->orderBy('remind_at')->orderBy('id')->cursor() as $todo) {
                if ($todoCount >= $limit) {
                    break;
                }
                $recipient = $recipients->member($todo->gallery_space_id, $todo->assigned_to ?? $todo->created_by);
                if (! $recipient) {
                    continue;
                }
                $todoCount += DB::transaction(function () use ($dueTodos, $todo, $recipient): int {
                    $claimed = (clone $dueTodos)->where('id', $todo->id)->where('assigned_to', $todo->assigned_to)
                        ->where('gallery_space_id', $todo->gallery_space_id)->where('created_by', $todo->created_by)
                        ->where('remind_at', $todo->remind_at)->where('updated_at', $todo->updated_at)
                        ->update(['last_reminded_at' => now(), 'updated_at' => now()]);
                    if ($claimed) {
                        $recipient->notify(new GalleryNotification('todo.reminder', 'Připomínka úkolu: '.$todo->title, TrasyPrototypu::url('x-plan'), '✅', ['todo_uuid' => $todo->uuid]));
                    }

                    return $claimed;
                });
            }
        }

        $capsuleCount = 0;
        $capsules = DB::table('time_capsules')->where('status', 'sealed')->where('deliver_at', '<=', now())
            ->orderBy('deliver_at')->orderBy('id')->cursor();
        foreach ($capsules as $capsule) {
            if ($capsuleCount >= $limit) {
                break;
            }
            $recipient = $recipients->member($capsule->gallery_space_id, $capsule->recipient_user_id ?? $capsule->created_by);
            if (! $recipient) {
                continue;
            }
            $capsuleCount += DB::transaction(function () use ($capsule, $recipient): int {
                $claimed = DB::table('time_capsules')->where('id', $capsule->id)->where('status', 'sealed')
                    ->where('gallery_space_id', $capsule->gallery_space_id)->where('created_by', $capsule->created_by)
                    ->where('recipient_user_id', $capsule->recipient_user_id)->where('deliver_at', $capsule->deliver_at)
                    ->where('updated_at', $capsule->updated_at)
                    ->update(['status' => 'delivered', 'delivered_at' => now(), 'updated_at' => now()]);
                if ($claimed) {
                    $recipient->notify(new GalleryNotification('memory.capsule', "Časová kapsle je připravená: {$capsule->title}", TrasyPrototypu::url('x-kapsle'), '💌', ['capsule_uuid' => $capsule->uuid]));
                }

                return $claimed;
            });
        }

        $this->info("Zpracováno připomínek: {$reminders->count()}, úkolů: {$todoCount}, kapslí: {$capsuleCount}.");

        return self::SUCCESS;
    }

    /** A snooze moves remind_at, so the new delivery is distinct from the original one. */
    private function alreadyHandled(EventReminder $reminder, CalendarEvent $event): bool
    {
        if (($event->metadata['kind'] ?? '') === 'shared_todo'
            && DB::table('shared_todos')->where('gallery_space_id', $event->gallery_space_id)
                ->where('calendar_event_id', $event->id)->whereIn('status', ['completed', 'cancelled'])->exists()) {
            return true;
        }

        return EventReminder::where('event_id', $event->id)->where('id', '<', $reminder->id)
            ->where('channel', $reminder->channel)->where('remind_at', $reminder->remind_at)
            ->where(fn ($q) => $q->where('user_id', $reminder->user_id ?? $event->created_by)
                ->when($reminder->user_id === null || (int) $reminder->user_id === (int) $event->created_by,
                    fn ($owner) => $owner->orWhereNull('user_id')))
            ->whereIn('status', ['processing', 'delivered', 'acknowledged'])->exists();
    }

    /**
     * Short line for the notification. Only the time and place — a push shows on a lock
     * screen, so it deliberately carries no private detail beyond what is already in the
     * event's own title.
     */
    private function pushBody(CalendarEvent $event): string
    {
        $parts = [];

        // Stejný začátek jako v e-mailu. Dřív tu byl `->timezone('Europe/Prague')`,
        // jenže `starts_at` je (až na promítání z kina) už v pražských hodinách,
        // a push tak ohlásil akci v 18:00 na 20:00 (v zimě na 19:00).
        $zacatek = EventReminderNotification::zacatek($event);
        if ($zacatek) {
            $parts[] = $zacatek->format('j. n. H:i');
        }
        if (! empty($event->place_name)) {
            $parts[] = $event->place_name;
        }

        return $parts === [] ? 'Blíží se naplánovaná akce.' : implode(' · ', $parts);
    }
}
