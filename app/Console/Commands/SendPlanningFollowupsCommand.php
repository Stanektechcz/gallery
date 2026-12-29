<?php

namespace App\Console\Commands;

use App\Models\CalendarEvent;
use App\Models\GallerySpace;
use App\Models\User;
use App\Notifications\GalleryNotification;
use App\Services\Planning\AutomationRegistryService;
use App\Services\Planning\ReminderRecipientService;
use App\Support\Cas;
use App\Support\TrasyPrototypu;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class SendPlanningFollowupsCommand extends Command
{
    protected $signature = 'gallery:planning-followups {--limit=100}';

    protected $description = 'Notify about approaching and overdue shared tasks and gift deadlines without duplicate alerts.';

    public function handle(AutomationRegistryService $automations, ReminderRecipientService $recipients): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $sent = 0;
        $spaces = GallerySpace::query()->get()->keyBy('id');
        $spaceIds = $spaces->filter(fn (GallerySpace $space) => $automations->enabled($space, AutomationRegistryService::PLANNING_FOLLOWUPS))->keys()->all();
        if (! $spaceIds) {
            $this->info('Připomínky plánování jsou vypnuté ve všech prostorech.');

            return self::SUCCESS;
        }
        $spaces->whereIn('id', $spaceIds)->each(fn (GallerySpace $space) => $automations->markRan($space, AutomationRegistryService::PLANNING_FOLLOWUPS));

        /*
         * „Teď" v pražských hodinách, ne v UTC.
         *
         * `due_at` se ukládá tak, jak ho člověk zadal nebo jak se odvodil ze
         * začátku akce (kalendář, jídelníček, cesta) — v pražských hodinách bez
         * pásma. Porovnání s `now()` v UTC hlásilo úkol „po termínu" až o hodinu
         * či dvě později a „brzy" naopak o tolik dřív. `last_*_at` jsou skutečné
         * okamžiky (`now()`), ty se dál porovnávají v UTC.
         */
        $tedNaHodinach = Cas::ted()->format('Y-m-d H:i:s');
        $zitraNaHodinach = Cas::ted()->addDay()->format('Y-m-d H:i:s');

        $yesterday = now()->subDay();
        $tasks = DB::table('event_tasks as t')->join('calendar_events as e', 'e.id', '=', 't.event_id')
            ->whereIn('e.gallery_space_id', $spaceIds)->whereNotIn('e.status', ['completed', 'cancelled'])
            ->whereNull('t.completed_at')->where('t.due_at', '<=', $zitraNaHodinach)
            ->where(fn ($q) => $q->whereNull('t.last_reminded_at')->orWhere('t.last_reminded_at', '<=', $yesterday))
            ->where(fn ($q) => $q->whereNull('t.last_escalated_at')->orWhere('t.last_escalated_at', '<=', $yesterday))
            ->where(fn ($q) => $q->where('t.due_at', '<', $tedNaHodinach)->orWhereNull('t.last_reminded_at'))
            ->orderBy('t.due_at')->orderBy('t.id')->select('t.*', 'e.gallery_space_id')->cursor();
        foreach ($tasks as $task) {
            if ($sent >= $limit) {
                break;
            }
            $event = CalendarEvent::where('gallery_space_id', $task->gallery_space_id)->find($task->event_id);
            $recipient = $event ? $recipients->forEvent($event, $task->assigned_to) : null;
            if (! $recipient) {
                continue;
            }
            $overdue = $task->due_at < $tedNaHodinach;
            $when = Carbon::parse($task->due_at)->format('j. n. \v H:i');
            $notification = $overdue
                ? new GalleryNotification('calendar.task.overdue', "Úkol po termínu: {$task->title} ({$event->title})", TrasyPrototypu::url('calendar'), '⚠️')
                : new GalleryNotification('calendar.task.due_soon', "Brzy je potřeba dokončit: {$task->title} ({$event->title}) · termín {$when}", TrasyPrototypu::url('calendar'), '⏰');
            $claim = DB::table('event_tasks')->where('id', $task->id)->whereNull('completed_at')
                ->where('event_id', $event->id)->where('updated_at', $task->updated_at)
                ->where('assigned_to', $task->assigned_to)->where('due_at', $task->due_at)
                ->where('last_reminded_at', $task->last_reminded_at)->where('last_escalated_at', $task->last_escalated_at)
                ->whereExists(fn ($q) => $q->selectRaw('1')->from('calendar_events')
                    ->whereColumn('calendar_events.id', 'event_tasks.event_id')->whereNotIn('status', ['completed', 'cancelled'])
                    ->where('gallery_space_id', $event->gallery_space_id)->where('is_private', $event->is_private));
            $sent += $this->notifyOnce($claim, $overdue ? 'last_escalated_at' : 'last_reminded_at', $recipient, $notification);
        }
        // `cursor()`, ne `limit($limit - $sent)->get()`: jestli je dárek dnes
        // due, se pozná až tady podle jeho vlastních `reminder_days` — pevný
        // SQL limit před tím ořízl frontu podle pořadí řádků, ne podle toho,
        // co je due, a dárek za hranicí limitu se nepřipomněl nikdy.
        $gifts = DB::table('gift_ideas')->whereIn('gallery_space_id', $spaceIds)
            ->where('due_date', '>=', Cas::dnes()->toDateString())
            ->whereNotIn('status', ['purchased', 'bought', 'wrapped', 'given', 'archived'])
            ->where(fn ($q) => $q->whereNull('last_reminded_at')->orWhere('last_reminded_at', '<=', $yesterday));
        foreach ((clone $gifts)->orderBy('id')->cursor() as $gift) {
            if ($sent >= $limit) {
                break;
            }
            $days = json_decode($gift->reminder_days ?: '[]', true);
            if (! is_array($days)) {
                continue;
            }
            $remaining = (int) Cas::dnes()->diffInDays(Carbon::parse($gift->due_date)->startOfDay(), false);
            if (! in_array($remaining, array_map('intval', $days), true)) {
                continue;
            }
            $recipientId = $gift->private_to_user_id ?? ($gift->visibility === 'shared' ? $gift->created_by : null);
            $user = $recipientId ? $recipients->member($gift->gallery_space_id, $recipientId) : null;
            if (! $user) {
                continue;
            }
            $when = match ($remaining) {
                0 => 'dnes',
                1 => 'zítra',
                2, 3, 4 => "za {$remaining} dny",
                default => "za {$remaining} dní",
            };
            $claim = (clone $gifts)->where('id', $gift->id)->where('due_date', $gift->due_date)
                ->where('gallery_space_id', $gift->gallery_space_id)
                ->where('private_to_user_id', $gift->private_to_user_id)->where('visibility', $gift->visibility)
                ->where('created_by', $gift->created_by)->where('updated_at', $gift->updated_at);
            $notification = new GalleryNotification('gift.reminder', "Dárek „{$gift->title}“ je potřeba vyřešit {$when}.", TrasyPrototypu::url('x-darky'), '🎁');
            $sent += $this->notifyOnce($claim, 'last_reminded_at', $user, $notification);
        }
        $this->info("Odesláno plánovacích follow-upů: {$sent}.");

        return self::SUCCESS;
    }

    /** Claim and create the in-app notification together so concurrent runs cannot send it twice. */
    private function notifyOnce(Builder $claim, string $column, User $recipient, GalleryNotification $notification): int
    {
        return DB::transaction(function () use ($claim, $column, $recipient, $notification): int {
            $claimed = $claim->update([$column => now(), 'updated_at' => now()]);
            if ($claimed) {
                $recipient->notify($notification);
            }

            return $claimed;
        });
    }
}
