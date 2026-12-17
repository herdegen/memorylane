<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ResearchQuestionResource\Pages\CreateResearchQuestion;
use App\Filament\Resources\ResearchQuestionResource\Pages\EditResearchQuestion;
use App\Filament\Resources\ResearchQuestionResource\Pages\ListResearchQuestions;
use App\Filament\Support\UnaccentSearch;
use App\Models\Media;
use App\Models\ResearchQuestion;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

/**
 * Questions de recherche : ce que les archives ne tranchent pas, à poser à
 * la famille. Côté admin pour l'instant ; chaque question garde les fiches
 * et les documents qui la concernent.
 */
class ResearchQuestionResource extends Resource
{
    use \App\Filament\Concerns\NeedsPermission;

    public const PERMISSION = 'admin.research';

    protected static ?string $model = ResearchQuestion::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-question-mark-circle';

    protected static ?string $navigationLabel = 'Questions de recherche';

    protected static ?string $modelLabel = 'question de recherche';

    protected static ?string $pluralModelLabel = 'questions de recherche';

    public static function getNavigationBadge(): ?string
    {
        $open = static::getEloquentQuery()->where('status', 'open')->count();

        return $open > 0 ? (string) $open : null;
    }

    /** Rôle paramétrable : les questions sur des fiches qu'il voit. */
    public static function getEloquentQuery(): \Illuminate\Database\Eloquent\Builder
    {
        return parent::getEloquentQuery()->when(static::scopedUser(), fn ($q, $user) => $q
            ->whereDoesntHave('people', fn ($p) => $p->whereNotIn('people.id', \App\Models\Person::visibleTo($user)->select('people.id'))));
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('question')->label('Question')->required()->maxLength(500)->columnSpanFull(),
            Textarea::make('details')->label('Ce qu’on sait, d’où vient le doute')->rows(5)->columnSpanFull(),
            Select::make('people')->label('Fiches concernées')
                ->relationship('people', 'name', modifyQueryUsing: fn ($query) => $query->when(static::scopedUser(), fn ($q, $user) => $q->visibleTo($user)))->multiple()->searchable()->preload(false),
            Select::make('media')->label('Documents et photos')
                ->relationship('media', 'title', modifyQueryUsing: fn ($query) => $query->when(static::scopedUser(), fn ($q, $user) => $q->accessibleBy($user)))->multiple()->searchable(['title', 'original_name'])
                ->getOptionLabelFromRecordUsing(fn (Media $m) => $m->title ?: $m->original_name),
            Select::make('status')->label('État')->options(ResearchQuestion::STATUSES)->default('open')->required(),
            Textarea::make('answer')->label('Réponse')->rows(3)->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('question')->label('Question')->wrap()
                    ->searchable(query: UnaccentSearch::columns(['question', 'details', 'answer'])),
                TextColumn::make('people.name')->label('Fiches')->badge()->limitList(3)->expandableLimitedList(),
                TextColumn::make('media_count')->label('Documents')->counts('media'),
                TextColumn::make('replies_count')->label('Réponses')->counts('replies')->badge()->color(fn ($state) => $state ? 'success' : 'gray'),
                TextColumn::make('status')->label('État')->badge()
                    ->formatStateUsing(fn (string $state) => ResearchQuestion::STATUSES[$state] ?? $state)
                    ->color(fn (string $state) => match ($state) { 'open' => 'warning', 'answered' => 'success', default => 'gray' }),
                TextColumn::make('created_at')->label('Posée le')->date('d/m/Y')->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')->label('État')->options(ResearchQuestion::STATUSES)->default('open'),
            ])
            ->recordActions([EditAction::make()]);
    }

    public static function getRelations(): array
    {
        return [ResearchQuestionResource\RelationManagers\RepliesRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListResearchQuestions::route('/'),
            'create' => CreateResearchQuestion::route('/create'),
            'edit' => EditResearchQuestion::route('/{record}/edit'),
        ];
    }
}
