<?php

namespace App\Filament\Resources\Questions;

use App\Enums\QuestionCategory;
use App\Filament\Resources\Questions\Pages\ManageQuestions;
use App\Models\Question;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use UnitEnum;

/** The question bank: what to ask during a call, kept by admins. */
class QuestionResource extends Resource
{
    protected static ?string $model = Question::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedQuestionMarkCircle;

    protected static string|UnitEnum|null $navigationGroup = 'CRM';

    protected static ?int $navigationSort = 4;

    protected static ?string $navigationLabel = 'Question Bank';

    protected static ?string $pluralModelLabel = 'question bank';

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Textarea::make('text')->label('Question')->placeholder('e.g. How do you calculate waste?')->required()->rows(2)->maxLength(2000),
            Select::make('category')->options(QuestionCategory::class)->default(QuestionCategory::General)->required()->native(false),
            Textarea::make('purpose')->label('Hint for the caller')->placeholder('Optional, shown under the question')->rows(2)->maxLength(2000),
            Toggle::make('is_active')->label('Active')->default(true)->helperText('Only active questions show during a call.'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('text')
            ->defaultSort('id')
            ->columns([
                TextColumn::make('text')->label('Question')->weight('bold')->wrap()->searchable()
                    ->description(fn (Question $record) => $record->purpose),
                TextColumn::make('category')->badge()->color('gray')->sortable(),
                TextColumn::make('is_active')->label('Status')->badge()
                    ->formatStateUsing(fn (bool $state) => $state ? 'Active' : 'Inactive')
                    ->color(fn (bool $state) => $state ? 'success' : 'gray'),
            ])
            ->filters([
                SelectFilter::make('category')->options(QuestionCategory::class),
                TernaryFilter::make('is_active')->label('Status')->trueLabel('Active')->falseLabel('Inactive'),
            ])
            ->recordActions([
                EditAction::make()->iconButton(),
                DeleteAction::make()->iconButton(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageQuestions::route('/'),
        ];
    }
}
