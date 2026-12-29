<?php

namespace App\Filament\Forms;

use App\Enums\ActivityType;
use App\Enums\LeadSource;
use App\Models\Lead;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;

/** Lead form fields shared by the edit page and the quick actions. */
class LeadFields
{
    /** @return array<int, Component> */
    public static function quick(): array
    {
        return [
            static::name()->autofocus(),
            static::businessName(),
            static::phone(),
            static::source()->default(LeadSource::Facebook),
            static::interest(),
            static::followUp()->default(today()),
            static::assignee(),
        ];
    }

    /** @return array<int, Component> */
    public static function profile(): array
    {
        return [
            static::name(),
            static::businessName(),
            static::phone(),
            TextInput::make('whatsapp')->label('WhatsApp number')->tel()->maxLength(30)->placeholder('Same as phone'),
            TextInput::make('email')->email()->maxLength(255),
            TextInput::make('business_type')->placeholder('e.g. Wholesale shop, travel agency')->maxLength(255),
            static::source(),
            static::interest(),
            Textarea::make('address')->label('Business location')->rows(2)->maxLength(500)->columnSpanFull(),
            Textarea::make('notes')->label('General notes')->rows(3)->maxLength(10000)->columnSpanFull(),
        ];
    }

    /** @return array<int, Component> */
    public static function requirements(): array
    {
        return [
            static::requirement('business_overview', 'e.g. Sells clothes from 2 shops with 6 staff'),
            static::requirement('current_process', 'e.g. Writes a cash memo by hand, keeps dues in a khata'),
            static::requirement('problems', 'e.g. Memos get lost and the daily total is often wrong'),
            static::requirement('solution_needed', 'e.g. Shop software, or an AI assistant that answers Facebook messages'),
            static::requirement('required_features', 'e.g. Print invoices, track stock, see dues'),
            TextInput::make('budget')->placeholder('e.g. 50,000–80,000')->maxLength(255),
            TextInput::make('deadline')->label(Lead::REQUIREMENTS['deadline'])->placeholder('e.g. Before Ramadan')->maxLength(255),
            static::requirement('observations', 'Who decides, what we suggest, anything to be careful about')
                ->helperText('For your team only. Never sent to the client.'),
        ];
    }

    /** One communication record, without its follow-up date. @return array<int, Component> */
    public static function communication(): array
    {
        return [
            Select::make('type')->label('Communication type')->options(ActivityType::manual())->required()->native(false),
            DateTimePicker::make('happened_at')->label('Date and time')->required()->native(false)->seconds(false)
                ->displayFormat('d M Y, h:i A')->maxDate(now()->endOfDay()),
            Textarea::make('description')->label('Discussion summary')->rows(3)->required()->maxLength(10000)->columnSpanFull(),
            Textarea::make('client_notes')->label('Client requirements or concerns')->rows(2)->maxLength(10000)->columnSpanFull(),
            TextInput::make('next_action')->label('Agreed next action')->placeholder('e.g. Send demo video')->maxLength(500)->columnSpanFull(),
        ];
    }

    public static function followUp(string $name = 'next_follow_up_date'): DatePicker
    {
        return DatePicker::make($name)->label('Follow-up date')->native(false)->displayFormat('d M Y');
    }

    /** Admins hand out leads; an employee's own leads are assigned to them automatically. */
    public static function assignee(): Select
    {
        return Select::make('assigned_to')->label('Assigned person')
            ->relationship('assignee', 'name')
            ->searchable()
            ->preload()
            ->helperText('Employees see only the leads assigned to them.')
            ->visible(fn () => auth()->user()->isAdmin());
    }

    private static function requirement(string $field, string $placeholder): Textarea
    {
        return Textarea::make($field)->label(Lead::REQUIREMENTS[$field])->placeholder($placeholder)
            ->rows(3)->maxLength(10000)->columnSpanFull();
    }

    private static function name(): TextInput
    {
        return TextInput::make('name')->label('Contact person')->required()->maxLength(255);
    }

    private static function businessName(): TextInput
    {
        return TextInput::make('business_name')->label('Business / company name')->maxLength(255);
    }

    private static function phone(): TextInput
    {
        return TextInput::make('phone')->label('Phone number')->tel()->required()->maxLength(30)->placeholder('01XXXXXXXXX');
    }

    private static function source(): Select
    {
        return Select::make('source')->label('Lead source')->options(LeadSource::class)->required()->native(false);
    }

    private static function interest(): TextInput
    {
        return TextInput::make('interest')->label('Interested service')
            ->datalist(Lead::SERVICES)
            ->placeholder('Web Application, AI Solution…')
            ->maxLength(255);
    }
}
