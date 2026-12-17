<?php

namespace App\Filament\Resources;

use App\Filament\Resources\DisputedFaceResource\Pages\ListDisputedFaces;
use App\Models\DetectedFace;
use App\Models\Person;
use App\Services\Vision\DisputedFaceResolver;
use App\Services\Vision\FaceMatcher;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Identifications existantes qu'InsightFace remet en question (non confirmées
 * par un humain) : ressemble plus à une autre personne, à personne, ou âge
 * estimé incompatible. Confirmer, remplacer par la suggestion ou retirer.
 */
class DisputedFaceResource extends Resource
{
    use \App\Filament\Concerns\NeedsPermission;

    public const PERMISSION = 'admin.faces';

    protected static ?string $model = DetectedFace::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-question-mark-circle';

    protected static ?string $navigationLabel = 'Identifications à vérifier';

    protected static string|\UnitEnum|null $navigationGroup = 'Nettoyage';

    protected static ?string $modelLabel = 'identification à vérifier';

    protected static ?string $pluralModelLabel = 'identifications à vérifier';

    protected static ?string $breadcrumb = 'Identifications à vérifier';

    private const REASONS = [
        'noface' => 'Visage non reconnu (profil, dos, caché…)',
        'other' => 'Ressemble plus à quelqu\'un d\'autre',
        'unlike' => 'Ne ressemble pas à la personne',
        'age' => 'Âge estimé incompatible',
    ];

    public static function getEloquentQuery(): Builder
    {
        // Ids triés du désaccord le plus franc au plus faible.
        $ids = collect(app(DisputedFaceResolver::class)->analysis())->sortByDesc('strength')->keys()->all();

        return parent::getEloquentQuery()
            // Rôle paramétrable : seulement les visages des photos qu'il voit.
            ->when(static::scopedUser(), fn (Builder $q, $user) => $q->whereHas('media', fn ($m) => $m->accessibleBy($user)))
            // … et dont la personne identifiée est une fiche qu'il voit.
            ->when(static::scopedUser(), fn (Builder $q, $user) => $q->where(fn ($w) => $w->whereNull('detected_faces.person_id')->orWhereIn('detected_faces.person_id', Person::visibleTo($user)->select('people.id'))))
            ->whereIn('detected_faces.id', $ids ?: ['00000000-0000-0000-0000-000000000000'])
            ->when($ids, fn ($q) => $q->orderByRaw('array_position(?::uuid[], detected_faces.id)', ['{'.implode(',', $ids).'}']))
            ->with(['person:id,name', 'media:id,original_name,taken_at']);
    }

    public static function getNavigationBadge(): ?string
    {
        // Rôle paramétrable : compte seulement ce qu'il voit.
        $n = static::scopedUser() ? static::getEloquentQuery()->count() : count(app(DisputedFaceResolver::class)->analysis());

        return $n > 0 ? (string) $n : null;
    }

    private static function row(DetectedFace $r): ?array
    {
        return app(DisputedFaceResolver::class)->analysis()[$r->id] ?? null;
    }

    private static function suggested(DetectedFace $r): ?Person
    {
        $pid = self::row($r)['best_person'] ?? null;
        $person = $pid ? Person::find($pid) : null;

        // Rôle paramétrable : jamais une fiche qu'il ne voit pas.
        return $person && (! ($user = static::scopedUser()) || $person->isVisibleTo($user)) ? $person : null;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->paginated([25, 50, 100])
            ->columns([
                ImageColumn::make('crop')
                    ->label('')
                    ->getStateUsing(fn (DetectedFace $r) => url("/vision/faces/{$r->id}/crop"))
                    ->height(64)->square(),
                TextColumn::make('person.name')->label('Identifié comme')->wrap()
                    ->description(fn (DetectedFace $r) => $r->media?->original_name.($r->media?->taken_at ? ' · '.$r->media->taken_at->format('Y') : '')),
                TextColumn::make('reason')->label('Pourquoi')
                    ->getStateUsing(fn (DetectedFace $r) => self::REASONS[self::row($r)['reason'] ?? ''] ?? '')
                    ->description(function (DetectedFace $r) {
                        $row = self::row($r);
                        if (($row['reason'] ?? null) === 'noface') {
                            return 'Pas de visage net dans ce cadre';
                        }
                        if (($row['reason'] ?? null) === 'age') {
                            return 'Écart de '.abs($row['age_gap']).' ans (âge estimé '.$r->age_estimate.' ans)';
                        }

                        return ($p = self::suggested($r)) ? 'InsightFace : '.$p->name : null;
                    })
                    ->badge()->color('warning')->wrap(),
            ])
            ->filters([
                SelectFilter::make('reason')->label('Motif')->options(self::REASONS)
                    ->query(function (Builder $query, array $data) {
                        if (! $data['value']) {
                            return $query;
                        }
                        $ids = collect(app(DisputedFaceResolver::class)->analysis())->where('reason', $data['value'])->keys()->all();

                        return $query->whereIn('detected_faces.id', $ids ?: ['00000000-0000-0000-0000-000000000000']);
                    }),
            ])
            ->recordActions([
                Action::make('confirm')
                    ->label('Confirmer')
                    ->tooltip(fn (DetectedFace $r) => 'C\'est bien '.$r->person?->name)
                    ->icon('heroicon-o-check')->color('success')
                    ->action(function (DetectedFace $record) {
                        $record->forceFill(['verified_at' => now()])->save();
                        Notification::make()->title('Identification confirmée')->success()->send();
                    }),
                Action::make('replace')
                    ->label(fn (DetectedFace $r) => ($p = self::suggested($r)) ? 'Plutôt '.strtok($p->name, ' ') : 'Remplacer')
                    ->icon('heroicon-o-arrow-path')->color('primary')
                    ->visible(fn (DetectedFace $r) => self::suggested($r) !== null && (self::row($r)['reason'] ?? null) !== 'noface')
                    ->requiresConfirmation()
                    ->modalDescription(fn (DetectedFace $r) => 'Le visage sera associé à '.self::suggested($r)?->name.' (garde-fous de date et de doublon appliqués).')
                    ->action(function (DetectedFace $record) {
                        $person = self::suggested($record);
                        try {
                            app(FaceMatcher::class)->applyMatch($record, $person->id, verified: true);
                            Notification::make()->title('Associé à '.$person->name)->success()->send();
                        } catch (ValidationException $e) {
                            Notification::make()->title(collect($e->errors())->flatten()->first())->danger()->send();
                        }
                    }),
                Action::make('tagOnly')
                    ->label('Tag seul')->icon('heroicon-o-tag')->color('gray')
                    ->tooltip(fn (DetectedFace $r) => 'C\'est bien '.$r->person?->name.' (de dos, caché…) : reste sur la photo, sans cadre pour la reconnaissance')
                    ->action(function (DetectedFace $record) {
                        app(FaceMatcher::class)->keepTagOnly($record);
                        Notification::make()->title('Gardé sur la photo, cadre retiré')->success()->send();
                    }),
                Action::make('remove')
                    ->label('Retirer')->icon('heroicon-o-x-mark')->color('gray')
                    ->tooltip('Ce n\'est pas cette personne : nom retiré (cadre masqué s\'il n\'y a pas de visage net)')
                    ->action(function (DetectedFace $record) {
                        self::remove($record);
                        Notification::make()->title('Identification retirée')->success()->send();
                    }),
                Action::make('open')->label('Photo')->icon('heroicon-o-eye')->color('gray')
                    ->url(fn (DetectedFace $r) => '/media/'.$r->media_id)->openUrlInNewTab(),
            ])
            ->toolbarActions([
                BulkAction::make('confirmAll')
                    ->label('Confirmer la sélection')->icon('heroicon-o-check')->color('success')
                    ->requiresConfirmation()
                    ->action(function (Collection $records) {
                        $records->each(fn (DetectedFace $f) => $f->forceFill(['verified_at' => now()])->save());
                        Notification::make()->title($records->count().' identification(s) confirmée(s)')->success()->send();
                    })
                    ->deselectRecordsAfterCompletion(),
                BulkAction::make('tagOnlyAll')
                    ->label('Tag seul')->icon('heroicon-o-tag')->color('gray')
                    ->requiresConfirmation()
                    ->modalDescription('Les personnes restent sur leurs photos, mais ces cadres (de dos, cachés, flous…) sont retirés de la reconnaissance et des quêtes.')
                    ->action(function (Collection $records) {
                        $records->each(fn (DetectedFace $f) => app(FaceMatcher::class)->keepTagOnly($f));
                        Notification::make()->title($records->count().' gardé(s) sur la photo, cadre retiré')->success()->send();
                    })
                    ->deselectRecordsAfterCompletion(),
                BulkAction::make('removeAll')
                    ->label('Retirer la sélection')->icon('heroicon-o-x-mark')->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription('Les noms sont retirés de ces visages. Sans visage net, le cadre est masqué ; sinon il reste « inconnu », ré-identifiable à la main.')
                    ->action(function (Collection $records) {
                        $records->each(fn (DetectedFace $f) => self::remove($f));
                        Notification::make()->title($records->count().' identification(s) retirée(s)')->success()->send();
                    })
                    ->deselectRecordsAfterCompletion(),
                BulkAction::make('replaceAll')
                    ->label('Appliquer les « Plutôt … »')->icon('heroicon-o-arrow-path')->color('primary')
                    ->requiresConfirmation()
                    ->modalDescription('Chaque visage sélectionné est associé à la personne suggérée par InsightFace (garde-fous de date et de doublon appliqués). Les lignes sans suggestion sont ignorées.')
                    ->action(function (Collection $records) {
                        // Suggestions relevées AVANT d'appliquer : chaque
                        // association relance l'analyse en cache.
                        $targets = $records->mapWithKeys(fn (DetectedFace $f) => [$f->id => (self::row($f)['reason'] ?? null) !== 'noface' ? self::suggested($f) : null]);
                        $done = 0;
                        $skipped = [];
                        foreach ($records as $face) {
                            if (! $person = $targets[$face->id]) {
                                continue;
                            }
                            try {
                                app(FaceMatcher::class)->applyMatch($face, $person->id, verified: true);
                                $done++;
                            } catch (ValidationException $e) {
                                $skipped[] = collect($e->errors())->flatten()->first();
                            }
                        }
                        Notification::make()
                            ->title($done.' visage(s) réassocié(s)'.($skipped ? ', '.count($skipped).' refusé(s)' : ''))
                            ->body($skipped ? implode("\n", array_unique($skipped)) : null)
                            ->{$skipped ? 'warning' : 'success'}()->send();
                    })
                    ->deselectRecordsAfterCompletion(),
            ]);
    }

    /** Retire le nom ; sans visage net, le cadre ne sert à rien : masqué. */
    private static function remove(DetectedFace $face): void
    {
        $noface = (self::row($face)['reason'] ?? null) === 'noface';
        app(FaceMatcher::class)->disassociate($face, $noface ? 'dismissed' : FaceMatcher::REJECTED_STATUS);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return ['index' => ListDisputedFaces::route('/')];
    }
}
