<?php

namespace App\Filament\Forms;

use App\Enums\LeadSource;
use App\Enums\LeadStage;
use App\Models\Lead;
use App\Services\KnownNumbers;
use Closure;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Support\Collection;

/** The lead form as a whole, and the part of it that belongs to each section of the lead page. */
class LeadFields
{
    /** @return array<int, Component> */
    public static function form(): array
    {
        return [
            Section::make('Business information')->compact()->columns(2)->columnSpanFull()->schema([
                TextInput::make('business_name')->maxLength(255)
                    ->requiredWithout('name')
                    ->validationMessages(['required_without' => 'Add a business name or a contact person.']),
                ...static::business(),
            ]),
            Section::make('Contact information')->compact()->columns(2)->columnSpanFull()->schema([
                TextInput::make('name')->label('Contact person')->maxLength(255)
                    ->requiredWithout('business_name')
                    ->validationMessages(['required_without' => 'Add a contact person or a business name.']),
                ...static::contact(),
            ]),
            Section::make('Other details')->description('WhatsApp, Messenger, website, source and notes')
                ->compact()->columns(2)->collapsible()->collapsed()->columnSpanFull()->schema([
                    ...static::chats(),
                    static::website(),
                    static::source(),
                    static::notes(),
                ]),
            static::assignee()->columnSpanFull(),
        ];
    }

    /** @return array<int, Component> */
    public static function businessSection(Lead $lead): array
    {
        return [
            // The contact person is not in this form, so only a lead without one needs a business name.
            TextInput::make('business_name')->maxLength(255)->required(blank($lead->name)),
            ...static::business(),
            static::website(),
            static::notes(),
        ];
    }

    /** @return array<int, Component> */
    public static function contactSection(Lead $lead): array
    {
        return [
            TextInput::make('name')->label('Contact person')->maxLength(255)->required(blank($lead->business_name)),
            ...static::contact(),
            ...static::chats(),
        ];
    }

    /** The groundwork for a product overview or SRS. @return array<int, Component> */
    public static function requirementsSection(): array
    {
        $examples = [
            'products_services' => 'e.g. Ready-made clothes, tailoring, wholesale orders',
            'current_process' => 'e.g. Writes a cash memo by hand, keeps dues in a khata',
            'current_tools' => 'e.g. Excel for stock, bKash, a Facebook page',
            'problems' => 'e.g. Memos get lost and the daily total is often wrong',
            'required_features' => 'e.g. Print invoices, due reminders, stock report',
            'business_rules' => 'e.g. Buys sheets by KG, sells by KG and SFT; 5% discount above 10,000',
            'technical_notes' => 'e.g. The shop has slow internet and an old barcode printer',
            'observations' => 'Who decides, what we suggest, anything to be careful about',
        ];

        return array_map(fn (string $field) => Textarea::make($field)->label(Lead::REQUIREMENTS[$field])->placeholder($examples[$field])
            ->rows(3)->autosize()->maxLength(10000)->columnSpanFull(), Lead::REQUIREMENT_DETAILS);
    }

    /** @return array<int, Component> */
    public static function statusSection(): array
    {
        return [
            Select::make('stage')->label('Status')->options(LeadStage::class)->required()->native(false)->live(),
            static::lostReason()->visible(fn (Get $get) => in_array($get('stage'), [LeadStage::Lost, LeadStage::Lost->value], true)),
            static::source(),
            static::assignee(),
        ];
    }

    public static function lostReason(): TextInput
    {
        return TextInput::make('lost_reason')->label('Why was it lost? (optional)')->placeholder('e.g. Budget too low')->maxLength(255);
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

    /** @return array<int, Component> */
    private static function business(): array
    {
        return [
            TextInput::make('business_type')->placeholder('e.g. Wholesale shop, travel agency')->maxLength(255),
            static::services(),
            Textarea::make('business_overview')->label(Lead::REQUIREMENTS['business_overview'])
                ->placeholder('e.g. Sells clothes from 2 shops with 6 staff')->rows(3)->maxLength(10000)->columnSpanFull(),
            Textarea::make('solution_needed')->label(Lead::REQUIREMENTS['solution_needed'])
                ->placeholder('e.g. Shop software that works on a phone')->rows(3)->maxLength(10000)->columnSpanFull(),
            TextInput::make('budget')->placeholder('e.g. 50,000–80,000')->maxLength(255),
            TextInput::make('deadline')->label(Lead::REQUIREMENTS['deadline'])->placeholder('e.g. Before Ramadan')->maxLength(255),
        ];
    }

    /** @return array<int, Component> */
    private static function contact(): array
    {
        return [
            // One way to reach the lead is enough. Many Facebook leads have only a Messenger chat.
            static::number('phone')->label('Phone number')->placeholder('01XXXXXXXXX')
                ->requiredWithoutAll(['whatsapp', 'email', 'messenger_url'])
                ->validationMessages(['required_without_all' => 'Add a phone number or another way to reach them, such as an email or a Messenger link.']),
            TextInput::make('email')->email()->maxLength(255),
            static::knownNumber(),
            TextInput::make('address')->maxLength(500),
        ];
    }

    /** Looked up as soon as it is typed. A tick for the previous number does not count for a new one. */
    private static function number(string $name): TextInput
    {
        return TextInput::make($name)->tel()->maxLength(30)
            ->live(onBlur: true)
            ->afterStateUpdated(fn (Set $set) => $set('number_checked', false));
    }

    /** Warns before the same business is added again. Saving needs a tick, because one person can own two businesses. */
    private static function knownNumber(): Group
    {
        $owners = fn (Get $get, ?Lead $record): Collection => KnownNumbers::owners([$get('phone'), $get('whatsapp')], $record);

        return Group::make([
            Callout::make('This number is already in the system')->warning()
                ->description(fn (Get $get, ?Lead $record) => KnownNumbers::describe($owners($get, $record), auth()->user())),
            Checkbox::make('number_checked')->label('I checked: this is a different business, save it anyway')
                ->accepted()
                ->validationMessages(['accepted' => 'This number is already in the system. Tick this only if it is a different business.'])
                ->dehydrated(false),
        ])->visible(fn (Get $get, ?Lead $record) => $owners($get, $record)->isNotEmpty())->columnSpanFull();
    }

    /** @return array<int, Component> */
    private static function chats(): array
    {
        return [
            static::number('whatsapp')->label('WhatsApp number')->placeholder('Same as phone'),
            TextInput::make('messenger_url')->label('Messenger link')->url()->rule('url:http,https')
                ->placeholder('https://m.me/…')->maxLength(255),
        ];
    }

    private static function website(): TextInput
    {
        return TextInput::make('website')->url()->placeholder('https://')->maxLength(255);
    }

    private static function source(): Select
    {
        return Select::make('source')->label('Lead source')->options(LeadSource::class)->default(LeadSource::Facebook)->required()->native(false);
    }

    private static function notes(): Textarea
    {
        return Textarea::make('notes')->label('General notes')->rows(3)->maxLength(10000)->columnSpanFull();
    }

    private static function services(): TagsInput
    {
        return TagsInput::make('interest')->label('Service they need')
            ->suggestions(Lead::SERVICES)
            ->separator(Lead::SERVICE_SEPARATOR)
            ->placeholder('Choose or type a service, then press Enter')
            ->rules([fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                if (mb_strlen(implode(Lead::SERVICE_SEPARATOR, (array) $value)) > 255) {
                    $fail('The services are too long together. Use shorter names.');
                }
            }])
            ->columnSpanFull();
    }
}
