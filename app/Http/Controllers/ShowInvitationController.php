<?php

namespace App\Http\Controllers;

use App\Models\Invitation;
use App\Models\School;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use SensitiveParameter;

class ShowInvitationController extends Controller
{
    public const string SESSION_TOKENS_KEY = 'pending_invitation_token_hashes';

    private const int MAX_SESSION_SLOTS = 10;

    /**
     * Validate a raw invitation token, store only its SHA-256 hash in a per-tab session slot,
     * and redirect away from the token URL.
     */
    public function __invoke(#[SensitiveParameter] string $token): RedirectResponse|Response
    {
        if (preg_match('/^[A-Za-z0-9]{32,64}\z/', $token) !== 1) {
            return response()->view('invitations.invalid');
        }

        $tokenHash = Invitation::hashToken($token);
        $invitation = Invitation::findPendingByTokenHash($tokenHash);
        $invitation?->loadMissing('school');

        if (! $invitation instanceof Invitation
            || ! ($invitation->school instanceof School)
            || ! $invitation->school->isActive()) {
            return response()->view('invitations.invalid');
        }

        $rawSlots = session(self::SESSION_TOKENS_KEY, []);
        /** @var array<string, string> $slots */
        $slots = [];

        if (is_array($rawSlots)) {
            foreach ($rawSlots as $existingSlot => $existingTokenHash) {
                if (is_string($existingSlot)
                    && is_string($existingTokenHash)
                    && preg_match('/^[a-f0-9]{64}\z/', $existingTokenHash) === 1) {
                    $slots[$existingSlot] = $existingTokenHash;
                }
            }
        }

        $slot = null;

        foreach ($slots as $existingSlot => $existingTokenHash) {
            if (hash_equals($existingTokenHash, $tokenHash)) {
                $slot = $existingSlot;

                break;
            }
        }

        if ($slot === null) {
            if (count($slots) >= self::MAX_SESSION_SLOTS) {
                $slots = array_slice($slots, -(self::MAX_SESSION_SLOTS - 1), null, true);
            }

            $slot = Str::random(24);
            $slots[$slot] = $tokenHash;
            session()->put(self::SESSION_TOKENS_KEY, $slots);
        }

        return to_route('invitations.accept', ['slot' => $slot]);
    }
}
