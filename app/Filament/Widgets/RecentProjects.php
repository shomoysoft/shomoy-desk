<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\Projects\ProjectResource;
use App\Models\Project;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

class RecentProjects extends TableWidget
{
    protected static ?int $sort = 4;

    protected int|string|array $columnSpan = 1;

    protected static ?string $heading = 'Recent projects';

    public static function canView(): bool
    {
        return (bool) auth()->user()?->can('viewAny', Project::class);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(ProjectResource::getEloquentQuery()->with('client')->latest()->limit(6))
            ->paginated(false)
            ->emptyStateHeading('No projects yet')
            ->columns([
                TextColumn::make('name')->label('Project')->weight('bold')->wrap()
                    ->description(fn (Project $record) => "{$record->code} · {$record->client->company_name}"),
                TextColumn::make('status')->badge(),
                TextColumn::make('total_value')->label('Value')->numeric(0)->prefix('৳')
                    ->visible(fn () => auth()->user()->canSeeMoney()),
            ])
            ->recordUrl(fn (Project $record) => ProjectResource::getUrl('view', ['record' => $record]));
    }
}
