<?php

namespace App\Filament\Forms;

use App\Enums\ActivityType;
use App\Enums\ContactRole;
use App\Models\Activity;
use App\Models\Client;
use App\Models\Contact;
use App\Models\Lead;
use Closure;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/** Form fields for the contacts, interactions and schedules of a lead or client. */
class BusinessFields
{
    /** @return array<int, Component> */
    public static function contact(Lead|Client $business, ?Contact $contact = null): array
    {
        $isPrimary = $contact && $contact->is($business->primaryContact);
        $isLead = $business instanceof Lead;

        return [
            TextInput::make('name')->label('Full name')->required()->maxLength(255),
            TextInput::make('designation')->placeholder('e.g. Operations Manager')->maxLength(255),
            ReachFields::country($business->country),
            ReachFields::number('phone')->label('Phone number')
                // There must be one way to reach the business. A lead may have only WhatsApp, email or Messenger.
                ->required(fn (Get $get) => $get('is_primary')
                    && ! ($isLead && ($business->messenger_url || filled($get('whatsapp')) || filled($get('email')))))
                ->validationMessages(['required' => $isLead
                    ? 'The primary contact needs a phone number, WhatsApp number or email.'
                    : 'The primary contact needs a phone number.']),
            ReachFields::number('whatsapp')->label('WhatsApp number')->placeholder('Same as phone'),
            ReachFields::email(),
            Select::make('role')->label('Contact role')->options(ContactRole::class)->native(false),
            Select::make('preferred_channel')->label('Prefers')->options(ActivityType::channels())->placeholder('No preference')->native(false),
            ReachFields::known($business),
            Textarea::make('notes')->rows(2)->maxLength(10000)->columnSpanFull(),
            Toggle::make('is_primary')->label('Primary contact')->live()
                ->default(! $business->primary_contact_id)
                ->disabled($isPrimary)
                ->helperText($isPrimary ? 'To change this, make another contact the primary one.' : null)
                ->columnSpanFull(),
        ];
    }

    /** Who a meeting is with. A new one starts with the primary contact; one that exists shows only who was recorded. */
    public static function people(Lead|Client|Activity $for, string $name = 'contact_ids'): Select
    {
        $chosen = $for instanceof Activity ? $for->contacts->modelKeys() : array_filter([$for->primary_contact_id]);
        $contacts = ($for instanceof Activity ? $for->possibleContacts() : $for->contacts())
            ->where(fn (Builder $query) => $query->where('is_active', true)->orWhereIn('contacts.id', $chosen))
            ->orderBy('id')->get()
            ->mapWithKeys(fn (Contact $contact) => [$contact->id => $contact->label()])->all();

        return Select::make($name)->label('Contact person')->multiple()->options($contacts)->default($chosen)
            ->placeholder('Primary contact')->native(false)->visible($contacts !== [])->columnSpanFull();
    }

    /** A call, chat or meeting that already took place. @return array<int, Component> */
    public static function interaction(Lead|Client|Activity $for): array
    {
        $interaction = $for instanceof Activity ? $for : null;

        // An older interaction may have a type that can no longer be chosen for new ones.
        $types = ActivityType::interactions() + ($interaction ? [$interaction->type->value => $interaction->type->getLabel()] : []);

        return [
            Select::make('type')->label('How')->options($types)->default(ActivityType::Call->value)->required()->native(false),
            DateTimePicker::make('happened_at')->label('Date and time')->default(fn () => now())->required()->native(false)->seconds(false)
                ->displayFormat('d M Y, h:i A')->maxDate(now()->endOfDay()),
            static::people($for),
            TextInput::make('subject')->label('Title')->placeholder('e.g. Discussed the stock module')->required(! $interaction)->maxLength(255)->columnSpanFull(),
            Textarea::make('description')->label('Notes')->placeholder('What was discussed, what they asked for and what was agreed')
                ->rows(8)->required()->maxLength(10000)->columnSpanFull(),
        ];
    }

    /**
     * The next contact.
     *
     * @param  bool  $optional  Only needed once a date, time or note is filled in
     * @return array<int, Component>
     */
    public static function schedule(Lead|Client|Activity $for, bool $optional = false): array
    {
        $required = fn (Get $get) => ! $optional || filled($get('date')) || filled($get('time')) || filled($get('agenda'));

        return [
            Select::make('method')->label('How')->options(ActivityType::methods())->required($required)->native(false)->columnSpanFull(),
            ...static::futureDateAndTime($required),
            static::people($for),
            Textarea::make('agenda')->label('What for (optional)')->placeholder('e.g. Show the demo, ask about the budget')->rows(2)->maxLength(10000)->columnSpanFull(),
        ];
    }

    /** A call nobody answered, and when to try again. @return array<int, Component> */
    public static function unansweredCall(): array
    {
        return [
            Select::make('type')->label('Called by')->options(ActivityType::attempts())->default(ActivityType::MissedCall->value)->required()->native(false),
            DateTimePicker::make('happened_at')->label('When')->default(fn () => now())->required()->native(false)->seconds(false)
                ->displayFormat('d M Y, h:i A')->maxDate(fn () => now()),
            Section::make('Call again (optional)')->description('The assigned person gets a reminder in the bell 30 minutes before.')
                ->compact()->columns(2)->columnSpanFull()
                ->schema(static::futureDateAndTime(fn (Get $get) => filled($get('date')) || filled($get('time')))),
        ];
    }

    /** @return array<int, Component> */
    private static function futureDateAndTime(Closure $required): array
    {
        return [
            DatePicker::make('date')->required($required)->native(false)->displayFormat('d M Y')->minDate(today()),
            TimePicker::make('time')->required($required)->seconds(false)
                ->rules([fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                    if (filled($get('date')) && static::scheduledAt($get('date'), $value)->isPast()) {
                        $fail('Choose a time in the future.');
                    }
                }]),
        ];
    }

    /** @param  array<string, mixed>  $data  From the schedule fields @return array<string, mixed> Arguments for planSchedule() and reschedule() */
    public static function plannedValues(array $data): array
    {
        return [
            'method' => ActivityType::from($data['method']),
            'at' => static::scheduledAt($data['date'], $data['time']),
            'note' => $data['agenda'] ?? null,
            'contactIds' => $data['contact_ids'] ?? [],
        ];
    }

    public static function scheduledAt(string $date, string $time): Carbon
    {
        return Carbon::parse($date)->setTimeFrom(Carbon::parse($time))->startOfMinute();
    }
}
