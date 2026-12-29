<?php

namespace App\Filament\Forms;

use App\Enums\LeadSource;
use App\Models\Lead;
use App\Models\Project;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;

/** Lead form fields shared by quick add, the edit page and the guided call form. */
class LeadFields
{
    /** @return array<int, Component> */
    public static function quick(): array
    {
        return [
            TextInput::make('name')->required()->maxLength(255)->autofocus(),
            TextInput::make('phone')->label('Phone / WhatsApp')->tel()->required()->maxLength(30)->placeholder('01XXXXXXXXX'),
            Select::make('source')->options(LeadSource::class)->default(LeadSource::Facebook)->required()->native(false),
            static::interest(),
            static::followUp()->default(today()),
        ];
    }

    public static function followUp(): DatePicker
    {
        return DatePicker::make('next_follow_up_date')->label('Next follow-up')->native(false)->displayFormat('d M Y');
    }

    /** The guided questions, in the order to ask them. @return array<int, Section> */
    public static function questions(): array
    {
        return [
            Section::make('1. Business')
                ->columns(2)
                ->collapsible()
                ->schema([
                    TextInput::make('business_name')->maxLength(255),
                    TextInput::make('business_type')->placeholder('e.g. Wholesale shop, travel agency')->maxLength(255),
                    TextInput::make('branches')->label('How many branches?')->maxLength(255),
                    TextInput::make('staff_count')->label('How many staff?')->maxLength(255),
                    TextInput::make('software_users')->label('How many will use the software?')->maxLength(255),
                ]),
            Section::make('2. How they work now')
                ->columns(2)
                ->collapsible()
                ->schema([
                    Select::make('current_process')->label('Records are kept in')->options(Lead::PROCESSES)->native(false),
                    TextInput::make('current_software')->placeholder('Name of the software, if any')->maxLength(255),
                ]),
            Section::make('3. Problems')
                ->collapsible()
                ->schema([
                    Textarea::make('problems')->label('What are the 2–3 main things to fix?')->rows(3)->maxLength(10000),
                ]),
            Section::make('4. Needs')
                ->collapsible()
                ->schema([
                    static::interest(),
                    Textarea::make('required_features')->label('Which features are a must?')->rows(4)->maxLength(10000),
                    Textarea::make('reports_used')->label('Which reports do they use or want?')->rows(2)->maxLength(10000),
                ]),
            Section::make('5. Decision')
                ->columns(2)
                ->collapsible()
                ->schema([
                    TextInput::make('budget')->placeholder('e.g. 50,000–80,000')->maxLength(255),
                    TextInput::make('deadline')->placeholder('e.g. Before Ramadan')->maxLength(255),
                    TextInput::make('decision_maker')->label('Who decides?')->maxLength(255)->columnSpanFull(),
                ]),
        ];
    }

    private static function interest(): TextInput
    {
        return TextInput::make('interest')->label('Interested in')
            ->datalist(['AI Automation', ...Project::TYPES])
            ->placeholder('Software, AI automation…')
            ->maxLength(255);
    }
}
