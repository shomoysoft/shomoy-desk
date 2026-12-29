<?php

namespace App\Filament\Resources\Documents;

use App\Enums\DocumentCategory;
use App\Filament\Resources\Documents\Pages\ManageDocuments;
use App\Filament\Resources\Shared\DocumentsRelationManager;
use App\Models\Document;
use BackedEnum;
use Filament\Forms\Components\Select;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/** Every file in the system — generated PDFs and uploads — in one searchable list. */
class DocumentResource extends Resource
{
    protected static ?string $model = Document::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedFolderOpen;

    protected static string|UnitEnum|null $navigationGroup = 'Files';

    protected static ?string $recordTitleAttribute = 'title';

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->visibleTo(auth()->user());
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(2)
            ->components([
                Select::make('project_id')
                    ->label('Project')
                    ->relationship('project', 'name', fn (Builder $query, ?Document $record) => $query
                        ->where(fn (Builder $q) => $q->visibleTo(auth()->user())->orWhere('projects.id', $record?->project_id))->latest())
                    ->getOptionLabelFromRecordUsing(fn ($record) => $record->label())
                    ->searchable(['code', 'name'])
                    ->preload()
                    ->live(),
                Select::make('client_id')
                    ->label('Client')
                    ->relationship('client', 'company_name', fn (Builder $query, ?Document $record) => $query
                        ->where(fn (Builder $q) => $q->visibleTo(auth()->user())->orWhere('clients.id', $record?->client_id)))
                    ->searchable()
                    ->preload()
                    ->helperText('Filled from the project automatically.')
                    ->required(fn (Get $get, ?Document $record) => blank($get('project_id')) && ! $record?->lead_id),
                ...DocumentsRelationManager::uploadFields('uploads/'.now()->format('Y')),
            ]);
    }

    public static function table(Table $table): Table
    {
        return DocumentsRelationManager::configureTable($table, showOwner: true)
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['project.client', 'client', 'lead', 'uploader']))
            ->filters([
                SelectFilter::make('category')->options(DocumentCategory::class),
                SelectFilter::make('project_id')->label('Project')->relationship('project', 'name', fn (Builder $query) => $query->visibleTo(auth()->user()))->searchable()->preload(),
                SelectFilter::make('client_id')->label('Client')->relationship('client', 'company_name', fn (Builder $query) => $query->visibleTo(auth()->user()))->searchable()->preload(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageDocuments::route('/'),
        ];
    }
}
