<?php

namespace App\Filament\Forms;

use App\Enums\ActivityType;
use App\Enums\ContactRole;
use App\Enums\InteractionDirection;
use App\Enums\PermissionSection;
use App\Enums\Priority;
use App\Enums\RequirementStatus;
use App\Enums\TaskStatus;
use App\Models\Activity;
use App\Models\Client;
use App\Models\Contact;
use App\Models\Lead;
use App\Models\Requirement;
use App\Models\Task;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;

/** Form fields for the contacts, interactions, tasks and requirements of a lead or client. */
class BusinessFields
{
    /** @return array<int, Component> */
    public static function contact(Lead|Client $business, ?Contact $contact = null): array
    {
        $isPrimary = $contact && $contact->is($business->primaryContact);

        return [
            ...static::newContact($business),
            Select::make('role')->label('Contact role')->options(ContactRole::class)->native(false),
            Select::make('preferred_channel')->label('Prefers')->options(ActivityType::channels())->placeholder('No preference')->native(false),
            Textarea::make('notes')->rows(2)->maxLength(10000)->columnSpanFull(),
            Toggle::make('is_primary')->label('Primary contact')->live()
                ->default(! $business->primary_contact_id)
                ->disabled($isPrimary)
                ->helperText($isPrimary ? 'To change this, make another contact the primary one.' : null)
                ->columnSpanFull(),
        ];
    }

    /** Just enough to add someone while recording a conversation. @return array<int, Component> */
    public static function newContact(Lead|Client|null $business = null): array
    {
        $isLead = $business instanceof Lead;

        return [
            TextInput::make('name')->label('Full name')->required()->maxLength(255),
            TextInput::make('designation')->placeholder('e.g. Operations Manager')->maxLength(255),
            TextInput::make('phone')->label('Phone number')->tel()->maxLength(30)
                // There must be one way to reach the business. A lead may have only WhatsApp, email or Messenger.
                ->required(fn (Get $get) => $get('is_primary')
                    && ! ($isLead && ($business->messenger_url || filled($get('whatsapp')) || filled($get('email')))))
                ->validationMessages(['required' => $isLead
                    ? 'The primary contact needs a phone number, WhatsApp number or email.'
                    : 'The primary contact needs a phone number.']),
            TextInput::make('whatsapp')->label('WhatsApp number')->tel()->maxLength(30)->placeholder('Same as phone'),
            TextInput::make('email')->email()->maxLength(255),
        ];
    }

    /** @return array<int, Component> */
    public static function interaction(Lead|Client $business, ?Activity $interaction = null): array
    {
        return [
            Select::make('type')->label('Communication type')->options(ActivityType::manual())->required()->native(false)->live(),
            DateTimePicker::make('happened_at')->label('Date and time')->required()->native(false)->seconds(false)
                ->displayFormat('d M Y, h:i A')->maxDate(now()->endOfDay()),
            static::contactPeople($business, $interaction),
            // With a lead the form stays short, and these are under More details.
            ...($business instanceof Lead ? [] : static::subjectAndDirection()),
            Textarea::make('description')->label($business instanceof Lead ? 'Short summary' : 'Discussion details')->rows(4)->required()->maxLength(10000)->columnSpanFull(),
            TextInput::make('next_action')->label('Next action')->placeholder('e.g. Send demo video')->maxLength(500)->columnSpanFull(),
        ];
    }

    /** A meeting that is still to come. @return array<int, Component> */
    public static function meeting(Lead|Client $business, ?Activity $meeting = null): array
    {
        return [
            TextInput::make('subject')->label('What is it about?')->placeholder('e.g. Demo of the stock module')->required()->maxLength(240)->columnSpanFull(),
            Select::make('type')->label('Kind of meeting')->options(ActivityType::meetings())->default(ActivityType::Meeting->value)->required()->native(false),
            DateTimePicker::make('happened_at')->label('Date and time')->required()->native(false)->seconds(false)
                ->displayFormat('d M Y, h:i A')
                // Correcting the agenda of a meeting that has started must stay possible.
                ->minDate($meeting ? null : now()),
            static::contactPeople($business, $meeting),
            ...($business instanceof Lead ? [static::staff($business, $meeting)] : []),
            Textarea::make('agenda')->placeholder('What to show, ask and decide')->rows(5)->maxLength(10000)->columnSpanFull()
                ->hintAction(Action::make('addOpenQuestions')->label('Add the open questions')
                    ->visible($business instanceof Lead && $business->questions()->open()->exists())
                    ->action(fn (Get $get, Set $set) => $set('agenda', trim($get('agenda')."\n".collect($business->openQuestionLines())
                        ->map(fn (string $line) => "• {$line}")->implode("\n"))))),
        ];
    }

    private static function contactPeople(Lead|Client $business, ?Activity $interaction): Select
    {
        return Select::make('contact_ids')->label('Contact persons')->multiple()->searchable()
            ->options(fn () => static::contactOptions($business, $interaction?->contacts()->pluck('contacts.id')->all() ?? []))
            ->createOptionForm(static::newContact())
            ->createOptionModalHeading('New contact')
            ->createOptionUsing(fn (array $data) => $business->contacts()->create($data)->getKey())
            ->helperText('Everyone who takes part. Press + to add someone new.')
            ->columnSpanFull();
    }

    /** Only colleagues who can open the lead, so being invited never means being locked out. */
    private static function staff(Lead $lead, ?Activity $interaction): Select
    {
        return Select::make('staff_ids')->label('Our team')->multiple()->searchable()->columnSpanFull()
            ->options(fn () => User::where('is_active', true)->with('accessRole')->get()
                ->filter(fn (User $user) => $user->hasPermission(PermissionSection::Leads) && $lead->isVisibleTo($user))
                ->merge($interaction?->staff()->get() ?? [])
                ->sortBy('name')->pluck('name', 'id'))
            ->helperText('Share the lead with a colleague first if you miss someone here.');
    }

    /** @return array<int, Component> */
    private static function subjectAndDirection(): array
    {
        return [
            TextInput::make('subject')->placeholder('e.g. Inventory calculation')->maxLength(255),
            Select::make('direction')->options(InteractionDirection::class)->native(false)
                ->visible(fn (Get $get) => (bool) static::type($get('type'))?->hasDirection()),
        ];
    }

    /** The parts of an interaction that are not always needed. */
    public static function interactionDetails(Lead|Client $business, ?Activity $interaction = null): Section
    {
        return Section::make($business instanceof Lead ? 'More details' : 'Questions, decisions and attachments')
            ->collapsible()
            ->collapsed(! $interaction?->client_notes && ! $interaction?->our_questions && ! $interaction?->decisions)
            ->columnSpanFull()
            ->schema([
                ...($business instanceof Lead ? [
                    ...static::subjectAndDirection(),
                    static::staff($business, $interaction)
                        ->visible(fn (Get $get) => array_key_exists(static::type($get('type'))?->value ?? '', ActivityType::meetings())),
                ] : []),
                Textarea::make('client_notes')->label('Questions and concerns of the client')->rows(2)->maxLength(10000),
                Textarea::make('our_questions')->label('Questions we asked')->rows(2)->maxLength(10000),
                Textarea::make('decisions')->label('Decisions and agreements')->rows(2)->maxLength(10000),
                FilesUpload::make($business->storageFolder())->label('Attachments'),
            ]);
    }

    /** @return array<int, Component> */
    public static function task(Lead|Client $business, ?Task $task = null): array
    {
        return [
            TextInput::make('title')->label('What needs to be done')->placeholder('e.g. Ask for the inventory records')
                ->required()->maxLength(255)->columnSpanFull(),
            DateTimePicker::make('due_at')->label('Due')->required()->native(false)->seconds(false)->displayFormat('d M Y, h:i A')
                ->default(now()->addDay()->setTime(17, 0)),
            Select::make('assigned_to')->label('Assigned to')->required()->searchable()
                ->options(fn () => User::where('is_active', true)->orWhere('id', $task?->assigned_to)->orderBy('name')->pluck('name', 'id'))
                ->default(auth()->id()),
            static::priority(),
            Select::make('status')->options(TaskStatus::class)->default(TaskStatus::Pending)->required()->native(false)->live(),
            Textarea::make('description')->rows(3)->maxLength(10000)->columnSpanFull(),
            static::contactPerson($business, $task?->contact_id),
            static::interactionSelect($business)->label('Related interaction'),
            static::completionNotes(),
        ];
    }

    public static function completionNotes(): Textarea
    {
        return Textarea::make('completion_notes')->rows(3)->maxLength(10000)->columnSpanFull()
            ->placeholder('What was the result?')
            ->visible(fn (Get $get) => in_array($get('status'), [TaskStatus::Completed, TaskStatus::Completed->value], true));
    }

    /**
     * With a lead, adding one stays short and the rest is under More details when editing.
     *
     * @return array<int, Component>
     */
    public static function requirement(Lead|Client $business, ?Requirement $requirement = null): array
    {
        $isLead = $business instanceof Lead;
        $isQuick = $isLead && ! $requirement;
        $details = [
            TextInput::make('category')->datalist(Requirement::CATEGORIES)->maxLength(255),
            static::contactPerson($business, $requirement?->contact_id)->label('Told by'),
            static::interactionSelect($business)->label('Source interaction')->columnSpanFull(),
            ...($isLead ? [
                Select::make('lead_question_id')->label('From question')->searchable()->columnSpanFull()
                    ->options(fn () => $business->questions()->pluck('text', 'id')),
            ] : []),
            Textarea::make('notes')->label('Internal notes')->rows(2)->maxLength(10000)->columnSpanFull(),
        ];

        return [
            TextInput::make('title')->label('What should the software do?')->placeholder('e.g. Track remaining sheet material after cutting')
                ->validationAttribute('title')->required()->maxLength(255)->columnSpanFull(),
            Textarea::make('description')->rows(3)->maxLength(10000)->columnSpanFull(),
            static::priority()->when($isQuick, fn (Select $field) => $field->options(
                static::labels([Priority::Low, Priority::Medium, Priority::High]),
            )->default(Priority::Medium->value)),
            Select::make('status')->required()->native(false)
                ->options($isQuick ? static::labels(RequirementStatus::discovery()) : RequirementStatus::class)
                ->default(RequirementStatus::New->value),
            ...match (true) {
                $isQuick => [],
                $isLead => [Section::make('More details')->compact()->collapsible()->collapsed()->columns(2)->columnSpanFull()->schema($details)],
                default => $details,
            },
        ];
    }

    /** @param  array<int, Priority|RequirementStatus>  $cases @return array<string, string> */
    private static function labels(array $cases): array
    {
        return collect($cases)->mapWithKeys(fn (Priority|RequirementStatus $case) => [$case->value => $case->getLabel()])->all();
    }

    public static function type(ActivityType|string|null $type): ?ActivityType
    {
        return is_string($type) ? ActivityType::tryFrom($type) : $type;
    }

    private static function priority(): Select
    {
        return Select::make('priority')->options(Priority::class)->default(Priority::Medium)->required()->native(false);
    }

    private static function contactPerson(Lead|Client $business, ?int $selected): Select
    {
        return Select::make('contact_id')->label('Related contact')->searchable()
            ->options(fn () => static::contactOptions($business, array_filter([$selected])));
    }

    public static function interactionSelect(Lead|Client $business): Select
    {
        return Select::make('activity_id')->searchable()
            ->options(fn () => $business->communications()->latest('happened_at')->get()
                ->mapWithKeys(fn (Activity $interaction) => [$interaction->id => $interaction->happened_at->format('d M Y').' · '.$interaction->title()]));
    }

    /**
     * Active contacts, and those already chosen even when they are inactive now.
     *
     * @param  array<int, int>  $selected
     * @return array<int, string>
     */
    private static function contactOptions(Lead|Client $business, array $selected = []): array
    {
        return $business->contacts()->active()->get()
            ->merge(Contact::findMany($selected))
            ->sortBy('name')
            ->mapWithKeys(fn (Contact $contact) => [$contact->id => $contact->label()])
            ->all();
    }
}
