<?php

namespace App\Http\Controllers;

use App\Models\Media;
use App\Models\Person;
use App\Services\SelfTags;
use Illuminate\Http\Request;

/** Quelqu'un s'est identifié sur ma photo : c'est bien lui, ou non. */
class SelfTagController extends Controller
{
    public function __invoke(Request $request, SelfTags $tags, Media $media, string $person)
    {
        abort_unless($media->user_id === $request->user()->id || $request->user()->isAdmin(), 403);
        $confirm = (bool) $request->validate(['confirm' => ['required', 'boolean']])['confirm'];
        $tags->decide($media, Person::findOrFail($person), $confirm);

        return response()->json(['message' => $confirm ? __('Identification confirmée.') : __('Identification retirée de la photo.')]);
    }
}
