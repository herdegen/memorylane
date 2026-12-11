<?php

namespace App\Services;

use App\Models\DetectedFace;
use App\Models\Media;
use App\Models\Person;
use App\Models\User;
use App\Services\Vision\FaceMatcher;
use Illuminate\Support\Facades\DB;

/**
 * « C'est moi, là » : s'identifier soi-même sur la photo d'un autre la range
 * bien parmi les siennes, mais n'ouvre aucun accès (ni la photo après un
 * départ du cercle, ni l'album partagé avec les personnes identifiées) tant
 * que le propriétaire — ou un autre membre qui l'identifie — n'a pas confirmé.
 */
class SelfTags
{
    /** Sur la photo du seul fait de la personne : n'ouvre rien. */
    public const ONLY = 'only';

    /** Déjà reconnue par le moteur, confirmée par elle seule : sa photo, pas l'album. */
    public const CONFIRMED = 'confirmed';

    private const LIMIT = 12;

    /**
     * Valeur à poser quand $personId est identifiée sur $media par le compte
     * connecté. À calculer AVANT d'écrire l'identification.
     */
    public static function stateFor(Media $media, string $personId, bool $byHuman): ?string
    {
        $existing = DB::table('media_person')->where('media_id', $media->id)->where('person_id', $personId)->first(['self_tag']);
        if (! $byHuman) {
            return $existing?->self_tag;
        }
        $actor = auth()->user();
        if (! $actor instanceof User || $actor->person_id !== $personId || $media->user_id === $actor->id) {
            return null; // identifiée par quelqu'un d'autre, ou sur sa propre photo
        }
        if (! $existing) {
            return self::ONLY;
        }
        if ($existing->self_tag !== null) {
            return $existing->self_tag;
        }
        $faces = DetectedFace::where('media_id', $media->id)->where('person_id', $personId);

        return (clone $faces)->doesntExist() || (clone $faces)->whereNotNull('verified_at')->exists() ? null : self::CONFIRMED;
    }

    /**
     * À confirmer par le propriétaire des photos : seulement quand sa réponse
     * change quelque chose (la personne gagnerait la photo ou un album).
     *
     * @return list<array{media_id: string, person_id: string, name: string, media: Media, albums: list<string>}>
     */
    public function pendingFor(User $owner): array
    {
        $rows = DB::table('media_person as mp')
            ->join('media as m', 'm.id', '=', 'mp.media_id')
            ->join('users as u', 'u.person_id', '=', 'mp.person_id')
            ->where('m.user_id', $owner->id)->whereNull('m.deleted_at')->whereNotNull('mp.self_tag')
            ->orderByDesc('mp.updated_at')->limit(60)
            ->get(['mp.media_id', 'mp.person_id', 'u.id as user_id', 'u.name']);
        if ($rows->isEmpty()) {
            return [];
        }
        $media = Media::with(['conversions', 'albums'])->whereIn('id', $rows->pluck('media_id'))->get()->keyBy('id');
        $users = User::whereIn('id', $rows->pluck('user_id'))->get()->keyBy('id');

        $items = [];
        foreach ($rows as $row) {
            $photo = $media[$row->media_id];
            $user = $users[$row->user_id];
            $albums = $photo->albums->filter(fn ($a) => $a->share_with_tagged && ! $a->isAccessibleBy($user));
            if ($albums->isEmpty() && Media::accessibleBy($user)->whereKey($photo->id)->exists()) {
                continue;
            }
            $items[] = ['media_id' => $photo->id, 'person_id' => $row->person_id, 'name' => $row->name,
                'media' => $photo, 'albums' => $albums->pluck('name')->values()->all()];
            if (count($items) === self::LIMIT) {
                break;
            }
        }

        return $items;
    }

    /** Le propriétaire confirme, ou retire la personne de la photo. */
    public function decide(Media $media, Person $person, bool $confirm): void
    {
        $tag = DB::table('media_person')->where('media_id', $media->id)->where('person_id', $person->id)->whereNotNull('self_tag');
        abort_unless((clone $tag)->exists(), 404);
        if ($confirm) {
            $tag->update(['self_tag' => null, 'updated_at' => now()]);

            return;
        }
        DB::transaction(function () use ($media, $person) {
            $matcher = app(FaceMatcher::class);
            foreach (DetectedFace::where('media_id', $media->id)->where('person_id', $person->id)->get() as $face) {
                $matcher->disassociate($face, 'unmatched');
                $matcher->exclude($face, $person->id, auth()->id());
            }
            $media->people()->detach($person->id);
        });
    }
}
