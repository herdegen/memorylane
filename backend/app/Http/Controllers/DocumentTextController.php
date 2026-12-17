<?php

namespace App\Http\Controllers;

use App\Models\Media;
use App\Models\MediaChange;
use App\Models\MediaTextNote;
use App\Models\User;
use App\Services\DocumentText;
use App\Services\MediaHistory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * Liseuse des documents : tout membre qui voit le document corrige un
 * paragraphe de son texte (chaque version est gardée et peut être rétablie),
 * signale un doute en marge, ou marque un texte lu automatiquement comme relu.
 */
class DocumentTextController extends Controller
{
    public function updateParagraph(Request $request, Media $media, int $index, MediaHistory $history)
    {
        Gate::authorize('editDetails', $media);
        $data = $request->validate([
            'before' => 'required|string|max:100000',
            'after' => 'required|string|max:100000',
        ]);
        $after = DocumentText::clean($data['after']);
        abort_if($after === '', 422, __('Le paragraphe ne peut pas être vide.'));
        abort_if(DocumentText::looksLikeMarker($after), 422, __('Un paragraphe ne peut pas commencer par « Page » suivi d’un numéro, ni par « Traduction ».'));

        return DB::transaction(function () use ($media, $index, $data, $after, $history, $request) {
            $media = Media::whereKey($media->id)->lockForUpdate()->firstOrFail();
            $current = DocumentText::paragraph($media->transcription, $index);
            abort_unless($current, 404, __('Ce paragraphe n’existe plus.'));
            if ($current['text'] === $after) {
                return response()->json(['paragraph' => self::paragraphPayload($current), 'change' => null]);
            }
            $text = DocumentText::replace($media->transcription, $index, $data['before'], $after);
            if ($text === null) {
                return response()->json([
                    'message' => __('Quelqu’un a modifié ce paragraphe entre-temps. Voici sa version : reprenez votre correction dessus.'),
                    'paragraph' => self::paragraphPayload($current),
                ], 409);
            }

            $media->update(['transcription' => $text]);
            $change = $history->log($media, 'text_edited', [
                'index' => $index,
                'page' => $current['page'],
                'lang' => $current['lang'],
                'before' => $current['text'],
                'after' => $after,
            ]);
            // Les doutes posés sur ce paragraphe le retrouvent sous son nouveau texte.
            MediaTextNote::where('media_id', $media->id)->where('paragraph', $index)
                ->update(['excerpt' => Str::limit($after, 120, '')]);

            return response()->json([
                'paragraph' => self::paragraphPayload(DocumentText::paragraph($text, $index)),
                'change' => $change ? self::versionPayload($change->load('user:id,name')) : null,
            ]);
        });
    }

    /** Marque le texte comme relu (ou le remet « à relire »). */
    public function review(Request $request, Media $media, MediaHistory $history)
    {
        Gate::authorize('editDetails', $media);
        $reviewed = (bool) $request->validate(['reviewed' => 'required|boolean'])['reviewed'];
        $media->forceFill([
            'text_reviewed_at' => $reviewed ? now() : null,
            'text_reviewed_by' => $reviewed ? $request->user()->id : null,
        ])->save();
        $history->log($media, 'text_reviewed', ['reviewed' => $reviewed]);

        return response()->json(['reviewed' => self::reviewedPayload($media->fresh())]);
    }

    public function storeNote(Request $request, Media $media)
    {
        Gate::authorize('editDetails', $media);
        $data = $request->validate([
            'paragraph' => 'nullable|integer|min:0',
            'kind' => 'required|in:'.implode(',', MediaTextNote::KINDS),
            'body' => 'nullable|string|max:2000',
        ]);
        $paragraph = isset($data['paragraph']) ? DocumentText::paragraph($media->transcription, $data['paragraph']) : null;
        abort_if(isset($data['paragraph']) && ! $paragraph, 404, __('Ce paragraphe n’existe plus.'));
        abort_if($data['kind'] === 'other' && blank($data['body'] ?? null), 422, __('Dites en quelques mots ce qui ne va pas.'));

        $note = MediaTextNote::create([
            'media_id' => $media->id,
            'user_id' => $request->user()->id,
            'paragraph' => $paragraph['i'] ?? null,
            'excerpt' => $paragraph ? Str::limit($paragraph['text'], 120, '') : null,
            'kind' => $data['kind'],
            'body' => filled($data['body'] ?? null) ? trim($data['body']) : null,
        ]);

        return response()->json(['note' => self::notePayload($note->load('user:id,name'), $request->user())], 201);
    }

    /** Doute levé (ou rouvert) : par n'importe quel membre qui peut corriger. */
    public function resolveNote(Request $request, MediaTextNote $note)
    {
        Gate::authorize('editDetails', $note->media);
        $resolved = (bool) $request->validate(['resolved' => 'required|boolean'])['resolved'];
        $note->forceFill([
            'resolved_at' => $resolved ? now() : null,
            'resolved_by' => $resolved ? $request->user()->id : null,
        ])->save();

        return response()->json(['note' => self::notePayload($note->load('user:id,name', 'resolvedBy:id,name'), $request->user())]);
    }

    public function destroyNote(Request $request, MediaTextNote $note)
    {
        abort_unless(self::canDeleteNote($request->user(), $note), 403);
        $note->delete();

        return response()->json(['message' => __('Doute supprimé.')]);
    }

    /**
     * Ce qu'il faut à la liseuse (page du document) : texte découpé, doutes,
     * versions de chaque paragraphe, état de relecture.
     */
    public static function reader(Media $media, User $viewer): array
    {
        $parsed = DocumentText::parse($media->transcription);

        $versions = MediaChange::where('media_id', $media->id)
            ->where('action', 'text_edited')
            ->with('user:id,name')
            ->latest('created_at')
            ->limit(500)
            ->get()
            ->groupBy(fn (MediaChange $c) => (int) ($c->diff['index'] ?? -1))
            ->map(fn ($changes) => $changes->map(fn ($c) => self::versionPayload($c))->values());

        return [
            'paragraphs' => array_map(fn ($p) => self::paragraphPayload($p), $parsed['paragraphs']),
            'pages' => $parsed['pages'],
            'bilingual' => $parsed['bilingual'],
            'source' => $media->transcription_source,
            'reviewed' => self::reviewedPayload($media),
            'notes' => MediaTextNote::where('media_id', $media->id)
                ->with('user:id,name', 'resolvedBy:id,name')
                ->orderBy('created_at')
                ->get()
                ->map(fn ($n) => self::notePayload($n, $viewer))
                ->values(),
            // Versions par paragraphe : { "12": [ {before, after, by, at}, … ] }
            'versions' => (object) $versions->all(),
        ];
    }

    private static function reviewedPayload(Media $media): ?array
    {
        if (! $media->text_reviewed_at) {
            return null;
        }
        $by = $media->text_reviewed_by ? User::find($media->text_reviewed_by)?->name : null;

        return ['at' => $media->text_reviewed_at->toIso8601String(), 'by' => $by ? self::firstName($by) : null];
    }

    private static function versionPayload(MediaChange $c): array
    {
        return [
            'id' => $c->id,
            'before' => $c->diff['before'] ?? null,
            'after' => $c->diff['after'] ?? null,
            'by' => $c->user ? self::firstName($c->user->name) : __('Quelqu’un'),
            'at' => $c->created_at?->toIso8601String(),
            'reverted' => $c->reverted_at !== null,
        ];
    }

    private static function notePayload(MediaTextNote $n, User $viewer): array
    {
        return [
            'id' => $n->id,
            'paragraph' => $n->paragraph,
            'excerpt' => $n->excerpt,
            'kind' => $n->kind,
            'body' => $n->body,
            'by' => $n->user ? self::firstName($n->user->name) : __('Quelqu’un'),
            'at' => $n->created_at?->toIso8601String(),
            'resolved' => $n->resolved_at !== null,
            'resolved_by' => $n->resolvedBy ? self::firstName($n->resolvedBy->name) : null,
            'can_delete' => self::canDeleteNote($viewer, $n),
        ];
    }

    private static function canDeleteNote(User $user, MediaTextNote $n): bool
    {
        return $user->isAdmin() || ($user->hasPermission('comments.moderate') && $n->media && Gate::forUser($user)->allows('view', $n->media))
            || $n->user_id === $user->id || $n->media?->user_id === $user->id;
    }

    private static function paragraphPayload(array $p): array
    {
        return ['i' => $p['i'], 'page' => $p['page'], 'lang' => $p['lang'], 'text' => $p['text']];
    }

    private static function firstName(string $name): string
    {
        return strtok($name, ' ') ?: $name;
    }
}
