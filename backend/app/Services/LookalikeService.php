<?php

namespace App\Services;

use App\Models\DetectedFace;
use App\Models\Household;
use App\Models\Media;
use App\Models\Person;
use App\Models\User;
use App\Services\Vision\FaceMatcher;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * « Qui ressemble à qui ? » (accueil) : chaque jour, une personne de la
 * famille et les membres qui lui ressemblent le plus.
 *
 * Visage contre visage, les ressemblances fortes entre personnes différentes
 * sont surtout du bruit (photo floue, erreur d'identification). On compare
 * donc des CENTRES : la moyenne des empreintes normées des visages fiables
 * d'une personne, renormée. Entre centres, les plus proches sont des frères,
 * sœurs, parents et enfants (mesuré sur la prod, 2026-12).
 *
 * Fiabilité : visages confirmés à la main d'abord ; les identifications
 * automatiques ne servent que si la personne a trop peu de visages vérifiés.
 * Seuls comptent les fiches du contexte courant et les médias que le lecteur
 * peut voir (la corbeille est exclue par Media::accessibleBy).
 *
 * Les scores absolus restent bas : la note affichée est RELATIVE à la
 * famille (sa meilleure paire = « très ressemblant »), jamais le pourcentage
 * de reconnaissance.
 */
class LookalikeService
{
    /** Note minimale d'un sosie retenu (au seuil de distance). */
    private const NOTE_FLOOR = 0.25;

    /** Visages présélectionnés de chaque côté pour la paire de photos. */
    private const PAIR_SHORTLIST = 40;

    /** Visage pris en compte dans un centre : côté minimal en pixels, détection minimale. */
    private const CENTRE_MIN_PX = 60;

    private const CENTRE_MIN_CONFIDENCE = 0.6;

    /** Centre rogné : part des visages gardés à chaque tour, nombre de tours. */
    private const TRIM_KEEP = 0.7;

    private const TRIM_ROUNDS = 2;

    /** Visage montré dans le jeu : grand, net, plutôt de face (largeur / hauteur). */
    private const SHOW_MIN_PX = 90;

    private const SHOW_MIN_CONFIDENCE = 0.7;

    private const SHOW_MIN_RATIO = 0.62;

    private const SHOW_MAX_RATIO = 1.05;

    /** Cycles remontés pour éviter la même personne deux jours de suite. */
    private const ROTATION_LOOKBACK = 8;

    public function __construct(
        private FaceMatcher $matcher,
        private GenealogyService $genealogy,
    ) {}

    /** Réglage actif, et seulement avec le moteur InsightFace (seuils calibrés pour lui). */
    public function enabled(): bool
    {
        return (bool) config('memorylane.lookalike.enabled') && $this->matcher->engine() === 'insightface';
    }

    /** La carte a-t-elle un sens pour ce compte ? (réglage, monde « famille »). */
    public function availableFor(User $user): bool
    {
        return $this->enabled()
            && ! $user->isGuest()
            && $user->canSeeFamilyDirectory()
            && $user->mode() !== Household::KIND_FRIENDS;
    }

    /**
     * Carte du jour prête à afficher, ou null (réglage coupé, aucun candidat).
     * Le choix (ids, distances) est en cache pour la journée, par cercle et
     * par compte — chacun ne voit pas les mêmes photos ; la présentation
     * (noms, portraits, liens traduits) est refaite à chaque affichage.
     */
    public function forDashboard(User $user, ?CarbonInterface $day = null): ?array
    {
        if (! $this->availableFor($user)) {
            return null;
        }
        $day ??= now();
        $key = sprintf('lookalike:%s:%s:%s', $this->circleKey($user), $user->id, $day->toDateString());
        $plan = Cache::remember($key, $day->copy()->endOfDay()->addHour(), fn () => $this->plan($user, $day) ?? false);

        return $plan ? $this->render($user, $plan) : null;
    }

    /**
     * Ce qu'il faut pour choisir : centres, voisins sous le seuil, meilleure
     * paire de la famille. Calculé une fois (la commande d'aperçu le réutilise
     * pour chaque jour).
     *
     * @return array{centres: array<string, array{vector: list<float>, faces: int, verified_only: bool}>, neighbours: array<string, list<array{0: string, 1: float}>>, best: ?float}
     */
    public function model(User $user): array
    {
        $centres = $this->centres($user);
        $max = $this->maxDistance();
        // Sans aucune photo montrable, pas de place dans le jeu.
        $ids = array_keys(array_filter($centres, fn ($c) => $c['presentable'] > 0));
        $neighbours = [];
        $best = null;

        // Vecteurs normés : |a-b|² = 2 - 2 a·b.
        for ($i = 0, $n = count($ids); $i < $n; $i++) {
            $a = $centres[$ids[$i]]['vector'];
            for ($j = $i + 1; $j < $n; $j++) {
                $b = $centres[$ids[$j]]['vector'];
                $dot = 0.0;
                foreach ($a as $k => $x) {
                    $dot += $x * $b[$k];
                }
                $distance = sqrt(max(0.0, 2.0 - 2.0 * $dot));
                if ($distance <= $max) {
                    $neighbours[$ids[$i]][] = [$ids[$j], $distance];
                    $neighbours[$ids[$j]][] = [$ids[$i], $distance];
                    $best = $best === null ? $distance : min($best, $distance);
                }
            }
        }
        foreach ($neighbours as &$list) {
            usort($list, fn ($x, $y) => $x[1] <=> $y[1] ?: strcmp($x[0], $y[0]));
        }
        unset($list);

        return ['centres' => $centres, 'neighbours' => $neighbours, 'best' => $best];
    }

    /**
     * Choix du jour : la personne, ses sosies (distance croissante, note de
     * jeu) et les deux visages les plus proches de la meilleure paire.
     *
     * @return array{person_id: string, lookalikes: list<array{id: string, distance: float, note: float}>, pair: ?array{0: string, 1: string, 2: float}}|null
     */
    public function plan(User $user, CarbonInterface $day, ?array $model = null): ?array
    {
        $model ??= $this->model($user);
        $personId = $this->pick(array_keys($model['neighbours']), $this->circleKey($user), $day);
        if ($personId === null) {
            return null;
        }

        $lookalikes = array_map(fn ($n) => [
            'id' => $n[0],
            'distance' => round($n[1], 4),
            'note' => $this->note($n[1], $model['best']),
        ], array_slice($model['neighbours'][$personId], 0, (int) config('memorylane.lookalike.count', 3)));

        return [
            'person_id' => $personId,
            'lookalikes' => $lookalikes,
            'pair' => $this->closestFaces($user, $personId, $lookalikes[0]['id'], $model['centres']),
        ];
    }

    /**
     * Note de jeu (0..1) RELATIVE à la famille : 1 pour sa meilleure paire,
     * NOTE_FLOOR au seuil de ressemblance.
     */
    public function note(float $distance, ?float $best): float
    {
        $max = $this->maxDistance();
        if ($best === null || $max - $best < 1e-6) {
            return 1.0;
        }
        $ratio = ($max - $distance) / ($max - $best);

        return round(max(self::NOTE_FLOOR, min(1.0, self::NOTE_FLOOR + (1 - self::NOTE_FLOOR) * $ratio)), 2);
    }

    /** Mots de la jauge, selon la note relative. */
    public function noteLabel(float $note): string
    {
        return match (true) {
            $note >= 0.8 => __('Très ressemblant'),
            $note >= 0.5 => __('Ressemblant'),
            default => __('Un air de famille'),
        };
    }

    /**
     * Tirage déterministe par jour et par cercle, en faisant le tour : les
     * candidats sont mélangés par cycle (graine = cercle + n° du cycle) et
     * le jour donne la position dans le cycle. Personne ne revient avant que
     * tous soient passés (tant que la liste ne change pas), ni deux jours de
     * suite d'un cycle à l'autre.
     *
     * @param  list<string>  $ids
     */
    public function pick(array $ids, string $seed, CarbonInterface $day): ?string
    {
        if ($ids === []) {
            return null;
        }
        sort($ids);
        $count = count($ids);
        $dayIndex = intdiv((int) strtotime($day->toDateString().' 00:00:00 UTC'), 86400);
        $cycle = intdiv($dayIndex, $count);

        $previousLast = null;
        $order = [];
        for ($k = $cycle - self::ROTATION_LOOKBACK; $k <= $cycle; $k++) {
            $order = $ids;
            usort($order, fn ($a, $b) => crc32("{$seed}:{$k}:{$a}") <=> crc32("{$seed}:{$k}:{$b}") ?: strcmp($a, $b));
            // Le dernier du cycle précédent ne rouvre pas celui-ci.
            if ($previousLast !== null && $count > 1 && $order[0] === $previousLast) {
                $order[] = array_shift($order);
            }
            $previousLast = end($order);
        }

        return $order[$dayIndex % $count];
    }

    /**
     * Centres des personnes du contexte ayant assez de visages fiables.
     *
     * Visages retenus : assez grands et nets pour l'empreinte (QUALITY_*),
     * vérifiés à la main s'il y en a assez. Le centre est ensuite « rogné » :
     * on écarte les visages les plus éloignés de la moyenne (profil, flou,
     * erreur d'identification) et on recalcule. Sans ça, deux cousins souvent
     * photographiés ensemble se rapprochent artificiellement (mesuré sur la
     * prod, 2026-12 : Julien ↔ Bastien sortait par erreur).
     *
     * @return array<string, array{vector: list<float>, faces: int, verified_only: bool, kept: list<string>, presentable: int}>
     */
    public function centres(User $user): array
    {
        $min = (int) config('memorylane.lookalike.min_faces', 3);
        $people = $this->facesQuery($user)
            ->select('detected_faces.person_id')
            ->groupBy('detected_faces.person_id')
            ->havingRaw('count(*) >= ?', [$min])
            ->orderBy('detected_faces.person_id')
            ->pluck('detected_faces.person_id');

        $centres = [];
        foreach ($people as $personId) {
            $usable = array_values(array_filter($this->personFaces($user, $personId), fn ($f) => $this->usableForCentre($f)));
            $verified = array_values(array_filter($usable, fn ($f) => $f['verified']));
            [$base, $verifiedOnly] = count($verified) >= $min ? [$verified, true] : [$usable, false];
            if (count($base) < $min) {
                continue;
            }
            [$vector, $kept] = $this->trimmedCentre($base, $min);
            if ($vector === null) {
                continue;
            }
            $centres[$personId] = [
                'vector' => $vector,
                'faces' => count($base),
                'verified_only' => $verifiedOnly,
                'kept' => array_column($kept, 'id'),
                'presentable' => count(array_filter($kept, fn ($f) => $this->presentable($f))),
            ];
        }
        ksort($centres);

        return $centres;
    }

    /**
     * Les deux visages à montrer côte à côte (un de chaque personne, deux
     * photos différentes) : [face_id A, face_id B, distance].
     *
     * Seulement des visages « présentables » (grands, nets, plutôt de face)
     * et typiques de leur personne ; parmi eux, la paire la plus proche, au
     * même âge de préférence. Null si l'un des deux n'a aucune bonne photo.
     */
    public function closestFaces(User $user, string $a, string $b, array $centres): ?array
    {
        if (! isset($centres[$a], $centres[$b])) {
            return null;
        }
        $births = Person::whereIn('id', [$a, $b])->pluck('birth_date', 'id');

        $candidates = [];
        foreach ([$a, $b] as $personId) {
            $kept = array_flip($centres[$personId]['kept']);
            $birthYear = $births[$personId] ? (int) substr((string) $births[$personId], 0, 4) : null;
            $list = [];
            foreach ($this->personFaces($user, $personId) as $face) {
                if (! isset($kept[$face['id']]) || ! $this->presentable($face)) {
                    continue;
                }
                $face['typical'] = $this->distance($face['vector'], $centres[$personId]['vector']);
                $face['age'] = $birthYear && $face['year'] ? $face['year'] - $birthYear : null;
                $list[] = $face;
            }
            if ($list === []) {
                return null;
            }
            usort($list, fn ($x, $y) => $x['typical'] <=> $y['typical'] ?: strcmp($x['id'], $y['id']));
            $candidates[$personId] = array_slice($list, 0, self::PAIR_SHORTLIST);
        }

        $best = null;
        foreach ($candidates[$a] as $fa) {
            foreach ($candidates[$b] as $fb) {
                if ($fa['media_id'] === $fb['media_id']) {
                    continue;
                }
                $distance = $this->distance($fa['vector'], $fb['vector']);
                $ageGap = $fa['age'] !== null && $fb['age'] !== null ? min(30, abs($fa['age'] - $fb['age'])) : 15;
                $score = $distance + 0.5 * ($fa['typical'] + $fb['typical']) + 0.01 * $ageGap;
                if ($best === null || $score < $best['score']) {
                    $best = ['score' => $score, 'pair' => [$fa['id'], $fb['id'], round($distance, 4)]];
                }
            }
        }

        return $best['pair'] ?? null;
    }

    /**
     * Visages identifiés d'une personne, avec leur taille réelle en pixels.
     *
     * @return list<array{id: string, media_id: string, verified: bool, vector: list<float>, size: ?float, ratio: ?float, confidence: ?float, year: ?int}>
     */
    private function personFaces(User $user, string $personId): array
    {
        $faces = [];
        $this->facesQuery($user)
            ->join('media', 'media.id', '=', 'detected_faces.media_id')
            ->where('detected_faces.person_id', $personId)
            ->select([
                'detected_faces.id', 'detected_faces.media_id', 'detected_faces.verified_at', 'detected_faces.confidence',
                'detected_faces.bounding_box', 'media.width', 'media.height', 'media.taken_at',
                'detected_faces.'.$this->matcher->embeddingColumn().' as vector',
            ])
            ->orderBy('detected_faces.id')
            ->get()
            ->each(function ($row) use (&$faces) {
                $vector = $this->normalized($row->vector, 512);
                if ($vector === null) {
                    return;
                }
                $box = is_string($row->bounding_box) ? json_decode($row->bounding_box, true) : $row->bounding_box;
                $width = is_array($box) && $row->width ? (float) ($box['width'] ?? 0) * $row->width / 100 : null;
                $height = is_array($box) && $row->height ? (float) ($box['height'] ?? 0) * $row->height / 100 : null;
                $faces[] = [
                    'id' => $row->id,
                    'media_id' => $row->media_id,
                    'verified' => $row->verified_at !== null,
                    'vector' => $vector,
                    'size' => $width !== null && $height !== null ? min($width, $height) : null,
                    'ratio' => $width && $height ? $width / $height : null,
                    'confidence' => $row->confidence !== null ? (float) $row->confidence : null,
                    'year' => $row->taken_at ? (int) substr((string) $row->taken_at, 0, 4) : null,
                ];
            });

        return $faces;
    }

    /** Assez grand et net pour que l'empreinte compte (taille inconnue : accepté). */
    private function usableForCentre(array $face): bool
    {
        return ($face['size'] === null || $face['size'] >= self::CENTRE_MIN_PX)
            && ($face['confidence'] === null || $face['confidence'] >= self::CENTRE_MIN_CONFIDENCE);
    }

    /** Assez grand, net et plutôt de face pour être montré dans le jeu. */
    private function presentable(array $face): bool
    {
        return $face['size'] !== null && $face['size'] >= self::SHOW_MIN_PX
            && ($face['confidence'] === null || $face['confidence'] >= self::SHOW_MIN_CONFIDENCE)
            && $face['ratio'] !== null && $face['ratio'] >= self::SHOW_MIN_RATIO && $face['ratio'] <= self::SHOW_MAX_RATIO;
    }

    /**
     * Moyenne normée, puis on garde les TRIM_KEEP visages les plus proches
     * (au moins $min) et on recommence, TRIM_ROUNDS fois.
     *
     * @return array{0: ?list<float>, 1: list<array>}
     */
    private function trimmedCentre(array $faces, int $min): array
    {
        $kept = $faces;
        $centre = $this->mean($kept);
        for ($round = 0; $round < self::TRIM_ROUNDS && $centre !== null; $round++) {
            $keep = max($min, (int) floor(count($kept) * self::TRIM_KEEP));
            if ($keep >= count($kept)) {
                break;
            }
            $distances = array_map(fn ($f) => $this->distance($f['vector'], $centre), $kept);
            asort($distances);
            $kept = array_map(fn ($i) => $kept[$i], array_slice(array_keys($distances), 0, $keep));
            $centre = $this->mean($kept);
        }

        return [$centre, $kept];
    }

    private function mean(array $faces): ?array
    {
        $sum = array_fill(0, 512, 0.0);
        foreach ($faces as $face) {
            foreach ($face['vector'] as $k => $x) {
                $sum[$k] += $x;
            }
        }

        return $this->normalize($sum);
    }

    /**
     * Présentation (noms, portraits, lien de parenté, photos cadrées) d'un
     * choix du jour ; null si la personne n'est plus visible.
     */
    public function render(User $user, array $plan): ?array
    {
        $ids = [$plan['person_id'], ...array_column($plan['lookalikes'], 'id')];
        $people = Person::inContext($user)->whereIn('people.id', $ids)
            ->with('avatar:id')->withMatchedFacesCount()->get()->keyBy('id');
        $person = $people->get($plan['person_id']);
        if (! $person) {
            return null;
        }

        $lookalikes = array_values(array_filter($plan['lookalikes'], fn ($l) => $people->has($l['id'])));
        if ($lookalikes === []) {
            return null;
        }
        $paths = $this->genealogy->pathsBetween($person->id, array_column($lookalikes, 'id'));

        return [
            'person' => $this->personPayload($person),
            'lookalikes' => array_map(function ($l) use ($people, $paths, $person) {
                $other = $people->get($l['id']);
                $relation = isset($paths[$other->id])
                    ? GenealogyService::relationLabel($paths[$other->id]['edges'], $other->gender)
                    : null;

                return [
                    ...$this->personPayload($other),
                    'note' => $l['note'],
                    'level' => max(1, (int) round($l['note'] * 5)),
                    'label' => $this->noteLabel($l['note']),
                    'relation' => $relation ? $this->relationOf($relation, $this->firstName($person)) : null,
                ];
            }, $lookalikes),
            // La paire de photos est celle du meilleur sosie : seulement s'il est toujours là.
            'pair' => $plan['pair'] && $lookalikes[0]['id'] === $plan['lookalikes'][0]['id']
                ? $this->pairPayload($user, $plan['pair'])
                : null,
        ];
    }

    /** « frère d’Anne », « sœur de Bruno » (élision française devant une voyelle). */
    private function relationOf(string $label, string $name): string
    {
        $params = ['relation' => self::withoutPossessive($label), 'name' => $name];

        return app()->getLocale() === 'fr' && preg_match('/^[aeiouyàâäéèêëîïôöùûü]/iu', $name)
            ? __(':relation d’:name', $params)
            : __(':relation de :name', $params);
    }

    /** « votre frère » → « frère » : le lien est dit entre deux autres personnes. */
    public static function withoutPossessive(string $label): string
    {
        return preg_replace('/^(votre|your|tu|su|dein|deine|Ihr|Ihre)\s+/u', '', $label);
    }

    private function personPayload(Person $person): array
    {
        return [
            'id' => $person->id,
            'name' => $person->name,
            'first_name' => $this->firstName($person),
            'avatar_url' => $person->avatarUrl(),
        ];
    }

    private function firstName(Person $person): string
    {
        return $person->first_name ?: (strtok((string) $person->name, ' ') ?: (string) $person->name);
    }

    /** Les deux photos côte à côte, cadrées par le navigateur (bounding_box en %). */
    private function pairPayload(User $user, array $pair): ?array
    {
        [$faceA, $faceB] = $pair;
        $faces = DetectedFace::whereIn('id', [$faceA, $faceB])->get()->keyBy('id');
        $media = Media::accessibleBy($user)->with('conversions')
            ->whereIn('media.id', $faces->pluck('media_id'))->get()->keyBy('id');

        $payload = [];
        foreach ([$faceA, $faceB] as $faceId) {
            $face = $faces->get($faceId);
            $photo = $face ? $media->get($face->media_id) : null;
            if (! $photo || ! is_array($face->bounding_box)) {
                return null;
            }
            $payload[] = [
                'person_id' => $face->person_id,
                'media_id' => $photo->id,
                'url' => app(MediaService::class)->thumbnailUrl($photo, ['large', 'medium']),
                'box' => $face->bounding_box,
                'aspect' => $photo->width && $photo->height ? round($photo->height / $photo->width, 4) : null,
                'year' => $photo->taken_at?->year,
            ];
        }

        return $payload;
    }

    /**
     * Visages identifiés exploitables : fiche du contexte, média visible du
     * lecteur (hors corbeille), empreinte du moteur actif présente.
     */
    private function facesQuery(User $user): \Illuminate\Database\Query\Builder
    {
        $column = 'detected_faces.'.$this->matcher->embeddingColumn();

        return DB::table('detected_faces')
            ->where('detected_faces.status', 'matched')
            ->whereNotNull('detected_faces.person_id')
            ->whereNotNull($column)
            ->whereIn('detected_faces.person_id', Person::inContext($user)->select('people.id'))
            ->whereIn('detected_faces.media_id', Media::accessibleBy($user)->select('media.id'));
    }

    private function circleKey(User $user): string
    {
        return $user->currentCircle()?->id ?? 'famille';
    }

    private function maxDistance(): float
    {
        return (float) config('memorylane.lookalike.max_distance', 1.18);
    }

    /** Empreinte JSON → vecteur normé (null si absente, mal formée ou nulle). */
    private function normalized(mixed $raw, int $dims): ?array
    {
        $vector = is_string($raw) ? json_decode($raw, true) : $raw;

        return is_array($vector) && count($vector) === $dims ? $this->normalize(array_values($vector)) : null;
    }

    private function normalize(array $vector): ?array
    {
        $norm = 0.0;
        foreach ($vector as $x) {
            $norm += $x * $x;
        }
        if ($norm <= 0.0) {
            return null;
        }
        $norm = sqrt($norm);

        return array_map(fn ($x) => $x / $norm, $vector);
    }

    private function distance(array $a, array $b): float
    {
        $sum = 0.0;
        foreach ($a as $k => $x) {
            $d = $x - $b[$k];
            $sum += $d * $d;
        }

        return sqrt($sum);
    }
}
