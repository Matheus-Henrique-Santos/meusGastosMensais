<?php

namespace App\Http\Controllers;

use App\Households\HouseholdAccess;
use App\Households\HouseholdError;
use App\Households\Households;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The page behind the link in the invitation e-mail. Guests are sent to log in (or sign
 * up) first and come back here; accepting needs a POST, so link previews in mail clients
 * never accept on the person's behalf.
 */
class InvitationController extends Controller
{
    public function show(Request $request, string $token, Households $households, HouseholdAccess $access): View
    {
        $invitation = $households->pendingInvitation($token);
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return view('invitations.show', [
            'token' => $token,
            'invitation' => $invitation,
            'household' => $invitation?->household()->value('name'),
            'inviter' => $invitation?->inviter()->value('name'),
            'forSomeoneElse' => $invitation !== null && mb_strtolower($user->email) !== $invitation->email,
            'alreadyInHousehold' => $access->membership($user) !== null,
        ]);
    }

    public function accept(Request $request, string $token, Households $households): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        try {
            $household = $households->accept($user, $token);
        } catch (HouseholdError $e) {
            return redirect()->route('invitations.show', ['token' => $token])->with('error', $e->getMessage());
        }

        return redirect()->route('households.index')->with('status', "Bem-vindo à família {$household->name}!");
    }
}
