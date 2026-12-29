<?php

namespace App\Filament\Forms;

use App\Models\Project;
use Filament\Forms\Components\Select;
use Illuminate\Database\Eloquent\Builder;

/** Searchable project picker showing "PRJ-2026-001 — Name · Client". Pre-fills from ?project_id=. */
class ProjectSelect
{
    public static function make(string $name = 'project_id'): Select
    {
        return Select::make($name)
            ->label('Project')
            ->relationship('project', 'name', fn (Builder $query) => $query->visibleTo(auth()->user())->with('client')->latest())
            ->getOptionLabelFromRecordUsing(fn (Project $record) => "{$record->label()} · {$record->client->company_name}")
            ->searchable(['code', 'name'])
            ->preload()
            ->required()
            ->live()
            ->default(fn () => request()->integer('project_id') ?: null);
    }
}
