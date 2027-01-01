<?php

namespace App\Services\Newsletter;

use App\Models\Media;
use App\Models\NewsletterSend;
use App\Models\Person;
use App\Models\QuestAnswer;
use App\Models\Story;
use App\Models\User;
use App\Models\VoiceNote;
use App\Services\CelebrationService;
use App\Services\GenealogyService;
use App\Services\MediaService;
use App\Services\NameDayService;
use App\Services\QuestService;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Traits\Localizable;

/**
 * Newsletter hebdomadaire de la famille, composée pour UN destinataire.
 *
 * Trois étages, pour qu'elle ne soit jamais deux fois la même :
 *  - chiffres récurrents, montrés seulement s'ils sont non nuls (nouvelles
 *    photos, photos où l'on a été identifié, fêtes et anniversaires à venir,
 *    activité de la famille) ;
 *  - rubriques toujours là mais au contenu tournant (personne de la
 *    semaine, fonctionnalité à découvrir), qui évitent ce que le
 *    destinataire a déjà reçu ;
 *  - une rubrique « bonus » tirée parmi d'autres (liens de famille à
 *    compléter, créer son cercle, souvenir d'il y a N ans, questions en
 *    attente, chiffres de la famille), jamais la même deux semaines de suite ;
 *  - des relances personnelles, deux au plus, en alternance d'une semaine à
 *    l'autre (cf. nudges()) : un fait de sa fiche saisi par un autre à
 *    vérifier, les visages à nommer d'un album où il apparaît, la frise de
 *    vie d'un proche (ou la sienne) à raconter.
 *
 * Les membres aussi dans un cercle d'amis y trouvent un encart « Côté amis »
 * quand leurs cercles d'amis ont du nouveau (FriendsNewsletterBuilder::corner) ;
 * le reste de la lettre ignore ce qui n'est partagé qu'entre amis (les deux
 * mondes restent séparés, comme dans la galerie).
 *
 * Images en URL présignées 7 jours (un client mail n'a pas de session).
 */
class FamilyNewsletterBuilder
{
    use Localizable, NewsletterHelpers;

    public const EDITION = 'family';

    private const IMAGE_TTL_MINUTES = 60 * 24 * 7;

    /** Une personne de la semaine ne revient pas avant ce nombre d'envois. */
    private const PERSON_COOLDOWN = 26;

    /** La même fiche ne revient pas dans « raconte-nous sa vie » avant ce nombre d'envois. */
    private const NUDGE_COOLDOWN = 8;

    /** Le même fait à vérifier ne revient pas avant ce nombre d'envois… */
    private const FACT_COOLDOWN = 8;

    /** … et n'est jamais proposé plus de tant de fois au même destinataire. */
    private const FACT_MAX_SHOWS = 2;

    private const BONUS_POOL = ['tree_links', 'own_circle', 'years_ago', 'quests', 'numbers'];

    /** Rubriques bonus qui sont elles-mêmes des relances (une action demandée). */
    private const BONUS_NUDGES = ['tree_links', 'own_circle', 'quests'];

    /** Relances personnelles, par ordre de priorité (celles de la dernière lettre passent après). */
    private const NUDGES = ['fact_check', 'faces_album', 'timeline'];

    /** Au plus tant de relances personnelles par lettre… */
    private const MAX_NUDGES = 2;

    /** … et tant de relances en tout, rubrique bonus comprise quand elle en est une. */
    private const MAX_CALLS = 3;

    private User $user;

    private Carbon $now;

    private Carbon $since;

    private int $seed;

    /** @var Collection<int, NewsletterSend> */
    private Collection $history;

    public function __construct(
        private MediaService $media,
        private CelebrationService $celebrations,
        private GenealogyService $genealogy,
        private QuestService $quests,
        private FriendsNewsletterBuilder $friends,
        private AlbumFacesFinder $facesAlbums,
        private OwnFactsFinder $facts,
    ) {}

    /**
     * Le numéro de la semaine pour ce compte, ou null s'il n'y a rien à dire.
     *
     * @return array{subject: string, preheader: string, sections: list<array>, log: list<array{key: string, ref: ?string}>}|null
     */
    public function build(User $user, ?Carbon $now = null): ?array
    {
        // Rédigée dans la langue du destinataire (textes et dates).
        return $this->withLocale($user->preferredLocale(), fn () => $this->compose($user, $now));
    }

    private function compose(User $user, ?Carbon $now): ?array
    {
        $this->user = $user;
        $this->now = ($now ?? now())->copy();
        $this->since = $this->now->copy()->subDays(7);
        $this->seed = crc32($user->id.$this->now->format('o-W'));
        $this->history = NewsletterSend::where('user_id', $user->id)
            ->where('edition', self::EDITION)
            ->orderByDesc('sent_at')
            ->limit(self::PERSON_COOLDOWN)
            ->get();

        $sections = array_values(array_filter([
            $this->newPhotos(),
            $this->taggedYou(),
            // Des photos de ses proches (parents, enfants…) ajoutées cette semaine.
            $this->relativesPhotos(),
            $this->upcoming(),
            $this->familyActivity(),
            $this->sharedPeople(),
            // Feuilleton : le chapitre suivant d'une histoire de famille (rien si aucune n'est en cours).
            $this->storyEpisode(),
            // Encart « Côté amis » (null sans cercle d'amis ou sans nouveauté).
            $this->friends->corner($user, $this->now),
        ]));
        $hasNews = $sections !== [];

        $person = $this->personOfTheWeek();
        // Rien de neuf ni personne à mettre à l'honneur : on n'écrit pas
        // pour ne rien dire (ni la fonctionnalité ni les relances ne valent
        // un mail à elles seules).
        if (! $hasNews && ! $person) {
            return null;
        }
        if ($person) {
            $sections[] = $person;
        }

        // En alternance : une relance personnelle, la rubrique bonus, l'autre relance.
        $bonus = $this->bonus();
        $nudges = $this->nudges($person['person_id'] ?? null, $bonus);
        foreach (array_filter([array_shift($nudges), $bonus, ...$nudges]) as $section) {
            $sections[] = $section;
        }

        // Une nouveauté du site ouvre la lettre ; sinon la découverte la ferme.
        $spotlight = $this->spotlight($sections);
        if ($spotlight['new']) {
            // Annonce des histoires : l'épisode du feuilleton la suit
            // aussitôt, en exemple, au lieu d'attendre plus bas.
            if ($spotlight['ref'] === 'histoires') {
                $story = array_values(array_filter($sections, fn ($s) => $s['key'] === 'story'));
                $sections = [...$story, ...array_values(array_filter($sections, fn ($s) => $s['key'] !== 'story'))];
            }
            array_unshift($sections, $spotlight);
        } else {
            $sections[] = $spotlight;
        }

        return [
            'subject' => $this->subject($sections),
            'preheader' => $this->preheader($sections),
            'sections' => $sections,
            'log' => array_map(fn ($s) => ['key' => $s['key'], 'ref' => $s['ref'] ?? null], $sections),
        ];
    }

    // ── Chiffres récurrents ────────────────────────────────────────────

    /**
     * Fiches communes avec d'autres familles : propositions qui attendent
     * l'avis du destinataire, fiches que les autres ont changées cette semaine.
     */
    private function sharedPeople(): ?array
    {
        $shared = app(\App\Services\SharedFiches::class);
        $toDecide = $shared->toDecideFor($this->user)->count();
        $sharedIds = $shared->sharedIdsFor($this->user);
        $changed = $sharedIds === [] ? 0 : $shared->newsFor($this->user, $this->since, $sharedIds)->distinct()->count('person_id');
        if ($toDecide === 0 && $changed === 0) {
            return null;
        }

        return [
            'key' => 'shared_people',
            'to_decide' => $toDecide,
            'changed' => $changed,
            'url' => url('/shared-people'),
        ];
    }

    private function newPhotos(): ?array
    {
        $query = $this->familyMedia()
            ->where('is_source', false)
            ->where('uploaded_at', '>=', $this->since)
            ->where('media.user_id', '!=', $this->user->id);
        $count = (clone $query)->count();
        if ($count === 0) {
            return null;
        }

        $uploaders = User::whereIn('id', (clone $query)->select('media.user_id'))
            ->orderBy('name')->pluck('name')
            ->map(fn ($n) => strtok($n, ' '))->unique()->values()->all();

        return [
            'key' => 'new_photos',
            'count' => $count,
            'uploaders' => $uploaders,
            'thumbs' => $this->thumbs((clone $query)->where('type', 'photo')->orderByDesc('uploaded_at'), 4),
            'url' => url('/media'),
        ];
    }

    private function taggedYou(): ?array
    {
        if (! $this->user->person_id) {
            return null;
        }

        $query = $this->familyMedia()
            ->whereHas('people', fn ($p) => $p->where('people.id', $this->user->person_id)
                ->where('media_person.created_at', '>=', $this->since));
        $count = (clone $query)->count();
        if ($count === 0) {
            return null;
        }

        return [
            'key' => 'tagged_you',
            'count' => $count,
            'thumbs' => $this->thumbs((clone $query)->where('type', 'photo'), 3),
            'url' => url("/people/{$this->user->person_id}"),
        ];
    }

    /**
     * « Tes proches » : photos de ses proches (parents, enfants, frères et
     * sœurs, grands-parents, conjoint) ajoutées cette semaine — envoyées,
     * identifiées ou rangées dans un album —, avec l'album où elles sont
     * arrivées. Celles où le destinataire figure lui-même relèvent de « Tu es
     * dessus ».
     */
    private function relativesPhotos(): ?array
    {
        $me = $this->user->person_id ? Person::find($this->user->person_id) : null;
        if (! $me) {
            return null;
        }
        $relations = array_filter($this->closeRelatives($me), fn ($r) => $r[0] >= 1 && $r[0] <= 2);
        foreach (DB::table('person_relationships')->whereNull('end_date')
            ->where(fn ($q) => $q->where('person1_id', $me->id)->orWhere('person2_id', $me->id))->get() as $r) {
            $relations[$r->person1_id === $me->id ? $r->person2_id : $r->person1_id] ??= [1, 'spouse'];
        }
        if ($relations === []) {
            return null;
        }
        $ids = array_keys($relations);
        $since = $this->since;

        $query = $this->familyMedia()
            ->where('media.is_source', false)
            ->whereHas('people', fn ($p) => $p->whereIn('people.id', $ids))
            ->whereDoesntHave('people', fn ($p) => $p->where('people.id', $me->id))
            ->where(fn ($q) => $q->where('media.uploaded_at', '>=', $since)
                ->orWhereExists(fn ($e) => $e->from('media_person')->whereColumn('media_person.media_id', 'media.id')
                    ->whereIn('media_person.person_id', $ids)->where('media_person.created_at', '>=', $since))
                ->orWhereExists(fn ($e) => $e->from('album_media')->whereColumn('album_media.media_id', 'media.id')
                    ->where('album_media.created_at', '>=', $since)));
        $mediaIds = (clone $query)->pluck('media.id');
        if ($mediaIds->isEmpty()) {
            return null;
        }

        // Qui : les proches présents, les plus proches puis les plus vus d'abord
        // (à égalité : le père, puis la mère, puis par prénom : ordre stable).
        $counts = DB::table('media_person')->whereIn('media_id', $mediaIds)->whereIn('person_id', $ids)
            ->groupBy('person_id')->selectRaw('person_id, count(*) as n')->pluck('n', 'person_id')->all();
        $people = Person::whereIn('id', array_keys($counts))->get()->keyBy('id');
        $rank = ['father' => 0, 'mother' => 1];
        $present = collect(array_keys($counts))
            ->sortBy(fn ($id) => [$relations[$id][0], -$counts[$id], $rank[$relations[$id][1]] ?? 2, (string) ($people[$id]->first_name ?? '')])->values();
        $present = $present->filter(fn ($id) => isset($people[$id]))->values();
        if ($present->isEmpty()) {
            return null;
        }
        $kinds = $present->map(fn ($id) => $relations[$id][1])->unique()->sort()->values()->all();
        $names = $this->joinNames($present->take(4)->map(fn ($id) => $this->shortName($people[$id]))->all());
        [$who, $short] = match (true) {
            $kinds === ['father', 'mother'] => [__('tes parents, :names', ['names' => $names]), __('tes parents')],
            $present->count() === 1 && ($rel = $this->relation($people[$present[0]])) => ["{$rel}, {$names}", $rel],
            default => [$names, $names],
        };

        // L'album où elles sont arrivées cette semaine (le plus fourni).
        $album = DB::table('album_media')->whereIn('album_media.media_id', $mediaIds)
            ->where('album_media.created_at', '>=', $since)
            ->whereIn('album_media.album_id', \App\Models\Album::accessibleBy($this->user)->select('albums.id'))
            ->groupBy('album_media.album_id')->selectRaw('album_media.album_id, count(*) as n')
            ->orderByDesc('n')->first();
        $albumModel = $album ? \App\Models\Album::find($album->album_id) : null;

        return [
            'key' => 'relatives_photos',
            'ref' => $albumModel?->id,
            'count' => $mediaIds->count(),
            'who' => $who,
            'who_short' => $short,
            'album' => $albumModel?->name,
            'thumbs' => $this->thumbs((clone $query)->whereIn('media.type', ['photo', 'document'])->orderByDesc('media.uploaded_at'), 4),
            'url' => $albumModel ? url("/albums/{$albumModel->id}") : url("/people/{$present[0]}"),
        ];
    }

    /** Anniversaires, fêtes des prénoms et souvenirs des 7 prochains jours (cercle proche). */
    private function upcoming(): ?array
    {
        $today = $this->now->copy()->startOfDay();
        // Fiches de la famille seulement : celles des amis sont dans l'encart « Côté amis ».
        $circle = fn () => $this->celebrations->closeCircleQuery($this->user)->where('people.in_family_directory', true);
        $items = [];

        foreach ($this->celebrations->upcomingBirthdays($today, 7, $circle()) as $b) {
            $items[] = ['kind' => 'birthday', 'days' => $b['days_until'], 'name' => $this->shortName($b['person']),
                'text' => __(':age ans', ['age' => $b['age']]), 'url' => url("/people/{$b['person']->id}")];
        }

        $names = app(NameDayService::class);
        for ($d = 0; $d < 7; $d++) {
            $day = $today->copy()->addDays($d);
            $wanted = $names->namesFor($day);
            if ($wanted === []) {
                continue;
            }
            foreach (CelebrationService::presumedLiving($circle())->get() as $p) {
                $first = strtok((string) ($p->first_name ?: $p->name), ' ');
                if ($first && in_array(NameDayService::normalize($first), $wanted, true)) {
                    $items[] = ['kind' => 'nameday', 'days' => $d, 'name' => $this->shortName($p),
                        'text' => __('bonne fête'), 'url' => url("/people/{$p->id}")];
                }
            }
        }

        foreach ($this->celebrations->upcomingMemorials($today, 7, $circle()) as $m) {
            $items[] = ['kind' => 'memorial', 'days' => $m['days_until'], 'name' => $this->shortName($m['person']),
                'text' => $m['years'] === 1 ? __('en mémoire, un an') : __('en mémoire, :years ans', ['years' => $m['years']]),
                'url' => url("/people/{$m['person']->id}")];
        }

        if ($items === []) {
            return null;
        }
        usort($items, fn ($a, $b) => $a['days'] <=> $b['days']);
        foreach ($items as &$item) {
            $item['when'] = $this->dayLabel($today->copy()->addDays($item['days']), $item['days']);
        }

        return ['key' => 'upcoming', 'items' => array_slice($items, 0, 8)];
    }

    /** Ce que la famille a fait cette semaine (souvenirs racontés, fiches, réponses). */
    private function familyActivity(): ?array
    {
        $voice = VoiceNote::where('created_at', '>=', $this->since)
            ->whereIn('media_id', $this->familyMedia()->select('media.id'))
            ->with('person')
            ->get();
        [$voice, $written] = $voice->partition(fn ($v) => $v->file_path !== null);
        $newPeople = $this->familyPeople()->where('people.created_at', '>=', $this->since)->count();
        // Seulement ce que le destinataire peut voir / ses proches ont fait.
        $members = DB::table('household_user')
            ->whereIn('household_id', $this->user->householdIds())
            ->pluck('user_id')->push($this->user->id)->unique();
        $answers = QuestAnswer::where('answer_kind', 'answered')->where('created_at', '>=', $this->since)
            ->whereIn('user_id', $members)->count();
        $identified = DB::table('media_person')->where('created_at', '>=', $this->since)
            ->whereIn('media_id', $this->familyMedia()->select('media.id'))->count();

        $lines = array_values(array_filter([
            $voice->isNotEmpty() ? [
                'count' => $voice->count(),
                'label' => $voice->count() === 1 ? __('souvenir raconté à voix haute') : __('souvenirs racontés à voix haute'),
                'detail' => __('par :names', ['names' => $this->joinNames($voice->map(fn ($v) => $v->person ? $this->shortName($v->person) : null)->filter()->unique()->values()->all())]),
            ] : null,
            $written->isNotEmpty() ? [
                'count' => $written->count(),
                'label' => $written->count() === 1 ? __('souvenir écrit sur une photo') : __('souvenirs écrits sur des photos'),
                'detail' => __('par :names', ['names' => $this->joinNames($written->map(fn ($v) => $v->person ? $this->shortName($v->person) : null)->filter()->unique()->values()->all())]),
            ] : null,
            $identified > 0 ? ['count' => $identified, 'label' => $identified === 1 ? __('visage identifié') : __('visages identifiés'), 'detail' => null] : null,
            $newPeople > 0 ? ['count' => $newPeople, 'label' => $newPeople === 1 ? __('nouvelle fiche dans l\'arbre') : __('nouvelles fiches dans l\'arbre'), 'detail' => null] : null,
            $answers > 0 ? ['count' => $answers, 'label' => $answers === 1 ? __('petite question résolue') : __('petites questions résolues'), 'detail' => null] : null,
        ]));

        return $lines === [] ? null : ['key' => 'family_activity', 'lines' => $lines];
    }

    // ── Rubriques tournantes ────────────────────────────────────────────

    private function personOfTheWeek(): ?array
    {
        $recent = $this->recentRefs('person_of_week', self::PERSON_COOLDOWN);
        $candidates = Person::visibleTo($this->user)
            ->where('in_family_directory', true)
            ->whereNotNull('portrait_path')
            ->when($this->user->person_id, fn ($q) => $q->where('people.id', '!=', $this->user->person_id))
            ->whereNotIn('people.id', $recent)
            ->withCount(['media as photos_count' => fn ($q) => $q->accessibleBy($this->user)->exceptFriendsOnly()])
            ->get()
            ->filter(fn ($p) => $p->photos_count >= 3)
            ->values();
        if ($candidates->isEmpty()) {
            return null;
        }

        // Les proches d'abord (≤ 4 liens), tirage stable sur la semaine.
        $distance = $this->genealogy->proximity($this->user->person_id)['distance'];
        $close = $candidates->filter(fn ($p) => ($distance[$p->id] ?? 99) <= 4)->values();
        $pool = $close->isNotEmpty() ? $close : $candidates;
        $person = $pool[$this->seed % $pool->count()];

        return [
            'key' => 'person_of_week',
            'ref' => $person->id,
            'person_id' => $person->id,
            'name' => $person->name,
            'first_name' => $this->shortName($person),
            'relation' => $this->relation($person),
            'life' => $this->lifeLine($person),
            'photos_count' => $person->photos_count,
            'portrait' => $this->portraitUrl($person),
            'thumbs' => $this->thumbs(
                $this->familyMedia()->where('type', 'photo')
                    ->whereHas('people', fn ($p) => $p->where('people.id', $person->id))
                    ->orderByRaw('md5(media.id::text || ?)', [(string) $this->seed]),
                3,
            ),
            'url' => url("/people/{$person->id}"),
        ];
    }

    /** Une histoire nouvelle entre au feuilleton pendant ce délai après sa publication. */
    private const STORY_FRESH_DAYS = 90;

    /**
     * Histoires de famille en feuilleton : un chapitre par lettre. Celle que
     * le destinataire a commencée continue ; sinon une histoire publiée
     * récemment qu'il n'a jamais reçue commence. Sans histoire, pas d'encart.
     */
    private function storyEpisode(): ?array
    {
        // Chapitres déjà reçus : [id de l'histoire => [n° du dernier, date]].
        $sent = [];
        foreach (NewsletterSend::where('user_id', $this->user->id)->where('edition', self::EDITION)->orderBy('sent_at')->get() as $send) {
            foreach (collect($send->sections)->where('key', 'story') as $section) {
                [$id, $n] = array_pad(explode(':', (string) ($section['ref'] ?? '')), 2, null);
                if ($id !== null && $n !== null) {
                    $sent[$id] = [max((int) $n, $sent[$id][0] ?? -1), $send->sent_at];
                }
            }
        }

        // Histoires de SA famille (un admin ne reçoit pas celles des autres
        // familles) : comme sur l'accueil, vu depuis son cercle famille.
        $family = $this->user->circles()->firstWhere('kind', \App\Models\Household::KIND_FAMILY);
        $stories = Story::inContext($family ? $this->user->inCircle($family->id) : $this->user)
            ->whereNotNull('published_at')
            ->where('user_id', '!=', $this->user->id)
            ->with('chapters')
            ->get()
            ->filter(fn (Story $s) => $s->chapters->isNotEmpty());

        // Celle en cours (la dernière reçue), sinon la plus ancienne des nouvelles.
        $current = $stories
            ->filter(fn (Story $s) => isset($sent[$s->id]) && $sent[$s->id][0] < $s->chapters->count() - 1)
            ->sortByDesc(fn (Story $s) => $sent[$s->id][1])
            ->first();
        $current ??= $stories
            ->filter(fn (Story $s) => ! isset($sent[$s->id]) && $s->published_at->gte($this->now->copy()->subDays(self::STORY_FRESH_DAYS)))
            ->sortBy('published_at')
            ->first();
        if (! $current) {
            return null;
        }

        $index = isset($sent[$current->id]) ? $sent[$current->id][0] + 1 : 0;
        $chapter = $current->chapters->values()[$index];
        $blocks = collect($chapter->blocks);
        $mediaId = $blocks->firstWhere('type', 'media')['media_id'] ?? null;
        $image = $mediaId ? Media::accessibleBy($this->user)->with('conversions')->find($mediaId) : null;
        $text = (string) ($blocks->firstWhere('type', 'text')['text'] ?? '');

        return [
            'key' => 'story',
            'ref' => "{$current->id}:{$index}",
            'title' => $current->title,
            'summary' => $index === 0 ? $current->summary : null,
            'chapter' => $chapter->title,
            'when' => $chapter->when_label,
            'number' => $index + 1,
            'total' => $current->chapters->count(),
            'excerpt' => \Illuminate\Support\Str::limit($text, 650),
            'image' => $image ? $this->media->thumbnailUrl($image, ['medium', 'small'], self::IMAGE_TTL_MINUTES, presigned: true) : null,
            'url' => url("/stories/{$current->id}#ch-{$chapter->id}"),
        ];
    }

    /**
     * Relances personnelles de la semaine : au plus MAX_NUDGES, et MAX_CALLS
     * relances en tout avec une rubrique bonus qui en est une. Celles parues
     * dans la dernière lettre passent après les autres : d'une semaine à
     * l'autre, elles alternent. Ne justifient jamais à elles seules un envoi.
     *
     * @return list<array>
     */
    private function nudges(?string $exclude, ?array $bonus): array
    {
        $limit = min(self::MAX_NUDGES, self::MAX_CALLS - (in_array($bonus['key'] ?? null, self::BONUS_NUDGES, true) ? 1 : 0));
        $last = collect($this->history->first()?->sections ?? [])->pluck('key')->all();
        $order = collect(self::NUDGES)
            ->sortBy(fn ($key, $i) => (in_array($key, $last, true) ? 10 : 0) + $i)
            ->values();

        $picked = [];
        foreach ($order as $key) {
            if (count($picked) >= $limit) {
                break;
            }
            $section = match ($key) {
                'fact_check' => $this->factCheck(),
                'faces_album' => $this->facesAlbum(),
                'timeline' => $this->timelineNudge($exclude),
            };
            if ($section) {
                $picked[] = $section;
            }
        }

        return $picked;
    }

    /**
     * « Yves a indiqué que tu es né à Lyon le 3 mars 1958 : c'est bien ça ? »
     * Un seul fait par lettre, saisi par quelqu'un d'autre sur sa fiche
     * (OwnFactsFinder) : le plus récent qui n'a pas été montré ces dernières
     * semaines, ni déjà FACT_MAX_SHOWS fois en tout (tout l'historique des
     * envois). Le lien mène à sa fiche : il corrige lui-même s'il le faut.
     */
    private function factCheck(): ?array
    {
        $recent = $this->recentRefs('fact_check', self::FACT_COOLDOWN);
        $shown = NewsletterSend::where('user_id', $this->user->id)
            ->where('edition', self::EDITION)
            ->pluck('sections')
            ->flatMap(fn ($sections) => collect($sections)->where('key', 'fact_check')->pluck('ref'))
            ->countBy();
        foreach ($this->facts->for($this->user) as $fact) {
            if (! in_array($fact['key'], $recent, true) && ($shown[$fact['key']] ?? 0) < self::FACT_MAX_SHOWS) {
                return ['key' => 'fact_check', 'ref' => $fact['key'], 'text' => $fact['text'], 'url' => $fact['url']];
            }
        }

        return null;
    }

    /** « Il y a 7 visages non identifiés dans l'album Y, où tu apparais » (album du monde famille). */
    private function facesAlbum(): ?array
    {
        $family = $this->user->circles()->firstWhere('kind', \App\Models\Household::KIND_FAMILY);
        if (! $family) {
            return null;
        }
        $viewer = $this->user->inCircle($family->id);

        return $this->facesAlbumSection($this->facesAlbums->find(
            $viewer,
            // Albums de la famille (partagés avec un cercle familial, ou privés), comme la liste des albums.
            fn ($albums) => $albums->inContext($viewer),
            $this->recentRefs('faces_album', AlbumFacesFinder::COOLDOWN),
            $this->seed,
        ));
    }

    /**
     * « Parle-nous un peu de toi », « Raconte-nous la vie de ton père » :
     * une fiche à la frise presque vide, soi d'abord, puis parents, enfants,
     * frères et sœurs, puis grands-parents, puis le reste du cercle proche
     * (≤ 3 liens). Rotation : une fiche ne revient pas avant NUDGE_COOLDOWN
     * envois. Le lien mène à la frise de la fiche.
     */
    private function timelineNudge(?string $exclude): ?array
    {
        $me = $this->user->person_id ? Person::find($this->user->person_id) : null;
        if (! $me) {
            return null;
        }

        $relations = $this->closeRelatives($me);
        $recent = $this->recentRefs('timeline', self::NUDGE_COOLDOWN);
        // Proches au sens de l'arbre, mais seulement ceux qu'il voit (une
        // belle-famille peut mener vers une autre famille de l'installation).
        $people = Person::visibleTo($this->user)->whereIn('people.id', array_keys($relations))
            ->where(fn ($q) => $q->where('in_family_directory', true)->orWhere('people.id', $me->id))
            ->whereNotIn('id', array_filter([...$recent, $exclude]))
            ->withCount('lifeEvents')
            ->get()
            // Une vie à raconter : adulte (ou âge inconnu), frise presque vide.
            ->filter(fn ($p) => $p->life_events_count <= 1
                && ($p->birth_date === null || $p->birth_date->diffInYears($this->now) >= 16));
        if ($people->isEmpty()) {
            return null;
        }

        // Le cercle le plus proche qui a un candidat, tirage stable sur la semaine.
        $tier = $people->min(fn ($p) => $relations[$p->id][0]);
        $pool = $people->filter(fn ($p) => $relations[$p->id][0] === $tier)->sortBy('id')->values();
        $person = $pool[$this->seed % $pool->count()];
        $relation = $relations[$person->id][1];
        $self = $relation === 'self';
        $name = ['name' => $this->shortName($person)];

        return [
            'key' => 'timeline',
            'ref' => $person->id,
            'self' => $self,
            'relation' => $relation,
            'name' => $name['name'],
            'title' => match ($relation) {
                'self' => __('Parle-nous un peu de toi'),
                'father' => __('Raconte-nous la vie de ton père'),
                'mother' => __('Raconte-nous la vie de ta mère'),
                'child' => match ($person->gender) {
                    'F' => __('Raconte-nous la vie de ta fille :name', $name),
                    'M' => __('Raconte-nous la vie de ton fils :name', $name),
                    default => __('Raconte-nous la vie de ton enfant :name', $name),
                },
                'sibling' => match ($person->gender) {
                    'F' => __('Raconte-nous la vie de ta sœur :name', $name),
                    'M' => __('Raconte-nous la vie de ton frère :name', $name),
                    default => __('Raconte-nous la vie de :name', $name),
                },
                'grandfather' => __('Raconte-nous la vie de ton grand-père :name', $name),
                'grandmother' => __('Raconte-nous la vie de ta grand-mère :name', $name),
                default => __('Raconte-nous la vie de :name', $name),
            },
            'portrait' => $this->portraitUrl($person),
            'prompts' => $self
                ? $this->joinNames([__('tes écoles et diplômes'), __('tes métiers'), __('les maisons où tu as vécu')])
                : implode(', ', [
                    ucfirst(__('un métier')),
                    __('une école'),
                    $person->gender === 'F' ? __('une maison où elle a vécu') : __('une maison où il a vécu'),
                    __('une anecdote'),
                ]),
            'url' => url("/people/{$person->id}").'#frise',
        ];
    }

    /**
     * Proches du destinataire avec leur rang de priorité et leur lien :
     * 0 soi, 1 parents / enfants / frères et sœurs, 2 grands-parents,
     * 3 le reste du cercle proche (≤ 3 liens dans l'arbre).
     *
     * @return array<string, array{0: int, 1: string}>
     */
    private function closeRelatives(Person $me): array
    {
        $relations = [];
        $add = function (?string $id, int $tier, string $relation) use (&$relations) {
            if ($id && ! isset($relations[$id])) {
                $relations[$id] = [$tier, $relation];
            }
        };

        $add($me->id, 0, 'self');
        $add($me->father_id, 1, 'father');
        $add($me->mother_id, 1, 'mother');
        foreach (Person::where('father_id', $me->id)->orWhere('mother_id', $me->id)->pluck('id') as $id) {
            $add($id, 1, 'child');
        }
        if ($me->father_id || $me->mother_id) {
            $siblings = Person::where('id', '!=', $me->id)
                ->where(fn ($q) => $q->when($me->father_id, fn ($w) => $w->orWhere('father_id', $me->father_id))
                    ->when($me->mother_id, fn ($w) => $w->orWhere('mother_id', $me->mother_id)))
                ->pluck('id');
            foreach ($siblings as $id) {
                $add($id, 1, 'sibling');
            }
            foreach (Person::whereIn('id', array_filter([$me->father_id, $me->mother_id]))->get(['father_id', 'mother_id']) as $parent) {
                $add($parent->father_id, 2, 'grandfather');
                $add($parent->mother_id, 2, 'grandmother');
            }
        }
        foreach ($this->genealogy->proximity($me->id)['distance'] as $id => $distance) {
            if ($distance <= 3) {
                $add((string) $id, 3, 'other');
            }
        }

        return $relations;
    }

    /**
     * Découverte du site, jamais sur une page déjà proposée par une relance
     * de la lettre (ex. le jeu « Qui est-ce ? » quand un album est relancé).
     */
    private function spotlight(array $sections): array
    {
        $all = FeatureSpotlights::all();
        $taken = collect($sections)->whereIn('key', self::NUDGES)->pluck('url')->filter()
            ->map(fn ($u) => parse_url($u, PHP_URL_PATH))->all();
        $keys = array_keys(array_filter($all, fn ($f) => ! in_array($f['url'], $taken, true))) ?: array_keys($all);
        $shown = $this->recentRefs('spotlight', count($all));
        $new = FeatureSpotlights::newFor($shown, $this->now, $keys);
        $key = $new ?? FeatureSpotlights::next($shown, crc32($this->user->id), $keys);

        return ['key' => 'spotlight', 'ref' => $key, 'new' => $new !== null] + $all[$key]
            + ['url_abs' => url($all[$key]['url'])];
    }

    /** Une rubrique bonus éligible, différente de celle de la semaine dernière. */
    private function bonus(): ?array
    {
        $lastBonus = collect($this->history->first()?->sections ?? [])
            ->pluck('key')->intersect(self::BONUS_POOL)->first();

        $order = self::BONUS_POOL;
        mt_srand($this->seed);
        shuffle($order);
        mt_srand();

        foreach ($order as $key) {
            if ($key === $lastBonus) {
                continue;
            }
            $section = match ($key) {
                'tree_links' => $this->treeLinks(),
                'own_circle' => $this->ownCircle(),
                'years_ago' => $this->yearsAgo(),
                'quests' => $this->pendingQuests(),
                'numbers' => $this->numbers(),
            };
            if ($section) {
                return $section;
            }
        }

        return null;
    }

    /** Ses propres liens de famille à compléter (parents, frères et sœurs, conjoint). */
    private function treeLinks(): ?array
    {
        if ($this->recentRefs('tree_links', 4) !== []) {
            return null;
        }
        $me = $this->user->person_id ? Person::find($this->user->person_id) : null;
        if (! $me) {
            return ['key' => 'tree_links', 'ref' => 'link_self', 'missing' => 'link_self', 'url' => url('/people')];
        }

        $missing = match (true) {
            ! $me->father_id && ! $me->mother_id => 'parents',
            ($me->father_id || $me->mother_id) && ! Person::where('id', '!=', $me->id)
                ->where(fn ($q) => $q->when($me->father_id, fn ($w) => $w->orWhere('father_id', $me->father_id))
                    ->when($me->mother_id, fn ($w) => $w->orWhere('mother_id', $me->mother_id)))->exists() => 'siblings',
            ! DB::table('person_relationships')->where('person1_id', $me->id)->orWhere('person2_id', $me->id)->exists()
                && ($me->birth_date?->diffInYears($this->now) ?? 30) >= 22 => 'partner',
            default => null,
        };

        return $missing ? ['key' => 'tree_links', 'ref' => $missing, 'missing' => $missing, 'url' => url("/people/{$me->id}")] : null;
    }

    private function ownCircle(): ?array
    {
        if ($this->recentRefs('own_circle', self::NUDGE_COOLDOWN) !== []
            || $this->user->circles()->where('kind', \App\Models\Household::KIND_FRIENDS)->isNotEmpty()) {
            return null;
        }

        return ['key' => 'own_circle', 'url' => url('/households')];
    }

    /** Une photo prise cette même semaine, une autre année. */
    private function yearsAgo(): ?array
    {
        $media = $this->familyMedia()
            ->where('type', 'photo')
            ->whereNotNull('taken_at')
            ->exactDate()
            ->whereRaw('EXTRACT(WEEK FROM taken_at) = ?', [(int) $this->now->format('W')])
            ->whereRaw('EXTRACT(YEAR FROM taken_at) < ?', [$this->now->year])
            ->with(['conversions', 'people'])
            ->orderByRaw('md5(media.id::text || ?)', [(string) $this->seed])
            ->first();
        if (! $media) {
            return null;
        }

        $years = $this->now->year - $media->taken_at->year;

        return [
            'key' => 'years_ago',
            'ref' => $media->id,
            'years' => $years,
            'date' => $media->taken_at->locale(app()->getLocale())->translatedFormat('F Y'),
            'who' => $this->joinNames($media->people->take(4)->map(fn ($p) => $this->shortName($p))->all()),
            'image' => $this->media->thumbnailUrl($media, ['medium', 'small'], self::IMAGE_TTL_MINUTES, presigned: true),
            'url' => url("/media/{$media->id}"),
        ];
    }

    private function pendingQuests(): ?array
    {
        // Questions du monde famille, quel que soit le cercle choisi dans l'en-tête.
        $family = $this->user->circles()->firstWhere('kind', \App\Models\Household::KIND_FAMILY);
        $viewer = $family ? $this->user->inCircle($family->id) : $this->user;
        $count = count($this->quests->candidates($viewer));

        return $count > 0 ? ['key' => 'quests', 'count' => $count, 'url' => url('/dashboard')] : null;
    }

    private function numbers(): ?array
    {
        $photos = $this->familyMedia()->where('type', 'photo')->count();
        if ($photos === 0) {
            return null;
        }

        return [
            'key' => 'numbers',
            'photos' => $photos,
            'people' => $this->familyPeople()->count(),
            'with_photos' => $this->familyPeople()->whereNotNull('portrait_path')->count(),
            'oldest' => $this->familyMedia()->where('type', 'photo')->whereNotNull('taken_at')->min('taken_at'),
        ];
    }

    // ── Outils ─────────────────────────────────────────────────────────

    /** Fiches de SA famille (ou de ses familles) : les chiffres de la lettre. */
    private function familyPeople()
    {
        return Person::visibleTo($this->user)->where('people.in_family_directory', true);
    }

    /** Médias du monde famille que le destinataire peut voir (hors partages réservés aux amis). */
    private function familyMedia()
    {
        return Media::accessibleBy($this->user)->exceptFriendsOnly();
    }

    private function portraitUrl(Person $person): ?string
    {
        if (! $person->portrait_path) {
            return null;
        }
        try {
            return Storage::temporaryUrl($person->portrait_path, now()->addMinutes(self::IMAGE_TTL_MINUTES));
        } catch (\Throwable) {
            return null;
        }
    }

    private function relation(Person $person): ?string
    {
        if (! $this->user->person_id) {
            return null;
        }
        $path = $this->genealogy->pathBetween($this->user->person_id, $person->id);

        // Les lettres tutoient : « ta grand-mère » plutôt que « votre grand-mère ».
        return $path ? FamiliarRelation::label(GenealogyService::relationLabel($path['edges'], $person->gender), $person->gender) : null;
    }

    /** « née en 1958 à Mennecy » / « 1920 – 1998 ». */
    private function lifeLine(Person $person): ?string
    {
        if (! $person->birth_date) {
            return null;
        }
        if ($person->death_date) {
            return $person->birth_date->year.' – '.$person->death_date->year;
        }
        $year = $person->birth_date->year;
        if (! $person->birth_place) {
            return $person->gender === 'F' ? __('née en :year', ['year' => $year]) : __('né en :year', ['year' => $year]);
        }
        $values = ['year' => $year, 'place' => (string) strtok($person->birth_place, ',')];

        return $person->gender === 'F' ? __('née en :year à :place', $values) : __('né en :year à :place', $values);
    }

    private function subject(array $sections): string
    {
        $by = collect($sections)->keyBy('key');
        $parts = [];
        // Une histoire qui commence passe en tête de l'objet.
        $story = $by->get('story');
        if ($story && $story['number'] === 1) {
            $parts[] = __('une histoire de famille, « :title »', ['title' => $story['title']]);
        }
        if ($r = $by->get('relatives_photos')) {
            $parts[] = __('des photos de :who', ['who' => $r['who_short']]);
        }
        if ($p = $by->get('new_photos')) {
            $parts[] = $p['count'] === 1 ? __('1 nouvelle photo') : __(':count nouvelles photos', ['count' => $p['count']]);
        }
        if ($b = collect($by->get('upcoming')['items'] ?? [])->firstWhere('kind', 'birthday')) {
            $parts[] = __('l\'anniversaire de :name', ['name' => $b['name']]);
        }
        if ($story && $story['number'] > 1) {
            $parts[] = __('la suite de « :title »', ['title' => $story['title']]);
        }
        if ($p = $by->get('person_of_week')) {
            $parts[] = __(':name à l\'honneur', ['name' => $p['first_name']]);
        }

        if ($parts === [] && ($f = $by->get('friends'))) {
            // Seuls les amis ont du nouveau : l'objet le dit.
            return \Illuminate\Support\Str::ucfirst(__('Cette semaine avec :circle : :topics', ['circle' => $f['circle'], 'topics' => $f['topic']]));
        }

        return $parts === []
            ? __('Cette semaine en famille')
            : __('Cette semaine en famille : :topics', ['topics' => $this->joinNames(array_slice($parts, 0, 2))]);
    }

    private function preheader(array $sections): string
    {
        $by = collect($sections)->keyBy('key');
        if ($t = $by->get('tagged_you')) {
            return $t['count'] === 1
                ? __('Tu apparais sur une nouvelle photo.')
                : __('Tu apparais sur :count nouvelles photos.', ['count' => $t['count']]);
        }
        if ($r = $by->get('relatives_photos')) {
            return \Illuminate\Support\Str::ucfirst(__('De nouvelles photos de :who.', ['who' => $r['who_short']]));
        }
        if ($s = $by->get('spotlight')) {
            $title = mb_strtolower(mb_substr($s['title'], 0, 1)).mb_substr($s['title'], 1);
            if ($s['new']) {
                return __('Nouveau sur MemoryLane : :title.', ['title' => $title]);
            }

            return preg_match('/[?!.]$/u', $title)
                ? __('À découvrir : :title', ['title' => $title])
                : __('À découvrir : :title.', ['title' => $title]);
        }

        return __('Les nouvelles de la famille sur MemoryLane.');
    }
}
