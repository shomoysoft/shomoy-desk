<?php

namespace App\Filament\Resources\Shared;

use App\Enums\ActivityType;
use App\Models\Activity;
use App\Models\Client;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** Timeline of everything that happened on a project / client, newest first. */
class ActivitiesRelationManager extends RelationManager
{
    protected static string $relationship = 'activities';

    protected static ?string $title = 'Timeline';

    public function isReadOnly(): bool
    {
        return false;
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('type')->options(ActivityType::manual())->default(ActivityType::Note->value)->required()->native(false),
            DateTimePicker::make('happened_at')->label('When')->default(now())->required()->native(false)->seconds(false),
            Textarea::make('description')->label('What happened')->rows(3)->required()->columnSpanFull()
                ->placeholder('e.g. Requirements discussed with Mr. Karim over phone'),
        ])->columns(2);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('description')
            ->modifyQueryUsing(fn (Builder $query) => $query->visibleTo(auth()->user())->with(['lead', 'client', 'project.client']))
            ->defaultSort('happened_at', 'desc')
            ->columns([
                TextColumn::make('happened_at')->label('Date')->dateTime('d M Y, h:i A')->sortable()
                    ->description(fn (Activity $record) => $record->happened_at->diffForHumans()),
                TextColumn::make('type')->badge(),
                TextColumn::make('description')->wrap()
                    ->state(fn (Activity $record) => $record->description ?: $record->title())
                    // On a client timeline, show which project the entry belongs to.
                    ->description(fn (Activity $record) => implode(' · ', array_filter([
                        $this->ownerRecord instanceof Client ? $record->project?->code : null,
                        $record->outcome(),
                    ])) ?: null),
                TextColumn::make('user.name')->label('By')->placeholder('System')->toggleable(),
            ])
            ->filters([
                SelectFilter::make('type')->options(ActivityType::class),
            ])
            ->headerActions([
                CreateAction::make()->authorize(fn () => auth()->user()->can('update', $this->ownerRecord))->label('Add note')->icon(Heroicon::OutlinedPencilSquare)->modalHeading('Add to timeline'),
            ])
            ->recordActions([
                DeleteAction::make()->iconButton()->visible(fn (Activity $record) => ! $record->is_planned && in_array($record->type->value, ActivityType::recorded(), true)),
            ])
            ->paginated([10, 25, 50]);
    }
}
