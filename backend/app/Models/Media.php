<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Eloquent\SoftDeletes;
use Laravel\Scout\Searchable;

class Media extends Model
{
    use HasFactory, HasUuids, Searchable, SoftDeletes;

    /**
     * La purge des fichiers S3 (original + conversions) est liée au
     * forceDelete, quel que soit le chemin (Filament, jobs, tinker…).
     * Le soft delete, lui, ne touche jamais au stockage : la corbeille
     * doit rester restaurable.
     */
    protected static function booted(): void
    {
        static::forceDeleting(function (Media $media) {
            app(\App\Services\MediaService::class)->purgeStorageFiles($media);
        });
        // Une photo qui part à la corbeille (ou en revient) ne doit plus
        // (ou peut de nouveau) servir de portrait.
        $portraits = function (Media $media) {
            \App\Jobs\RefreshPersonPortrait::for(...Person::where('avatar_media_id', $media->id)->pluck('id')
                ->merge($media->detectedFaces()->whereNotNull('person_id')->pluck('person_id'))
                ->all());
        };
        static::deleted($portraits);
        static::restored($portraits);

        // Date posée autrement que par un album (appareil photo, saisie à la
        // main, quête, import) : c'est désormais la date propre du média, il
        // ne suit plus la date d'un album (voir AlbumDating).
        static::saving(function (Media $media) {
            if ($media->isDirty('taken_at') && ! $media->isDirty('taken_at_album_id')) {
                $media->taken_at_album_id = null;
            }
        });
    }

    /**
     * Colonnes indexées pour la recherche unifiée.
     * Uniquement de vraies colonnes : compatible avec les drivers
     * meilisearch (prod) et database (tests).
     */
    public function toSearchableArray(): array
    {
        return [
            'original_name' => $this->original_name,
            'title'         => $this->title,
            'description'   => $this->description,
            'transcription' => $this->transcription,
        ];
    }

    /**
     * Réindexe seulement si un champ indexé a changé (Scout réindexait à
     * chaque sauvegarde, même pour un compteur ou une date technique).
     */
    public function searchIndexShouldBeUpdated(): bool
    {
        return $this->wasRecentlyCreated || $this->wasChanged(['original_name', 'title', 'description', 'transcription']);
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var array<string>
     */
    protected $fillable = [
        'user_id',
        'source_media_id',
        'type',
        'original_name',
        'title',
        'description',
        'transcription',
        'is_document',
        'document_source',
        'transcription_source',
        'file_path',
        'content_hash',
        'perceptual_hash',
        'similar_group_id',
        'mime_type',
        'size',
        'width',
        'height',
        'duration',
        'clip_start',
        'clip_end',
        'thumbnail_at',
        'is_source',
        'video_codec',
        'audio_codec',
        'fps',
        'bitrate',
        'uploaded_at',
        'taken_at',
        // Null ou 'day' : date exacte ; 'month', 'year', 'decade' : connue à
        // peu près (vieilles photos). Voir normalizeTakenAt().
        'taken_at_precision',
        'taken_at_album_id',
    ];

    /**
     * Toujours sérialisés : vidéo en cours de conversion (voir
     * getConvertingAttribute) ; photo retouchée dont le scan d'origine est
     * gardé (voir getRetouchedAttribute).
     */
    protected $appends = ['converting', 'retouched'];

    /** Chemins de stockage du scan d'origine : jamais envoyés au navigateur. */
    protected $hidden = ['original_scan_path', 'original_scan_preview_path'];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected function casts(): array
    {
        return [
            'uploaded_at' => 'datetime',
            'taken_at' => 'datetime',
            // Le driver pgsql renvoie les colonnes float/numeric en string
            'fps' => 'float',
            'clip_start' => 'float',
            'clip_end' => 'float',
            'thumbnail_at' => 'float',
            'is_source' => 'boolean',
            'is_document' => 'boolean',
            'text_checked_at' => 'datetime',
            'text_reviewed_at' => 'datetime',
            'converting_since' => 'datetime',
            'retouched_at' => 'datetime',
        ];
    }

    /**
     * Photo retouchée (usure corrigée) dont le scan d'origine est gardé : on
     * peut basculer de l'une à l'autre (/media/{id}/file/scan).
     */
    public function getRetouchedAttribute(): bool
    {
        return ! empty($this->attributes['original_scan_path']);
    }

    /**
     * Vidéo en cours de conversion (MP4 optimisé, version web) : pas encore
     * lisible. Au-delà de 6 h, on considère la conversion abandonnée.
     */
    public function getConvertingAttribute(): bool
    {
        return $this->converting_since !== null && $this->converting_since->gt(now()->subHours(6));
    }

    /** Pose ou retire le repère de conversion, sans toucher aux dates de modification. */
    public function markConverting(bool $on): void
    {
        $this->forceFill(['converting_since' => $on ? now() : null])->saveQuietly();
    }

    /**
     * Get the user that uploaded the media.
     */
    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Vidéo source dont ce média est un clip (null si média normal).
     */
    public function sourceMedia()
    {
        return $this->belongsTo(Media::class, 'source_media_id');
    }

    /**
     * Clips découpés à partir de ce média (si c'est une vidéo source).
     */
    public function clips()
    {
        return $this->hasMany(Media::class, 'source_media_id');
    }

    /**
     * Get the media's metadata.
     */
    public function metadata()
    {
        return $this->hasOne(MediaMetadata::class);
    }

    /**
     * Get the media's conversions (thumbnails, etc).
     */
    public function conversions()
    {
        return $this->hasMany(MediaConversion::class);
    }

    /**
     * Get all tags for this media.
     */
    public function tags()
    {
        return $this->morphToMany(Tag::class, 'taggable');
    }

    /**
     * Get the albums this media belongs to.
     */
    public function albums()
    {
        return $this->belongsToMany(Album::class, 'album_media')
            ->withPivot('order', 'added_by_rules', 'added_by')
            ->withTimestamps();
    }

    /**
     * Foyers dans lesquels ce média est partagé.
     */
    public function households()
    {
        return $this->belongsToMany(Household::class, 'household_media')
            ->withPivot('added_by')
            ->withTimestamps();
    }

    /**
     * Get the people tagged in this media.
     */
    public function people()
    {
        return $this->belongsToMany(Person::class, 'media_person')
            ->withPivot('face_coordinates', 'fiche_status', 'fiche_added_by', 'self_tag')
            ->withTimestamps();
    }

    /**
     * Get the detected faces in this media.
     */
    public function detectedFaces()
    {
        return $this->hasMany(DetectedFace::class);
    }

    /**
     * Mémos vocaux racontant ce média.
     */
    public function voiceNotes()
    {
        return $this->hasMany(VoiceNote::class)->orderBy('created_at');
    }

    /** Souvenirs à écouter seulement (télévision) : pas ceux écrits. */
    public function recordedNotes()
    {
        return $this->voiceNotes()->whereNotNull('file_path');
    }

    /**
     * Médias accessibles par $user : ceux qu'il possède, ou présents dans un
     * album accessible (public / accès accordé / tagué). La galerie reste
     * privée : un média hors album partagé n'est visible que du propriétaire.
     */
    /** Précisions de date possibles (null = exacte). */
    public const DATE_PRECISIONS = ['day', 'month', 'year', 'decade'];

    /**
     * Ramène une date au début de la période connue (mois, année, décennie),
     * à midi ; la précision dit ce qu'on affiche (« années 1970 »).
     */
    public static function normalizeTakenAt(?string $date, ?string $precision): ?string
    {
        if ($date === null || $date === '') {
            return null;
        }
        $d = \Illuminate\Support\Carbon::parse($date);

        return match ($precision) {
            'month' => $d->startOfMonth()->setTime(12, 0)->format('Y-m-d H:i:s'),
            'year' => $d->startOfYear()->setTime(12, 0)->format('Y-m-d H:i:s'),
            'decade' => $d->setDate(intdiv($d->year, 10) * 10, 1, 1)->setTime(12, 0)->format('Y-m-d H:i:s'),
            // Jour sans heure (date seule, ou heure laissée vide) : midi, pas
            // minuit qui ferait glisser la photo au jour d'avant selon le fuseau.
            default => (preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($date)) ? $d->setTime(12, 0) : $d)->format('Y-m-d H:i:s'),
        };
    }

    /**
     * Date connue au jour près : seules ces photos font les « souvenirs du
     * jour » et « il y a N ans cette semaine » (une photo des « années 1970 »
     * ne doit pas ressortir chaque 1er janvier).
     */
    public function scopeExactDate($query)
    {
        return $query->where(fn ($q) => $q->whereNull('media.taken_at_precision')->orWhere('media.taken_at_precision', 'day'));
    }

    public function scopeAccessibleBy($query, ?User $user)
    {
        if (! $user) {
            return $query->whereRaw('1 = 0');
        }

        // Invité temporaire : UNIQUEMENT les médias de la fiche invitée
        // (taggés, ou illustrant l'un de ses moments de vie) — ni albums
        // partagés, ni cercles.
        if ($user->isGuest()) {
            $guestPerson = $user->guest_person_id ?? '';

            return $query->where(function ($q) use ($guestPerson) {
                $q->whereHas('people', fn ($p) => $p->where('people.id', $guestPerson))
                    ->orWhereIn('id', DB::table('life_event_media')
                        ->join('life_events', 'life_events.id', '=', 'life_event_media.life_event_id')
                        ->where('life_events.person_id', $guestPerson)
                        ->select('life_event_media.media_id'));
            });
        }

        // Albums accessibles calculés à part (requête rapide, quelques ms) :
        // combinée en OU dans la requête des médias, PostgreSQL recalculait
        // la règle des albums pour toute la table album_media (≈ 1,5 s pour
        // un compte non admin sur les données réelles). Même ensemble.
        $albumIds = \App\Support\RequestMemo::remember("albums:{$user->id}",
            fn () => Album::query()->accessibleBy($user)->pluck('albums.id')->all());
        // Partagé avec une branche de l'arbre dont le compte fait partie.
        $branchIds = app(\App\Services\BranchAccess::class)->sharedIds($user, \App\Models\BranchShare::MEDIA);

        return $query->where(function ($q) use ($user, $albumIds, $branchIds) {
            $q->where('user_id', $user->id)
                ->orWhereHas('albums', fn ($a) => $a->whereIn('albums.id', $albumIds))
                // Branche foyer : média partagé dans un foyer dont le viewer
                // est membre (pivot household_media).
                ->orWhereHas('households', fn ($h) => $h->whereIn('households.id', $user->householdIds()))
                // Publié sur la fiche d'une personne que le viewer peut voir
                // (« Ajouter à la fiche », validé par elle si elle a un compte).
                ->orWhereHas('people', fn ($p) => $p->where('media_person.fiche_status', \App\Services\FichePublisher::PUBLISHED)
                    ->whereIn('people.id', Person::visibleTo($user)->select('people.id')));

            // « Les photos de moi » : on voit les photos où sa fiche est
            // identifiée, où qu'elles soient — mais pas le reste de l'album.
            // Sauf si elle s'y est mise toute seule (cf. SelfTags).
            if ($user->person_id) {
                $q->orWhereHas('people', fn ($p) => $p->where('people.id', $user->person_id)
                    ->where(fn ($t) => $t->whereNull('media_person.self_tag')->orWhere('media_person.self_tag', \App\Services\SelfTags::CONFIRMED)));
            }
            if ($branchIds) {
                $q->orWhereIn('media.id', $branchIds);
            }
        });
    }

    /**
     * Médias du CONTEXTE courant (filtre d'affichage, toujours inclus dans
     * accessibleBy). Famille : tout ce que le compte voit. Cercle d'amis :
     * les « photos du cercle » — partagées au cercle, dans un album partagé au
     * cercle, dans un album où un ami du cercle est identifié, ou montrant un
     * ami du cercle. Sa propre présence ne compte pas (sinon toutes ses
     * photos de famille y entreraient).
     */
    /** Écarte les vidéos découpées en clips (leurs clips les remplacent). */
    public function scopeWithoutClipSources($query)
    {
        return $query->where('media.is_source', false);
    }

    /**
     * Ni document, ni page de texte photographiée (registre, lettre) : ce qu'on
     * peut mettre en vedette dans un souvenir du jour ou un diaporama.
     */
    public function scopeNotAText($query)
    {
        return $query->where('media.type', '!=', 'document')->where('media.is_document', false)
            ->where(fn ($q) => $q->whereNull('media.transcription')->orWhere('media.transcription', ''));
    }

    /** Peut faire l'objet d'une question de la mémoire familiale (cf. albums.no_questions). */
    public function scopeAskable($query)
    {
        return $query->whereDoesntHave('albums', fn ($q) => $q->where('no_questions', true));
    }

    public function scopeInContext($query, User $user)
    {
        // Une vidéo découpée en clips ne s'affiche plus dans les listes : ses
        // clips la remplacent (on la retrouve depuis chacun d'eux).
        $query->accessibleBy($user)->where('media.is_source', false);

        $circle = $user->currentCircle();
        if (! $circle?->isFriends()) {
            // Famille : tout ce que le compte voit, SAUF ce qui n'est partagé
            // qu'avec des cercles d'amis (album ou partage direct) — les deux
            // mondes sont séparés dans les deux sens.
            $query->exceptFriendsOnly();

            // Plusieurs familles : ce qui n'est partagé (directement ou par un
            // album) qu'avec ses autres familles reste chez elles.
            $others = $user->otherFamilyCircleIds();
            if ($others && $circle) {
                $tied = fn (array $ids) => fn ($w) => $w
                    ->whereHas('households', fn ($h) => $h->whereIn('households.id', $ids))
                    ->orWhereHas('albums', fn ($a) => $a->whereHas('households', fn ($h) => $h->whereIn('households.id', $ids)));
                $query->where(fn ($w) => $w->whereNot($tied($others))->orWhere($tied([$circle->id])));

                // Partagée avec aucune famille (publiée sur une fiche, partage
                // par branche, album privé confié…) : seulement si une personne
                // dessus, ou la racine de la branche, est de la famille affichée.
                $here = Person::inContext($user)->select('people.id');
                $branchRoots = fn (string $type) => DB::table('branch_shares')->where('shareable_type', $type)
                    ->whereIn('person_id', Person::inContext($user)->select('people.id'))->select('shareable_id');
                $query->where(fn ($w) => $w
                    ->whereHas('households')
                    ->orWhereHas('albums', fn ($a) => $a->whereHas('households'))
                    ->orWhere('media.user_id', $user->id)
                    ->orWhereHas('people', fn ($p) => $p->whereIn('people.id', $here))
                    ->orWhereIn('media.id', $branchRoots('media'))
                    ->orWhereHas('albums', fn ($a) => $a->whereIn('albums.id', $branchRoots('album'))));
            }

            return $query;
        }

        $friendIds = $circle->people()
            ->when($user->person_id, fn ($q) => $q->where('people.id', '!=', $user->person_id))
            ->pluck('people.id');

        return $query->where(function ($w) use ($circle, $friendIds) {
            $w->whereHas('households', fn ($h) => $h->whereKey($circle->id))
                ->orWhereHas('people', fn ($p) => $p->whereIn('people.id', $friendIds))
                ->orWhereHas('albums', fn ($a) => $a->where(fn ($x) => $x
                    ->whereHas('households', fn ($h) => $h->whereKey($circle->id))
                    ->orWhereHas('media.people', fn ($p) => $p->whereIn('people.id', $friendIds))));
        });
    }

    /**
     * Monde « famille » : écarte les médias partagés UNIQUEMENT avec des
     * cercles d'amis (partage direct, ou seulement dans des albums réservés
     * aux amis). À combiner avec accessibleBy (cf. inContext, lettre famille).
     */
    public function scopeExceptFriendsOnly($query)
    {
        $friendsOnly = fn ($q) => $q->whereHas('households', fn ($h) => $h->where('kind', Household::KIND_FRIENDS))
            ->whereDoesntHave('households', fn ($h) => $h->where('kind', Household::KIND_FAMILY));

        return $query
            ->whereNot(fn ($w) => $w->whereHas('albums', $friendsOnly)
                ->whereDoesntHave('albums', fn ($a) => $a->whereNot($friendsOnly)))
            ->whereNot($friendsOnly);
    }

    /**
     * Get a human-readable resolution label based on video height.
     */
    public function getResolutionLabelAttribute(): ?string
    {
        if (! $this->height) {
            return null;
        }

        return match (true) {
            $this->height >= 2160 => '4K',
            $this->height >= 1080 => '1080p',
            $this->height >= 720  => '720p',
            default               => "{$this->height}p",
        };
    }
}
