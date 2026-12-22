<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class ProfileController extends Controller
{
    /**
     * Page unique du compte : consultation et modification fusionnées
     * (l'ancienne route /profile/edit redirige ici).
     */
    public function show()
    {
        return Inertia::render('Profile/Show', [
            'user' => Auth::user(),
            'pushSubscriptions' => PushController::subscriptionList(Auth::user()),
            'newsletter' => Auth::user()->wantsNewsletter(),
            'newsletterFriends' => Auth::user()->newsletterEdition() === \App\Models\Household::KIND_FRIENDS,
        ]);
    }

    /**
     * Update the user's profile.
     */
    public function update(Request $request)
    {
        $user = Auth::user();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique('users')->ignore($user->id)],
            'share_address_with_household' => ['nullable', 'boolean'],
            'open_new_albums' => ['nullable', 'boolean'],
            // Changer d'adresse e-mail (= identifiant et lien de connexion)
            // demande le mot de passe actuel.
            'current_password' => [Rule::requiredIf(fn () => strcasecmp((string) $request->input('email'), $user->email) !== 0), 'nullable', 'current_password'],
        ], [
            'current_password.required' => __('Saisissez votre mot de passe actuel pour changer d\'adresse e-mail.'),
            'current_password.current_password' => __('Mot de passe actuel incorrect.'),
        ]);
        unset($validated['current_password']);

        // Options du profil, rangées dans preferences.
        foreach (['share_address_with_household', 'open_new_albums'] as $option) {
            if ($request->has($option)) {
                $validated['preferences'] = array_merge($validated['preferences'] ?? $user->preferences ?? [], [
                    $option => (bool) $validated[$option],
                ]);
            }
            unset($validated[$option]);
        }

        $user->update($validated);

        return back()->with('success', __('Profil mis à jour avec succès.'));
    }

    /**
     * Update the user's password.
     */
    public function updatePassword(Request $request)
    {
        $validated = $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        Auth::user()->update([
            'password' => Hash::make($validated['password']),
        ]);

        return back()->with('success', __('Mot de passe mis à jour avec succès.'));
    }
}
