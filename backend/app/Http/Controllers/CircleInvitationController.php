<?php

namespace App\Http\Controllers;

use App\Models\CircleInvitation;
use App\Models\Household;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Réponse d'un compte à une invitation dans un cercle, et retrait par le cercle. */
class CircleInvitationController extends Controller
{
    public function accept(Request $request, CircleInvitation $invitation)
    {
        $user = $request->user();
        $this->ensureMine($user, $invitation);

        DB::transaction(function () use ($invitation, $user) {
            $invitation->household->addMember($user, $invitation->inviter ?? $user);
            $invitation->delete();
        });

        return response()->json([
            'message' => __('Bienvenue dans « :circle ».', ['circle' => $invitation->household->name]),
            'url' => route('households.show', $invitation->household_id),
        ]);
    }

    public function decline(Request $request, CircleInvitation $invitation)
    {
        $this->ensureMine($request->user(), $invitation);
        $invitation->update(['declined_at' => now()]);

        return response()->json(['message' => __('Invitation refusée.')]);
    }

    /** Annulée par celui qui l'a envoyée ou un responsable du cercle. */
    public function cancel(Request $request, Household $household, CircleInvitation $invitation)
    {
        abort_unless($invitation->household_id === $household->id && $invitation->declined_at === null, 404);
        abort_unless($household->isManagedBy($request->user()) || $invitation->invited_by === $request->user()->id, 403);
        $invitation->delete();

        return response()->json(['message' => __('Invitation annulée.')]);
    }

    private function ensureMine(User $user, CircleInvitation $invitation): void
    {
        abort_unless($invitation->user_id === $user->id && $invitation->declined_at === null, 404);
    }
}
