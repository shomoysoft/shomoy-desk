<?php

namespace App\Filament\Resources\Roles;

use App\Enums\PermissionSection;
use App\Filament\Resources\Roles\Pages\ManageRoles;
use App\Models\Role;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/** Admins decide here what each group of employees can see and do. */
class RoleResource extends Resource
{
    protected static ?string $model = Role::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShieldCheck;

    protected static string|UnitEnum|null $navigationGroup = 'System';

    protected static ?int $navigationSort = 2;

    protected static ?string $navigationLabel = 'Roles & Permissions';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                TextInput::make('name')->label('Role name')->placeholder('e.g. Sales, Accounts')
                    ->required()->unique(ignoreRecord: true)->maxLength(255),
                Section::make('What this role can see and do')
                    ->description('Anything left unticked is hidden. Create, Edit and Delete also turn on View.')
                    ->schema(collect(PermissionSection::cases())->map(
                        fn (PermissionSection $section) => CheckboxList::make("permissions.{$section->value}")
                            ->label($section->getLabel())
                            ->helperText($section->description())
                            ->options($section->actions())
                            ->columns(['default' => 2, 'sm' => 4]),
                    )->all()),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->withCount('users'))
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')->label('Role')->searchable()->weight('bold'),
                TextColumn::make('sections')->label('Can see')->badge()->color('gray')->wrap()
                    ->state(fn (Role $record) => $record->visibleSections())
                    ->placeholder('Nothing'),
                TextColumn::make('users_count')->label('Employees')->alignCenter(),
            ])
            ->recordActions([
                EditAction::make()->modalWidth(Width::ThreeExtraLarge),
                DeleteAction::make()
                    ->disabled(fn (Role $record) => $record->users_count > 0)
                    ->tooltip(fn (Role $record) => $record->users_count > 0 ? 'Give its employees another role first' : null),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageRoles::route('/'),
        ];
    }
}
