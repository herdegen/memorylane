<?php

namespace App\Http\Controllers;

use App\Models\Album;
use App\Models\AlbumShareRequest;
use App\Models\Household;
use App\Models\User;
use App\Notifications\Push\AlbumShareAccepted;
use App\Notifications\Push\AlbumShareRequested;
use App\Notifications\Push\PushNotification;
use App\Services\PushNotifier;
use Illuminate\Http\Request;

/**
 * Partager un album avec une autre famille. Le propriétaire (ou l'admin) le
 * fait directement ; un autre membre envoie une demande au propriétaire, qui
 * accepte ou refuse. Le demandeur peut annuler tant qu'elle attend.
 */
class AlbumShareRequestController extends Controller
{
    /**
     * Faut-il l'accord du propriétaire ? Oui quand on n'est ni propriétaire ni
     * admin, que le cercle visé est une famille et que l'album appartient
     * déjà à une autre famille (sinon : partage direct, comme avant).
     */
    public static function needsOwner(User $user, Album $album, Household $household): bool
    {
        if ($album->user_id === $user->id || $user->isAdmin() || $household->isFriends()) {
            return false;
        }

        return $album->households()
            ->where('households.kind', Household::KIND_FAMILY)
            ->where('households.id', '!=', $household->id)
            ->exists();
    }

    /** Ouvre la demande (une seule par album et par famille) et prévient le propriétaire. */
    public static function open(User $user, Album $album, Household $household): AlbumShareRequest
    {
        $request = AlbumShareRequest::firstOrCreate(
            ['album_id' => $album->id, 'household_id' => $household->id],
            ['requested_by' => $user->id],
        );

        if ($request->wasRecentlyCreated && $album->user) {
            app(PushNotifier::class)->social(
                $album->user,
                new AlbumShareRequested(PushNotification::firstName($user->name), $album->name, $household->name),
                $user,
            );
        }

        return $request;
    }

    public function accept(Request $request, AlbumShareRequest $shareRequest, PushNotifier $push)
    {
        $album = $shareRequest->album;
        abort_unless($this->decides($request->user(), $album), 403);

        // Le demandeur pourra lui aussi retirer l'album de sa famille.
        $album->households()->syncWithoutDetaching([
            $shareRequest->household_id => ['granted_by' => $shareRequest->requested_by],
        ]);
        $requester = $shareRequest->requester;
        $household = $shareRequest->household;
        $shareRequest->delete();

        if ($requester && $requester->id !== $request->user()->id) {
            $push->social(
                $requester,
                new AlbumShareAccepted(PushNotification::firstName($request->user()->name), $album->name, $album->id, $household->name),
                $request->user(),
            );
        }

        return response()->json(['message' => __('L\'album est partagé avec :circle.', ['circle' => $household->name])]);
    }

    public function refuse(Request $request, AlbumShareRequest $shareRequest)
    {
        abort_unless($this->decides($request->user(), $shareRequest->album), 403);
        $shareRequest->delete();

        return response()->json(['message' => __('Demande refusée.')]);
    }

    public function cancel(Request $request, AlbumShareRequest $shareRequest)
    {
        abort_unless($shareRequest->requested_by === $request->user()->id, 403);
        $shareRequest->delete();

        return response()->json(['message' => __('Demande annulée.')]);
    }

    private function decides(User $user, ?Album $album): bool
    {
        return $album && ($album->user_id === $user->id || $user->isAdmin());
    }
}
