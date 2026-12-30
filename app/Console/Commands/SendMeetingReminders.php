<?php

namespace App\Console\Commands;

use App\Filament\Resources\Clients\ClientResource;
use App\Filament\Resources\Leads\LeadResource;
use App\Models\Activity;
use App\Models\Lead;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

#[Signature('meetings:remind')]
#[Description('Put a reminder in the bell of the assigned person shortly before a meeting')]
class SendMeetingReminders extends Command
{
    public function handle(): int
    {
        Activity::query()->needsReminder()->with(['lead.assignee', 'client.assignee', 'user'])->orderBy('happened_at')->get()
            ->each(fn (Activity $meeting) => DB::transaction(function () use ($meeting): void {
                // Skipped when it was cancelled, moved or reminded of meanwhile.
                if (Activity::query()->needsReminder()->whereKey($meeting->getKey())->update(['reminded_at' => now()])) {
                    $this->remind($meeting);
                }
            }));

        return self::SUCCESS;
    }

    private function remind(Activity $meeting): void
    {
        $user = $meeting->personToRemind();

        if (! $user) {
            return;
        }

        // Sent right away: there is no queue worker.
        $user->notifyNow($this->notification($meeting, $user)->toDatabase());
    }

    private function notification(Activity $meeting, User $user): Notification
    {
        $business = $meeting->businessFor($user);
        $details = array_filter([$meeting->type->methodLabel(), $business->phone, Str::limit((string) $meeting->agenda, 200)]);

        return Notification::make()
            ->title(e("Meeting at {$meeting->happened_at->format('h:i A')} with {$business->businessName()}"))
            ->body(e(implode(' · ', $details)))
            ->icon('heroicon-o-calendar-days')
            ->iconColor('info')
            ->actions([
                Action::make('open')
                    ->label($business instanceof Lead ? 'Open lead' : 'Open client')
                    ->url(($business instanceof Lead ? LeadResource::class : ClientResource::class)::getUrl('view', ['record' => $business]))
                    ->markAsRead(),
            ]);
    }
}
