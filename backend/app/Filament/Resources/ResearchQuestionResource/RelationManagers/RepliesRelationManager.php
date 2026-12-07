<?php

namespace App\Filament\Resources\ResearchQuestionResource\RelationManagers;

use Filament\Actions\DeleteAction;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/** Ce que la famille a répondu (fiche, accueil « Qui sait ? »). */
class RepliesRelationManager extends RelationManager
{
    protected static string $relationship = 'replies';

    protected static ?string $title = 'Réponses de la famille';

    public function form(Schema $schema): Schema
    {
        return $schema->components([]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('user.name')->label('Qui')->placeholder('—'),
                TextColumn::make('body')->label('Réponse')->wrap(),
                TextColumn::make('created_at')->label('Le')->dateTime('d/m/Y H:i'),
            ])
            ->recordActions([DeleteAction::make()]);
    }
}
