<?php

namespace App\Filament\Pages;

use App\Models\Setting;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/**
 * Company profile, payment details and document defaults printed on every PDF.
 *
 * @property-read Schema $form
 */
class Settings extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    protected static string|UnitEnum|null $navigationGroup = 'System';

    protected static ?int $navigationSort = 2;

    protected static ?string $title = 'Company Settings';

    /** @var array<string, mixed> */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->isAdmin();
    }

    public function mount(): void
    {
        $this->form->fill(array_merge(Setting::DEFAULTS, array_filter(Setting::allCached(), 'filled')));
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                Tabs::make()
                    ->persistTabInQueryString()
                    ->tabs([
                        Tab::make('Company')
                            ->icon(Heroicon::OutlinedBuildingOffice2)
                            ->columns(2)
                            ->schema([
                                TextInput::make('company_name')->required(),
                                TextInput::make('company_tagline')->label('Tagline'),
                                TextInput::make('company_phone')->label('Phone'),
                                TextInput::make('company_email')->label('Email')->email(),
                                TextInput::make('company_website')->label('Website'),
                                ColorPicker::make('brand_color')->label('Document accent colour'),
                                Textarea::make('company_address')->label('Address')->rows(2)->columnSpanFull(),
                                FileUpload::make('logo')
                                    ->image()
                                    ->disk('public')
                                    ->directory('settings')
                                    ->maxSize(2048)
                                    ->helperText('PNG or JPG, shown at the top of proposals, invoices and receipts.'),
                            ]),

                        Tab::make('Payment details')
                            ->icon(Heroicon::OutlinedBanknotes)
                            ->columns(2)
                            ->schema([
                                Textarea::make('bank_details')
                                    ->rows(5)
                                    ->placeholder("Account name: Shomoysoft\nAccount no: 0000000000\nBank: …\nBranch: …\nRouting: …"),
                                Textarea::make('mobile_banking')
                                    ->label('bKash / Nagad')
                                    ->rows(5)
                                    ->placeholder("bKash (Merchant): 01XXXXXXXXX\nNagad: 01XXXXXXXXX"),
                                TextInput::make('payment_due_days')
                                    ->label('Default days until a payment request is due')
                                    ->numeric()
                                    ->minValue(0)
                                    ->required(),
                            ]),

                        Tab::make('Documents')
                            ->icon(Heroicon::OutlinedDocumentText)
                            ->columns(2)
                            ->schema([
                                TextInput::make('signatory_name')->helperText('Printed under the signature line.'),
                                TextInput::make('signatory_title')->label('Signatory title'),
                                Textarea::make('proposal_terms')->label('Default proposal terms & conditions')->rows(6)->columnSpanFull(),
                                Textarea::make('invoice_terms')->label('Note printed on payment requests')->rows(3)->columnSpanFull(),
                            ]),
                    ]),
            ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                ->livewireSubmitHandler('save')
                ->footer([
                    Actions::make([
                        Action::make('save')->label('Save settings')->submit('save')->keyBindings(['mod+s']),
                    ]),
                ]),
        ]);
    }

    public function save(): void
    {
        Setting::put($this->form->getState());

        Notification::make()->title('Settings saved')->success()->send();
    }
}
