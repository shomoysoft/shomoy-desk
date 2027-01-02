<?php

namespace App\Filament\Resources\Shared;

use App\Filament\Actions\InteractionActions;
use App\Models\Activity;
use App\Models\Client;
use App\Models\Lead;
use App\Models\Requirement;
use App\Support\Country;
use Closure;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Livewire;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

/** The parts of a profile page that leads and clients have in common. */
class BusinessProfile
{
    /**
     * @param  class-string  $page
     * @return array<int, Tab>
     */
    public static function tabs(string $page): array
    {
        return [
            Tab::make('Meetings')->icon(Heroicon::OutlinedChatBubbleLeftRight)
                ->badge(fn (Lead|Client $record) => $record->communications()->count() ?: null)
                ->schema([static::panel(InteractionsRelationManager::class, $page)]),
            Tab::make('Contacts')->icon(Heroicon::OutlinedUsers)
                ->badge(fn (Lead|Client $record) => static::contactCount($record) ?: null)
                ->schema([static::panel(ContactsRelationManager::class, $page)]),
        ];
    }

    /** A relation manager as part of the page. */
    public static function panel(string $manager, string $page): Livewire
    {
        return Livewire::make($manager, fn (Lead|Client $record) => ['ownerRecord' => $record, 'pageClass' => $page])->key($manager);
    }

    public static function primaryContact(): Section
    {
        return Section::make('Primary contact')
            ->icon(Heroicon::OutlinedStar)
            ->columns(2)
            ->schema([
                TextEntry::make('primaryContact.name')->label('Contact person')->weight('bold')->placeholder('—')
                    ->helperText(fn (Lead|Client $record) => $record->primaryContact?->designation),
                TextEntry::make('primaryContact.phone')->label('Phone')->copyable()->placeholder('—')
                    ->url(fn (?string $state) => $state ? "tel:{$state}" : null),
                TextEntry::make('primary_whatsapp')->label('WhatsApp')->color('primary')->placeholder('—')
                    ->state(fn (Lead|Client $record) => $record->primaryContact?->whatsapp ?: $record->primaryContact?->phone)
                    ->url(fn (Lead|Client $record) => $record->primaryContact?->whatsappUrl(), shouldOpenInNewTab: true),
                TextEntry::make('primaryContact.email')->label('Email')->copyable()->placeholder('—')
                    ->url(fn (?string $state) => $state ? "mailto:{$state}" : null),
            ]);
    }

    /** Counted once; refresh() on the record forgets it. */
    private static function contactCount(Lead|Client $record): int
    {
        return $record->contacts_count ?? $record->loadCount('contacts')->contacts_count;
    }

    /** Where the relationship stands now. @return array<int, TextEntry> */
    public static function relationship(): array
    {
        return [
            TextEntry::make('assignee.name')->label('Assigned person')->placeholder('Nobody'),
            TextEntry::make('contacts_total')->label('Contacts')->state(fn (Lead|Client $record) => static::contactCount($record)),
            TextEntry::make('last_communication')->placeholder('Never')
                ->state(fn (Lead|Client $record) => $record->lastContactAt())
                ->dateTime('d M Y, h:i A'),
            TextEntry::make('next_schedule')->label('Next meeting')->placeholder('Nothing planned')->weight('bold')
                ->state(fn (Lead|Client $record) => $record->nextSchedule?->happened_at)
                ->dateTime('d M Y, h:i A'),
        ];
    }

    public static function recentInteractions(): Section
    {
        return Section::make('Latest meeting notes')
            ->icon(Heroicon::OutlinedChatBubbleLeftRight)
            ->schema([
                RepeatableEntry::make('recent_interactions')
                    ->hiddenLabel()
                    ->placeholder('No meeting notes yet.')
                    // Filament asks for this once per field it draws, so it has to be the loaded relation, not a new query.
                    ->state(fn (Lead|Client $record) => $record->recentInteractions)
                    ->columns(3)
                    ->schema([
                        TextEntry::make('type')->hiddenLabel()->badge(),
                        TextEntry::make('happened_at')->hiddenLabel()->dateTime('d M Y, h:i A'),
                        TextEntry::make('user.name')->hiddenLabel()->prefix('By ')->placeholder('System')->color('gray'),
                        TextEntry::make('summary')->hiddenLabel()->columnSpanFull()
                            ->state(fn (Activity $record) => $record->title())->weight('bold')
                            ->suffixAction(InteractionActions::copy()->iconButton()->tooltip('Copy text'))
                            ->helperText(fn (Activity $record) => $record->subject ? Str::limit(Str::squish($record->description), 300) : null),
                        TextEntry::make('contacts.name')->hiddenLabel()->icon('heroicon-o-users')->color('primary')->columnSpanFull()
                            ->visible(fn (Activity $record) => $record->contacts->isNotEmpty()),
                    ]),
            ]);
    }

    /** When we tried to reach them without an answer, and how. A wrong entry can be deleted under Meetings. */
    public static function unansweredCalls(): Section
    {
        return Section::make('Calls without an answer')
            ->icon(Heroicon::OutlinedPhoneXMark)
            ->collapsible()
            ->visible(fn (Lead|Client $record) => $record->unansweredCalls->isNotEmpty())
            ->description(fn (Lead|Client $record) => ($count = $record->openUnansweredCalls()->count())
                ? static::times($count).' since the last contact'
                : 'They answered after these calls')
            ->schema([
                TextEntry::make('unanswered_calls')->hiddenLabel()->listWithLineBreaks()->limitList(10)->expandableLimitedList()
                    ->state(fn (Lead|Client $record) => $record->unansweredCalls->map(fn (Activity $call) => implode(' · ', array_filter([
                        $call->happened_at->format('d M Y, h:i A'), $call->type->triedMethod()->getLabel(), $call->user?->name,
                    ])))->all()),
            ]);
    }

    /** Needs the query scope withUnansweredCalls(). */
    public static function unansweredCallsColumn(): TextColumn
    {
        return TextColumn::make('open_unanswered_calls_count')->label('No answer')->badge()->color('orange')->placeholder('—')->sortable()->toggleable()
            ->state(fn (Lead|Client $record) => $record->open_unanswered_calls_count ? static::times($record->open_unanswered_calls_count) : null)
            ->description(fn (Lead|Client $record) => ($call = $record->latestOpenUnansweredCall)
                ? "{$call->happened_at->format('d M, h:i A')}, {$call->type->triedMethod()->getLabel()}"
                : null);
    }

    /** Everyone who did not answer the last time. @param  Builder<Lead>|Builder<Client>  $query  The records the user can open */
    public static function notAnsweringTab(Builder $query): Tab
    {
        return Tab::make('Not answering')
            ->badge($query->notAnswering()->count() ?: null)
            ->badgeColor('orange')
            ->modifyQueryUsing(fn (Builder $query) => $query->notAnswering());
    }

    private static function times(int $count): string
    {
        return $count.' '.Str::plural('time', $count);
    }

    /** Requirements from before the pages were simplified, to read only. */
    public static function earlierRequirements(): TextEntry
    {
        return TextEntry::make('earlier_requirements')->label('Requirements')->bulleted()->columnSpanFull()
            ->visible(fn (Lead|Client $record) => $record->requirements()->exists())
            ->state(fn (Lead|Client $record) => $record->requirements()->oldest('id')->get()
                ->map(fn (Requirement $requirement) => "{$requirement->title} ({$requirement->status->getLabel()})"
                    .($requirement->description ? ": {$requirement->description}" : '')
                    .($requirement->notes ? " Internal notes: {$requirement->notes}" : ''))
                ->all());
    }

    /** Only the countries that are in the list. @param  Closure(): Builder  $query */
    public static function countryFilter(Closure $query): SelectFilter
    {
        return SelectFilter::make('country')->multiple()
            ->options(fn () => $query()->toBase()->whereNotNull('country')->distinct()->pluck('country')
                ->mapWithKeys(fn (string $code) => [$code => Country::name($code)])->sort()->all());
    }

    public static function longText(string $field, string $label): TextEntry
    {
        return TextEntry::make($field)->label($label)->placeholder('—')->columnSpanFull()
            ->formatStateUsing(fn (string $state) => new HtmlString(nl2br(e($state))));
    }
}
