<?php

namespace App\Filament\Resources\Shared;

use App\Models\Activity;
use App\Models\Client;
use App\Models\Lead;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Livewire;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

/** The parts of a profile page that leads and clients have in common. */
class BusinessProfile
{
    /**
     * @param  class-string  $page
     * @param  array<int, Component>  $requirements  Shown above the list of requirements
     * @return array<int, Tab>
     */
    public static function tabs(string $page, array $requirements = []): array
    {
        return [
            Tab::make('Contacts')->icon(Heroicon::OutlinedUsers)
                ->badge(fn (Lead|Client $record) => $record->contacts()->count() ?: null)
                ->schema([static::panel(ContactsRelationManager::class, $page)]),
            static::interactionsTab('Interactions', $page),
            Tab::make('Tasks')->icon(Heroicon::OutlinedClipboardDocumentCheck)
                ->badge(fn (Lead|Client $record) => $record->tasks()->open()->count() ?: null)
                ->badgeColor(fn (Lead|Client $record) => $record->tasks()->overdue()->exists() ? 'danger' : 'primary')
                ->schema([static::panel(TasksRelationManager::class, $page)]),
            static::requirementsTab($page, $requirements),
        ];
    }

    /** @param  class-string  $page */
    public static function interactionsTab(string $label, string $page): Tab
    {
        return Tab::make($label)->icon(Heroicon::OutlinedChatBubbleLeftRight)
            ->badge(fn (Lead|Client $record) => $record->communications()->count() ?: null)
            ->schema([static::panel(InteractionsRelationManager::class, $page)]);
    }

    /**
     * @param  class-string  $page
     * @param  array<int, Component>  $requirements  Shown above the list of requirements
     */
    public static function requirementsTab(string $page, array $requirements = []): Tab
    {
        return Tab::make('Requirements')->icon(Heroicon::OutlinedClipboardDocumentList)
            ->badge(fn (Lead|Client $record) => $record->requirements()->count() ?: null)
            ->schema([...$requirements, static::panel(RequirementsRelationManager::class, $page)]);
    }

    /** A relation manager as the content of a tab. */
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

    /** Where the relationship stands now. @return array<int, TextEntry> */
    public static function relationship(): array
    {
        return [
            TextEntry::make('assignee.name')->label('Assigned person')->placeholder('Nobody'),
            TextEntry::make('contacts_total')->label('Contacts')->state(fn (Lead|Client $record) => $record->contacts()->count()),
            static::lastCommunication(),
            TextEntry::make('next_follow_up')->label('Next follow-up')->placeholder('Nothing planned')->weight('bold')
                ->state(fn (Lead|Client $record) => $record->nextFollowUpAt())
                ->date('d M Y')
                ->color(fn (Lead|Client $record) => $record->nextFollowUpAt()?->isBefore(today()) ? 'danger' : null),
            TextEntry::make('pending_tasks')
                ->state(function (Lead|Client $record) {
                    $overdue = $record->tasks()->overdue()->count();

                    return $record->tasks()->open()->count().($overdue ? " ({$overdue} overdue)" : '');
                })
                ->color(fn (Lead|Client $record) => $record->tasks()->overdue()->exists() ? 'danger' : null),
        ];
    }

    public static function lastCommunication(): TextEntry
    {
        return TextEntry::make('last_communication')->placeholder('Never')
            ->state(fn (Lead|Client $record) => $record->lastContactAt())
            ->dateTime('d M Y, h:i A');
    }

    public static function recentInteractions(): Section
    {
        return Section::make('Recent interactions')
            ->icon(Heroicon::OutlinedChatBubbleLeftRight)
            ->schema([
                RepeatableEntry::make('recent_interactions')
                    ->hiddenLabel()
                    ->placeholder('No interactions yet. Press "Add interaction" after every call, chat or meeting.')
                    ->state(fn (Lead|Client $record) => $record->communications()->with(['user', 'contacts'])->latest('happened_at')->latest('id')->limit(3)->get())
                    ->columns(3)
                    ->schema([
                        TextEntry::make('type')->hiddenLabel()->badge(),
                        TextEntry::make('happened_at')->hiddenLabel()->dateTime('d M Y, h:i A'),
                        TextEntry::make('user.name')->hiddenLabel()->prefix('By ')->placeholder('System')->color('gray'),
                        TextEntry::make('summary')->hiddenLabel()->columnSpanFull()
                            ->state(fn (Activity $record) => $record->title())->weight('bold')
                            ->helperText(fn (Activity $record) => $record->subject ? Str::limit(Str::squish($record->description), 160) : null),
                        TextEntry::make('contacts.name')->hiddenLabel()->icon('heroicon-o-users')->color('primary')->columnSpanFull()
                            ->visible(fn (Activity $record) => $record->contacts->isNotEmpty()),
                    ]),
            ]);
    }

    public static function longText(string $field, string $label): TextEntry
    {
        return TextEntry::make($field)->label($label)->placeholder('—')->columnSpanFull()
            ->formatStateUsing(fn (string $state) => new HtmlString(nl2br(e($state))));
    }
}
