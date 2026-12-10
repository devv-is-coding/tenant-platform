<?php

namespace App\Http\Controllers;

use App\Models\ChatRequest;
use App\Models\User;
use App\Services\Chat\FirestoreChats;
use App\Services\Firebase\FirebaseAccounts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * A Firebase custom token the staff chat inbox signs in to Firestore with
 * (CP-16): uid `staff:{id}`, with the agency and the role as claims, which
 * the security rules check before showing a chat or taking a reply.
 *
 * Not plan-gated: a downgraded agency's staff still read their closed
 * chats. Posting needs an active chat, which needs the Chat feature to take.
 */
class ChatTokenController extends Controller
{
    public function __invoke(Request $request, FirebaseAccounts $firebase): JsonResponse
    {
        Gate::authorize('viewAny', ChatRequest::class);

        $staff = $request->user();
        abort_unless($staff instanceof User, 403);

        $token = $firebase->createCustomToken(FirestoreChats::staffUid($staff->id), [
            'tenant' => (string) tenant()?->getTenantKey(),
            'role' => strtolower($staff->role->name),
        ]);

        return response()->json(['token' => $token]);
    }
}
