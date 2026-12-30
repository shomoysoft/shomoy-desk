<?php

namespace App\Filament\Pages;

use App\Models\Lead;
use App\Models\Question;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\UnorderedList;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/** Habits and questions for talking to leads, kept here so anyone can re-read them. */
class CallGuide extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedLightBulb;

    protected static string|UnitEnum|null $navigationGroup = 'CRM';

    protected static ?int $navigationSort = 3;

    protected static ?string $title = 'Call Guide';

    protected ?string $subheading = 'Read this before you start calling.';

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->can('viewAny', Lead::class);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('1. Write it down during the call')
                ->icon(Heroicon::OutlinedPencilSquare)
                ->schema([
                    Text::make('Open the lead and press "Start meeting". The questions are ready, and every answer is saved as you write. If you talked elsewhere, use "Write meeting notes" on the Meetings tab within five minutes.'),
                ]),
            Section::make('2. Never end a call without a next date')
                ->icon(Heroicon::OutlinedCalendarDays)
                ->schema([
                    Text::make('Agree the date with the client before you hang up and fill in "Next meeting". The lead is then listed under Upcoming and shows on the dashboard.'),
                ]),
            Section::make('Questions to ask')
                ->icon(Heroicon::OutlinedQuestionMarkCircle)
                ->schema([
                    Text::make('These open next to the lead when you press "Start meeting". Admins change them under "Question Bank".'),
                    UnorderedList::make(fn () => Question::active()->orderBy('id')->pluck('text')->all())->columns(1),
                ]),
            Section::make('Papers to ask for')
                ->icon(Heroicon::OutlinedPaperClip)
                ->schema([
                    Text::make('Ask for photos of the cash memo, invoice, daily or monthly report, stock register and due list. Upload them on the Documents tab of the lead.'),
                ]),
        ]);
    }
}
