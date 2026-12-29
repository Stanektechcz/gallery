<?php

namespace App\Console\Commands;

use App\Models\GallerySpace;
use App\Models\User;
use App\Notifications\GalleryNotification;
use App\Services\Auth\PristupDoGalerie;
use App\Services\Planning\AutomationRegistryService;
use App\Support\Cas;
use App\Support\TrasyPrototypu;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class SendRelationshipMilestoneRemindersCommand extends Command
{
    protected $signature = 'gallery:relationship-milestones {--limit=100}';

    protected $description = 'Send annual milestone and birthday reminders to the appropriate partner(s).';

    public function handle(AutomationRegistryService $automations, PristupDoGalerie $pristup): int
    {
        $today = Carbon::instance(Cas::dnes());
        $sent = 0;
        $limit = max(1, (int) $this->option('limit'));
        $spaces = GallerySpace::query()->get()->keyBy('id');
        $spaceIds = $spaces->filter(fn (GallerySpace $space) => $automations->enabled($space, AutomationRegistryService::RELATIONSHIP_MILESTONES))->keys()->all();
        if (! $spaceIds) {
            $this->info('Připomínky výročí jsou vypnuté ve všech prostorech.');

            return self::SUCCESS;
        }
        $spaces->whereIn('id', $spaceIds)->each(fn (GallerySpace $space) => $automations->markRan($space, AutomationRegistryService::RELATIONSHIP_MILESTONES));

        /*
         * `cursor()`, ne `limit($limit)->get()`.
         *
         * Podmínka „je dnes zrovna výročí" se počítá až tady v PHP (dny do
         * dalšího výročí, vlastní `reminder_days` prostoru) — do SQL nejde
         * přenést. Pevný `limit()` před tímhle výpočtem by ale ořízl frontu
         * podle `occurred_on`, ne podle toho, co je dnes due: staré záznamy,
         * které nejsou due nikdy tento den, by první stovku navždy
         * zabíraly a novější výročí by se nikdy nepřipomnělo. `--limit` teď
         * omezuje počet skutečně odeslaných připomínek, ne počet řádků,
         * které se prohlídnou.
         */
        $milestones = DB::table('relationship_milestones')->whereIn('gallery_space_id', $spaceIds)
            ->where('remind_annually', true)
            ->where(fn ($query) => $query->whereNull('last_reminded_on')->orWhere('last_reminded_on', '!=', $today->toDateString()))
            ->orderBy('occurred_on')->cursor();

        $pripomenuto = 0;

        foreach ($milestones as $milestone) {
            if ($pripomenuto >= $limit) {
                break;
            }

            $original = Carbon::parse($milestone->occurred_on)->startOfDay();
            $next = $original->copy()->addYearsNoOverflow(max(0, $today->year - $original->year));
            if ($next->lt($today)) {
                $next = $original->copy()->addYearsNoOverflow($today->year + 1 - $original->year);
            }
            $days = (int) $today->diffInDays($next);
            $settings = (array) ($spaces->get($milestone->gallery_space_id)?->settings ?? []);
            $relationship = (array) ($settings['relationship_anniversary'] ?? []);
            $reminderDays = (int) ($relationship['milestone_id'] ?? 0) === (int) $milestone->id
                ? array_map('intval', (array) ($relationship['reminder_days'] ?? [30, 7, 1]))
                : [7, 1, 0];
            if (! in_array($days, $reminderDays, true)) {
                continue;
            }

            $space = GallerySpace::with('members')->find($milestone->gallery_space_id);
            if (! $space || ! $automations->enabled($space, AutomationRegistryService::RELATIONSHIP_MILESTONES)) {
                continue;
            }
            $recipients = $pristup->dvojice($space)
                ->filter(fn (User $user) => $milestone->visibility === 'shared'
                    || (int) $user->id === (int) $milestone->created_by)
                ->unique('id');
            if ($recipients->isEmpty()) {
                continue;
            }

            $when = match ($days) {
                0 => 'dnes',
                1 => 'zítra',
                2, 3, 4 => "za {$days} dny",
                default => "za {$days} dní",
            };
            $isBirthday = ($milestone->kind ?? 'milestone') === 'birthday';
            $message = $isBirthday
                ? "{$milestone->title} jsou {$when}. Je čas doladit přání nebo dárek."
                : "Výročí „{$milestone->title}“ je {$when}.";

            // Claim this date and create all in-app notifications atomically. An edit
            // or a second scheduler run must not deliver an outdated or duplicate title.
            $delivered = DB::transaction(function () use ($milestone, $today, $recipients, $isBirthday, $message): int {
                $claimed = DB::table('relationship_milestones')
                    ->where('id', $milestone->id)->where('gallery_space_id', $milestone->gallery_space_id)
                    ->where('visibility', $milestone->visibility)->where('created_by', $milestone->created_by)
                    ->where('occurred_on', $milestone->occurred_on)->where('remind_annually', true)
                    ->where('updated_at', $milestone->updated_at)->where('last_reminded_on', $milestone->last_reminded_on)
                    ->update(['last_reminded_on' => $today->toDateString(), 'updated_at' => now()]);
                if (! $claimed) {
                    return 0;
                }

                foreach ($recipients as $user) {
                    $user->notify(new GalleryNotification($isBirthday ? 'relationship.birthday' : 'relationship.milestone', $message, TrasyPrototypu::url('x-milniky'), $milestone->icon ?: ($isBirthday ? '🎂' : '❤️')));
                }

                return $recipients->count();
            });
            if ($delivered > 0) {
                $sent += $delivered;
                $pripomenuto++;
            }
        }

        $this->info("Odesláno připomínek osobních dnů: {$sent}.");

        return self::SUCCESS;
    }
}
