<?php

namespace App\Filament\Resources\Leads\RelationManagers;

use App\Enums\ActivityType;
use App\Filament\Forms\LeadFields;
use App\Models\Activity;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Grid;
use Filament\Tables\Columns\Layout\Split;
use Filament\Tables\Columns\Layout\Stack;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\On;

/** Every conversation with the lead as a timeline, newest first. */
#[On('lead-updated')]
class CommunicationsRelationManager extends RelationManager
{
    protected static string $relationship = 'activities';

    protected static ?string $title = 'Communications';

    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        $isManual = fn (Activity $record) => array_key_exists($record->type->value, ActivityType::manual());

        return $table
            ->modelLabel('communication')
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['user', 'lead']))
            ->defaultSort(fn (Builder $query) => $query->latest('happened_at')->latest('id'))
            ->emptyStateHeading('No communications yet')
            ->emptyStateDescription('Press "Add communication" above after every call, chat or meeting.')
            ->columns([
                Split::make([
                    Stack::make([
                        TextColumn::make('type')->badge(),
                        TextColumn::make('happened_at')->dateTime('d M Y, h:i A'),
                        TextColumn::make('user.name')->color('gray')->placeholder('System'),
                    ])->space(1)->grow(false),
                    Stack::make([
                        static::text('description')->weight('medium'),
                        static::text('client_notes', 'Client: '),
                        static::text('next_action', 'Next: '),
                        TextColumn::make('follow_up_date')->date('d M Y')->prefix('Follow-up: ')->color('primary'),
                    ])->space(1),
                ])->from('md'),
            ])
            ->filters([
                SelectFilter::make('show')
                    ->options(['all' => 'Everything, with status changes and uploads'])
                    ->placeholder('Communications only')
                    ->query(fn (Builder $query, array $data) => ($data['value'] ?? null) === 'all'
                        ? $query
                        : $query->whereIn('type', array_keys(ActivityType::manual()))),
            ])
            ->recordActions([
                EditAction::make()->iconButton()
                    ->visible($isManual)
                    ->schema(fn () => [Grid::make(2)->schema([...LeadFields::communication(), LeadFields::followUp('follow_up_date')])])
                    ->after(fn () => $this->dispatch('lead-updated')),
                DeleteAction::make()->iconButton()->visible($isManual)
                    ->after(fn () => $this->dispatch('lead-updated')),
            ])
            ->paginated([10, 25, 50]);
    }

    private static function text(string $field, string $prefix = ''): TextColumn
    {
        return TextColumn::make($field)->wrap()
            ->formatStateUsing(fn (string $state) => new HtmlString(e($prefix).nl2br(e($state))));
    }
}
