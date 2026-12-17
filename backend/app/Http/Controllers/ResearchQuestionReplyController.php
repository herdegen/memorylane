<?php

namespace App\Http\Controllers;

use App\Models\ResearchQuestion;
use App\Models\ResearchQuestionReply;
use Illuminate\Http\Request;

/** « Je sais quelque chose » sur une question de recherche (fiche ou accueil). */
class ResearchQuestionReplyController extends Controller
{
    public function store(Request $request, ResearchQuestion $question)
    {
        abort_unless($question->isOpenFor($request->user()), 404);
        $data = $request->validate(['body' => 'required|string|max:5000']);
        $question->replies()->create(['user_id' => $request->user()->id, 'body' => trim($data['body'])]);

        return back()->with('success', __('Merci, c’est noté : on regarde ça de près'));
    }

    public function destroy(Request $request, ResearchQuestionReply $reply)
    {
        abort_unless($reply->user_id === $request->user()->id || $request->user()->hasPermission('comments.moderate'), 403);
        $reply->delete();

        return back()->with('success', __('Réponse retirée'));
    }
}
