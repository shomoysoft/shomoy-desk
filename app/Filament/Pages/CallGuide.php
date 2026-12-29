<?php

namespace App\Filament\Pages;

use App\Models\Lead;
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
                    Text::make('Open the lead and press "Add interaction" while you talk. If you can\'t, fill it in within five minutes of hanging up.'),
                ]),
            Section::make('2. Send a WhatsApp summary afterwards')
                ->icon(Heroicon::OutlinedChatBubbleLeftRight)
                ->schema([
                    Text::make('Press "WhatsApp summary" on the lead. It writes what we understood and which papers are missing. The client can correct mistakes, and you get a written record.'),
                ]),
            Section::make('3. Never end a call without a next follow-up date')
                ->icon(Heroicon::OutlinedCalendarDays)
                ->schema([
                    Text::make('Agree the date with the client before you hang up. The lead then shows up under "Lead follow-ups" on the dashboard.'),
                ]),
            Section::make('Questions to ask')
                ->icon(Heroicon::OutlinedQuestionMarkCircle)
                ->schema([
                    UnorderedList::make([
                        'What does the business do? How many branches and staff?',
                        'How does a normal day work: who writes what, and where?',
                        'Are records kept on paper, in Excel or in other software?',
                        'What goes wrong or takes too much time?',
                        'If this worked well, what would be different?',
                        'Which reports do you use or want?',
                        'What is the budget, and when do you need it?',
                        'Who makes the final decision?',
                    ])->columns(1),
                ]),
            Section::make('Papers to ask for')
                ->icon(Heroicon::OutlinedPaperClip)
                ->schema([
                    Text::make('Ask for photos of the cash memo, invoice, daily or monthly report, stock register and due list. Add them to the document checklist so you can see what is still missing.'),
                ]),
        ]);
    }
}
