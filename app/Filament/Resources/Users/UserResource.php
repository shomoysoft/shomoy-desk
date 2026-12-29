<?php

namespace App\Filament\Resources\Users;

use App\Enums\UserRole;
use App\Filament\Resources\Users\Pages\ManageUsers;
use App\Models\User;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class UserResource extends Resource
{
    protected static ?string $model = User::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    protected static string|UnitEnum|null $navigationGroup = 'System';

    protected static ?int $navigationSort = 1;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(2)
            ->components([
                TextInput::make('name')->required()->maxLength(255),
                TextInput::make('email')->email()->required()->unique(ignoreRecord: true)->maxLength(255),
                TextInput::make('phone')->tel()->maxLength(30),
                Select::make('role')
                    ->label('Account type')
                    ->options(UserRole::class)
                    ->default(UserRole::Staff)
                    ->required()
                    ->native(false)
                    ->live()
                    // Nobody can lock themselves out.
                    ->disabled(fn (?User $record) => (bool) $record?->is(auth()->user()))
                    ->helperText('Admins see everything. Employees see only what their role allows.'),
                Select::make('role_id')
                    ->label('Role')
                    ->relationship('accessRole', 'name')
                    ->preload()
                    ->required()
                    ->native(false)
                    ->visible(fn (Get $get) => in_array($get('role'), [UserRole::Staff, UserRole::Staff->value], true))
                    ->helperText('Set up roles under Roles & Permissions.'),
                TextInput::make('password')
                    ->password()
                    ->revealable()
                    ->required(fn (string $operation) => $operation === 'create')
                    ->dehydrated(fn (?string $state) => filled($state))
                    ->minLength(8)
                    ->helperText(fn (string $operation) => $operation === 'edit' ? 'Leave blank to keep the current password.' : null),
                Toggle::make('is_active')->label('Can sign in')->default(true)->inline(false)
                    ->disabled(fn (?User $record) => (bool) $record?->is(auth()->user())),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('accessRole'))
            ->columns([
                TextColumn::make('name')->searchable()->weight('bold')->description(fn (User $record) => $record->email),
                TextColumn::make('phone')->placeholder('—'),
                TextColumn::make('role')->label('Account type')->badge(),
                TextColumn::make('access')->label('Role')
                    ->state(fn (User $record) => $record->isAdmin() ? 'Full access' : ($record->accessRole?->name ?? 'No access')),
                IconColumn::make('is_active')->label('Active')->boolean(),
                TextColumn::make('created_at')->label('Added')->date('d M Y'),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageUsers::route('/'),
        ];
    }
}
