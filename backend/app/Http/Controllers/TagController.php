<?php

namespace App\Http\Controllers;

use App\Models\Tag;
use App\Models\Media;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

class TagController extends Controller
{
    /**
     * Display a listing of all tags.
     */
    public function index(Request $request)
    {
        // Les tags des photos qu'il peut voir (plusieurs familles sur une
        // installation : pas les tags ni les nombres des autres), comptés sur
        // ces photos ; un tag pas encore utilisé reste proposé.
        $user = $request->user();
        $query = $user->isAdmin()
            ? Tag::withCount('media')
            : Tag::query()
                ->where(fn ($q) => $q->whereHas('media', fn ($m) => $m->accessibleBy($user))->orWhereDoesntHave('media'))
                ->withCount(['media' => fn ($m) => $m->accessibleBy($user)]);

        // Search by name if provided
        if ($request->has('search')) {
            $query->whereUnaccentLike('name', (string) $request->search);
        }

        $tags = $query->orderBy('name')->get();

        if ($request->wantsJson()) {
            return response()->json($tags);
        }

        return Inertia::render('Tags/Index', [
            'tags' => $tags,
        ]);
    }

    /**
     * Store a newly created tag.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255|unique:tags,name',
            'color' => 'nullable|string|max:7',
        ]);

        $tag = Tag::create($validated);

        if ($request->wantsJson()) {
            return response()->json([
                'message' => 'Tag created successfully',
                'tag' => $tag,
            ], 201);
        }

        return redirect()->back()->with('success', __('Tag créé avec succès'));
    }

    /**
     * Update the specified tag.
     */
    public function update(Request $request, Tag $tag)
    {
        // Les tags sont globaux (partagés entre tous les comptes) :
        // seul un admin peut les renommer ou les supprimer.
        $this->authorizeTag($request->user(), $tag);

        $validated = $request->validate([
            'name' => 'required|string|max:255|unique:tags,name,' . $tag->id,
            'color' => 'nullable|string|max:7',
        ]);

        $tag->update($validated);

        if ($request->wantsJson()) {
            return response()->json([
                'message' => 'Tag updated successfully',
                'tag' => $tag,
            ]);
        }

        return redirect()->back()->with('success', __('Tag modifié avec succès'));
    }

    /**
     * Remove the specified tag.
     */
    public function destroy(Request $request, Tag $tag)
    {
        $this->authorizeTag($request->user(), $tag);

        $tag->delete();

        if ($request->wantsJson()) {
            return response()->json([
                'message' => 'Tag deleted successfully',
            ]);
        }

        return redirect()->back()->with('success', __('Tag supprimé avec succès'));
    }

    /**
     * Attach a tag to a media.
     */
    public function attach(Request $request)
    {
        $validated = $request->validate([
            'media_id' => 'required|exists:media,id',
            'tag_id' => 'required|exists:tags,id',
        ]);

        $media = Media::findOrFail($validated['media_id']);
        Gate::authorize('update', $media);

        // Attach tag if not already attached
        if (!$media->tags()->where('tag_id', $validated['tag_id'])->exists()) {
            $media->tags()->attach($validated['tag_id']);
        }

        return response()->json([
            'message' => 'Tag attached successfully',
        ]);
    }

    /**
     * Detach a tag from a media.
     */
    public function detach(Request $request)
    {
        $validated = $request->validate([
            'media_id' => 'required|exists:media,id',
            'tag_id' => 'required|exists:tags,id',
        ]);

        $media = Media::findOrFail($validated['media_id']);
        Gate::authorize('update', $media);

        $media->tags()->detach($validated['tag_id']);

        return response()->json([
            'message' => 'Tag detached successfully',
        ]);
    }

    /**
     * Get tags for a specific media.
     */
    public function mediaTags(Media $media)
    {
        Gate::authorize('view', $media);

        $tags = $media->tags;

        return response()->json($tags);
    }

    /** Gérer un tag : l'admin ; un rôle « tags », seulement ceux de photos qu'il voit (ou inutilisés). */
    private function authorizeTag(\App\Models\User $user, Tag $tag): void
    {
        abort_unless($user->hasPermission('tags.manage'), 403);
        abort_unless($user->isAdmin() || Tag::whereKey($tag->id)
            ->where(fn ($q) => $q->whereHas('media', fn ($m) => $m->accessibleBy($user))->orWhereDoesntHave('media'))->exists(), 403);
    }
}
