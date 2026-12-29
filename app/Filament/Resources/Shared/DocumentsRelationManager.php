<?php

namespace App\Filament\Resources\Shared;

use App\Enums\DocumentCategory;
use App\Models\Client;
use App\Models\Document;
use App\Models\Project;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Documents of a project or a client: generated PDFs and uploaded files. */
class DocumentsRelationManager extends RelationManager
{
    protected static string $relationship = 'documents';

    public function isReadOnly(): bool
    {
        return false;
    }

    public static function getBadge(Model $ownerRecord, string $pageClass): ?string
    {
        return (string) $ownerRecord->documents()->visibleTo(auth()->user())->count() ?: null;
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->columns(2)
            ->components(static::uploadFields($this->uploadDirectory()));
    }

    /** @return array<int, Component> */
    public static function uploadFields(string|\Closure $directory): array
    {
        return [
            TextInput::make('title')->required()->maxLength(255)->placeholder('e.g. Signed agreement, Client logo'),
            Select::make('category')
                ->options(DocumentCategory::class)
                ->default(DocumentCategory::ProjectDocument)
                ->required()
                ->native(false),
            TextInput::make('description')->maxLength(1000)->columnSpanFull(),
            FileUpload::make('file_path')
                ->label('File')
                ->disk(Document::DISK)
                ->directory($directory)
                ->visibility('private')
                ->preserveFilenames()
                ->storeFileNamesIn('file_name')
                ->maxSize(25600)
                ->downloadable()
                ->required()
                ->columnSpanFull(),
        ];
    }

    private function uploadDirectory(): string
    {
        return match (true) {
            $this->ownerRecord instanceof Project => $this->ownerRecord->storageFolder().'/uploads',
            $this->ownerRecord instanceof Client => 'clients/'.$this->ownerRecord->getKey(),
            default => 'uploads',
        };
    }

    public function table(Table $table): Table
    {
        return static::configureTable($table)
            ->headerActions([
                CreateAction::make()->label('Upload document')->icon(Heroicon::OutlinedArrowUpTray),
            ]);
    }

    /** Columns and actions shared with the global Documents resource. */
    public static function configureTable(Table $table, bool $showOwner = false): Table
    {
        return $table
            ->recordTitleAttribute('title')
            ->modifyQueryUsing(fn (Builder $query) => $query->visibleTo(auth()->user())->with(['lead', 'client', 'project.client']))
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('title')
                    ->searchable()
                    ->weight('bold')
                    ->icon(fn (Document $record) => $record->isGenerated() ? Heroicon::OutlinedDocumentText : Heroicon::OutlinedPaperClip)
                    ->description(fn (Document $record) => $record->file_name)
                    ->url(fn (Document $record) => $record->viewUrl(), shouldOpenInNewTab: true),
                TextColumn::make('category')->badge(),
                TextColumn::make('description')->placeholder('—')->wrap()->searchable()->toggleable(),
                TextColumn::make('project.code')->label('Project')->placeholder('—')->visible($showOwner)
                    ->description(fn (Document $record) => $record->client?->company_name ?? ($record->lead ? "Lead: {$record->lead->label()}" : null)),
                TextColumn::make('size')->formatStateUsing(fn (Document $record) => $record->humanSize())->toggleable(),
                TextColumn::make('uploader.name')->label('By')->placeholder('System')->toggleable(),
                TextColumn::make('created_at')->label('Added')->since()->sortable()
                    ->tooltip(fn (Document $record) => $record->created_at->format('d M Y, h:i A')),
            ])
            ->filters([
                SelectFilter::make('category')->options(DocumentCategory::class),
            ])
            ->recordActions([
                Action::make('download')
                    ->icon(Heroicon::OutlinedArrowDownTray)
                    ->color('gray')
                    ->iconButton()
                    ->tooltip('Download')
                    ->url(fn (Document $record) => $record->downloadUrl()),
                EditAction::make()->iconButton()->visible(fn (Document $record) => ! $record->isGenerated()),
                DeleteAction::make()->iconButton(),
            ]);
    }
}
