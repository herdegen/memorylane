<?php

namespace App\Services;

use App\Models\Album;
use App\Models\BranchShare;
use App\Models\Media;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Albums intelligents : le contenu est calculé à partir de règles
 * (personnes, tag, année ou période, type de média — combinées en ET) et
 * matérialisé dans le pivot album_media. Tout le reste de l'app (page album,
 * diaporama, partage) fonctionne ainsi sans changement.
 *
 * Le recalcul ne touche qu'aux photos venues des règles
 * (album_media.added_by_rules) : un ajout à la main reste, et une photo
 * retirée à la main (album_smart_exclusions) ne revient pas.
 *
 * Confidentialité : un album partagé ne prend que des photos que son public
 * voit déjà (cf. applyAudience) ; un album privé prend toutes les photos du
 * propriétaire.
 */
class SmartAlbumService
{
    /** Album privé : toutes les photos du propriétaire. */
    public const AUDIENCE_PRIVATE = 'private';

    /** Partagé avec des cercles, des comptes ou une branche : photos déjà partagées avec eux. */
    public const AUDIENCE_SHARED = 'shared';

    /**
     * Partagé par un lien anonyme ou avec les personnes identifiées : public
     * impossible à connaître d'avance → plus aucun ajout automatique.
     */
    public const AUDIENCE_FROZEN = 'frozen';

    /**
     * Règles ramenées à leur forme canonique, sans les critères vides :
     * person_ids (liste, toutes ensemble sur la photo), tag_id, year,
     * year_from, year_to, type. L'ancien person_id (une seule personne) est
     * fondu dans person_ids.
     */
    public static function normalizeRules(?array $rules): array
    {
        $rules ??= [];

        $personIds = collect($rules['person_ids'] ?? [])
            ->push($rules['person_id'] ?? null)
            ->filter(fn ($id) => is_string($id) && $id !== '')
            ->unique()
            ->values()
            ->all();

        $int = fn ($v) => is_numeric($v) ? (int) $v : null;

        return array_filter([
            'person_ids' => $personIds,
            'tag_id' => $int($rules['tag_id'] ?? null),
            'year' => $int($rules['year'] ?? null),
            'year_from' => $int($rules['year_from'] ?? null),
            'year_to' => $int($rules['year_to'] ?? null),
            'type' => ($rules['type'] ?? null) ?: null,
        ], fn ($v) => $v !== null && $v !== []);
    }

    /** Au moins un vrai critère ? (sinon l'album prendrait TOUTES les photos). */
    public static function hasCriteria(?array $rules): bool
    {
        return static::normalizeRules($rules) !== [];
    }

    /**
     * Recalcule le contenu d'un album intelligent : ajoute les photos qui
     * correspondent (hors exclusions et photos déjà présentes), retire celles
     * ajoutées par les règles qui ne correspondent plus. Les ajouts à la main
     * ne sont jamais retirés.
     */
    public function refresh(Album $album): void
    {
        if (! $album->is_smart) {
            return;
        }

        // Défense en profondeur : sans critère, aucun filtre — l'album
        // prendrait toutes les photos du propriétaire. On ne fait rien.
        if (! static::hasCriteria($album->smart_rules)) {
            Log::warning('SmartAlbumService: album intelligent sans critère ignoré', ['album_id' => $album->id]);

            return;
        }

        $matching = $this->matchingQuery($album->smart_rules, $album->user_id, $album);

        // À ajouter : correspond, pas encore dans l'album, pas retiré à la main.
        $toAttach = (clone $matching)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('album_media as am')
                ->whereColumn('am.media_id', 'media.id')->where('am.album_id', $album->id))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('album_smart_exclusions as ex')
                ->whereColumn('ex.media_id', 'media.id')->where('ex.album_id', $album->id))
            ->orderBy('taken_at')
            ->orderBy('uploaded_at')
            ->pluck('media.id');

        // À retirer : venues des règles et qui ne correspondent plus.
        $toDetach = DB::table('album_media')
            ->where('album_id', $album->id)
            ->where('added_by_rules', true)
            ->whereNotIn('media_id', (clone $matching)->select('media.id'))
            ->pluck('media_id');

        if ($toDetach->isNotEmpty()) {
            $album->media()->detach($toDetach->all());
        }

        if ($toAttach->isNotEmpty()) {
            $order = (int) (DB::table('album_media')->where('album_id', $album->id)->max('order') ?? 0);
            foreach ($toAttach->chunk(1000) as $chunk) {
                $album->media()->attach(
                    $chunk->values()->mapWithKeys(fn ($id) => [$id => ['order' => ++$order, 'added_by_rules' => true]])->all()
                );
            }
        }

        if ($toAttach->isEmpty() && $toDetach->isEmpty()) {
            $this->fixCover($album, $toDetach);

            return;
        }

        app(AlbumDating::class)->syncMedia([...$toAttach, ...$toDetach]);
        $this->fixCover($album, $toDetach);

        Log::info('SmartAlbumService: Refreshed', [
            'album_id' => $album->id,
            'attached' => $toAttach->count(),
            'detached' => $toDetach->count(),
        ]);
    }

    /**
     * L'album cesse d'être intelligent : ses photos venues des règles
     * deviennent des photos ordinaires (« garder »), ou sont retirées
     * (« retirer »). Renvoie le nombre de photos retirées.
     */
    public function leaveSmart(Album $album, bool $removeAutomatic): int
    {
        if (! $removeAutomatic) {
            DB::table('album_media')->where('album_id', $album->id)->update(['added_by_rules' => false]);

            return 0;
        }

        $auto = DB::table('album_media')
            ->where('album_id', $album->id)
            ->where('added_by_rules', true)
            ->pluck('media_id');

        if ($auto->isNotEmpty()) {
            $album->media()->detach($auto->all());
            app(AlbumDating::class)->syncMedia($auto->all());
            $this->fixCover($album, $auto);
        }

        return $auto->count();
    }

    /**
     * Aperçu avant d'enregistrer : nombre de médias que contiendrait l'album
     * avec ces règles (médias des règles hors exclusions + ajouts à la main
     * déjà présents), et le public qui borne le choix.
     *
     * @return array{count: int, audience: string}
     */
    public function preview(array $rules, User $owner, ?Album $album = null): array
    {
        $audience = $this->audienceOf($album);

        if (! static::hasCriteria($rules)) {
            return ['count' => 0, 'audience' => $audience];
        }

        $query = $this->matchingQuery($rules, $album?->user_id ?? $owner->id, $album);
        if ($album) {
            $query->whereNotExists(fn ($q) => $q->selectRaw('1')->from('album_smart_exclusions as ex')
                ->whereColumn('ex.media_id', 'media.id')->where('ex.album_id', $album->id));
        }
        $ids = $query->pluck('media.id');

        if ($album) {
            $manual = Media::query()
                ->whereIn('id', DB::table('album_media')->where('album_id', $album->id)
                    ->where('added_by_rules', false)->select('media_id'))
                ->pluck('id');
            $ids = $ids->merge($manual)->unique();
        }

        return ['count' => $ids->count(), 'audience' => $audience];
    }

    /**
     * Recalcule tous les albums intelligents (planifié quotidiennement).
     */
    public function refreshAll(): int
    {
        $count = 0;

        Album::where('is_smart', true)->each(function (Album $album) use (&$count) {
            $this->refresh($album);
            $count++;
        });

        return $count;
    }

    /**
     * Qui voit l'album, du point de vue du remplissage automatique.
     * Quand plusieurs partages se cumulent, le plus prudent l'emporte.
     */
    public function audienceOf(?Album $album): string
    {
        if (! $album || ! $album->exists) {
            return self::AUDIENCE_PRIVATE;
        }

        // Lien anonyme (n'importe qui) ou personnes identifiées (un public qui
        // dépend des photos ajoutées elles-mêmes) : impossible à borner.
        if ($album->share_token || $album->share_with_tagged) {
            return self::AUDIENCE_FROZEN;
        }

        $shared = DB::table('album_household')->where('album_id', $album->id)->exists()
            || DB::table('album_access')->where('album_id', $album->id)->exists()
            || DB::table('branch_shares')->where('shareable_type', BranchShare::ALBUM)->where('shareable_id', $album->id)->exists();

        return $shared ? self::AUDIENCE_SHARED : self::AUDIENCE_PRIVATE;
    }

    /**
     * Médias du propriétaire correspondant aux règles (combinées en ET),
     * bornés au public de l'album.
     */
    protected function matchingQuery(?array $rules, ?string $userId, ?Album $album = null)
    {
        $rules = static::normalizeRules($rules);

        // Un album intelligent ne pioche que dans les médias de son propriétaire.
        // … sans les vidéos découpées : leurs clips les remplacent.
        $query = Media::query()->where('media.user_id', $userId)->withoutClipSources();

        // Plusieurs personnes : toutes ensemble sur la photo.
        foreach ($rules['person_ids'] ?? [] as $personId) {
            $query->whereHas('people', fn ($q) => $q->where('people.id', $personId));
        }

        if (! empty($rules['tag_id'])) {
            $query->whereHas('tags', fn ($q) => $q->where('tags.id', $rules['tag_id']));
        }

        if (! empty($rules['year'])) {
            $query->whereRaw('EXTRACT(YEAR FROM taken_at) = ?', [$rules['year']]);
        }
        if (! empty($rules['year_from'])) {
            $query->whereRaw('EXTRACT(YEAR FROM taken_at) >= ?', [$rules['year_from']]);
        }
        if (! empty($rules['year_to'])) {
            $query->whereRaw('EXTRACT(YEAR FROM taken_at) <= ?', [$rules['year_to']]);
        }

        if (! empty($rules['type'])) {
            $query->where('type', $rules['type']);
        }

        if ($album) {
            $this->applyAudience($query, $album);
        }

        return $query;
    }

    /**
     * Un album partagé ne prend que des photos que TOUT son public voit déjà
     * (sinon l'album ouvrirait des photos privées du propriétaire) :
     *  - chaque cercle de l'album : photo déjà partagée avec ce cercle ;
     *  - chaque compte invité à l'album : photo déjà partagée avec un cercle
     *    dont il est membre ;
     *  - chaque branche de l'arbre : photo déjà partagée avec cette branche ;
     *  - lien anonyme ou personnes identifiées : aucune nouvelle photo (seules
     *    restent celles déjà dans l'album, tant qu'elles correspondent).
     * Album privé : aucune borne.
     */
    protected function applyAudience($query, Album $album): void
    {
        $audience = $this->audienceOf($album);

        if ($audience === self::AUDIENCE_PRIVATE) {
            return;
        }

        if ($audience === self::AUDIENCE_FROZEN) {
            $query->whereIn('media.id', DB::table('album_media')->where('album_id', $album->id)->select('media_id'));

            return;
        }

        foreach (DB::table('album_household')->where('album_id', $album->id)->pluck('household_id') as $householdId) {
            $query->whereExists(fn ($q) => $q->selectRaw('1')->from('household_media as hm')
                ->whereColumn('hm.media_id', 'media.id')
                ->where('hm.household_id', $householdId));
        }

        foreach (DB::table('album_access')->where('album_id', $album->id)->pluck('user_id') as $userId) {
            $query->whereExists(fn ($q) => $q->selectRaw('1')->from('household_media as hm')
                ->join('household_user as hu', 'hu.household_id', '=', 'hm.household_id')
                ->whereColumn('hm.media_id', 'media.id')
                ->where('hu.user_id', $userId));
        }

        $branches = DB::table('branch_shares')
            ->where('shareable_type', BranchShare::ALBUM)
            ->where('shareable_id', $album->id)
            ->get(['person_id', 'include_spouses']);
        foreach ($branches as $branch) {
            $query->whereExists(fn ($q) => $q->selectRaw('1')->from('branch_shares as bs')
                ->where('bs.shareable_type', BranchShare::MEDIA)
                ->whereColumn('bs.shareable_id', 'media.id')
                ->where('bs.person_id', $branch->person_id)
                // Branche de l'album avec conjoints : la photo doit l'être aussi.
                ->when($branch->include_spouses, fn ($w) => $w->where('bs.include_spouses', true)));
        }
    }

    /** Couverture retirée ou absente : le premier média de l'album. */
    protected function fixCover(Album $album, Collection $detached): void
    {
        if ($album->cover_media_id && ! $detached->contains($album->cover_media_id)) {
            return;
        }

        $first = $album->media()->first();
        if ($album->cover_media_id !== $first?->id) {
            $album->update(['cover_media_id' => $first?->id]);
        }
    }
}
