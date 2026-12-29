<?php

namespace App\Filament\Forms;

use App\Enums\LeadSource;
use App\Models\Lead;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;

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
            static::messenger(),
            static::source()->default(LeadSource::Facebook),
            static::interest(),
            static::followUp('follow_up_date')->label('First follow-up')->default(today())->helperText('Adds a follow-up task on this date.'),
            static::assignee(),
        ];
    }

    /** @return array<int, Component> */
    public static function business(): array
    {
        return [
            static::businessName(),
            TextInput::make('business_type')->placeholder('e.g. Wholesale shop, travel agency')->maxLength(255),
            static::source(),
            static::interest(),
            TextInput::make('website')->url()->placeholder('https://')->maxLength(255)->columnSpanFull(),
            Textarea::make('address')->label('Business location')->rows(2)->maxLength(500)->columnSpanFull(),
            Textarea::make('notes')->label('General notes')->rows(3)->maxLength(10000)->columnSpanFull(),
        ];
    }

    /** The primary contact; everyone else is added under Contacts. @return array<int, Component> */
    public static function primaryContact(): array
    {
        return [
            static::name(),
            static::phone(),
            TextInput::make('whatsapp')->label('WhatsApp number')->tel()->maxLength(30)->placeholder('Same as phone'),
            TextInput::make('email')->email()->maxLength(255),
            static::messenger()->columnSpanFull(),
        ];
    }

    /** What we learn about the business. @return array<int, Component> */
    public static function understanding(): array
    {
        return [
            static::requirement('business_overview', 'e.g. Sells clothes from 2 shops with 6 staff'),
            static::requirement('products_services', 'e.g. Ready-made clothes, tailoring, wholesale orders'),
            static::requirement('current_process', 'e.g. Writes a cash memo by hand, keeps dues in a khata'),
            static::requirement('current_tools', 'e.g. Excel for stock, bKash, a Facebook page'),
            static::requirement('problems', 'e.g. Memos get lost and the daily total is often wrong'),
            static::requirement('solution_needed', 'e.g. Shop software, or an AI assistant that answers Facebook messages'),
            static::requirement('business_rules', 'e.g. Buys sheets by KG, sells by KG and SFT; 5% discount above 10,000'),
            TextInput::make('budget')->placeholder('e.g. 50,000–80,000')->maxLength(255),
            TextInput::make('deadline')->label(Lead::REQUIREMENTS['deadline'])->placeholder('e.g. Before Ramadan')->maxLength(255),
            Section::make('Internal notes')->description('For your team only. Never sent to the client.')
                ->compact()->collapsible()->columnSpanFull()
                ->schema([
                    static::requirement('technical_notes', 'e.g. The shop has slow internet and an old barcode printer'),
                    static::requirement('observations', 'Who decides, what we suggest, anything to be careful about'),
                ]),
        ];
    }

    /** To correct or clear the old text, which is still used in messages and proposals. @return array<int, Component> */
    public static function legacyRequirements(): array
    {
        return [
            static::requirement('required_features', ''),
        ];
    }

    public static function followUp(string $name): DatePicker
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
            ->helperText('Employees see only the leads assigned to them or shared with them.')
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

    /** One way to reach the lead is enough. Many Facebook leads have only a Messenger chat. */
    private static function phone(): TextInput
    {
        return TextInput::make('phone')->label('Phone number')->tel()->maxLength(30)->placeholder('01XXXXXXXXX')
            ->requiredWithoutAll(['whatsapp', 'email', 'messenger_url'])
            ->validationMessages(['required_without_all' => 'Add a phone number or another way to reach them, such as a Messenger link.']);
    }

    private static function messenger(): TextInput
    {
        return TextInput::make('messenger_url')->label('Messenger link')->url()->rule('url:http,https')
            ->placeholder('https://m.me/…')->maxLength(255);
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
