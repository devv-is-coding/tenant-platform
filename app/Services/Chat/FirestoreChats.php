<?php

namespace App\Services\Chat;

use App\Models\ChatRequest;
use App\Models\User;
use App\Services\Firebase\GoogleAccessToken;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

/**
 * Writes each chat's header document to Firestore, at `chats/{public_id}`:
 * whose chat it is and where it stands. The security rules (firestore.rules)
 * read it to decide who may read the chat's messages and post to it, so the
 * app and the staff inbox never write the header themselves.
 */
class FirestoreChats
{
    public function __construct(private GoogleAccessToken $accessToken) {}

    /**
     * Whether a Firebase project is set up to write to.
     */
    public function isConfigured(): bool
    {
        return filled(config('services.firebase.project_id'));
    }

    /**
     * Write the chat's header as it stands now.
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function writeHeader(ChatRequest $chat): void
    {
        $customerUid = User::query()->whereKey($chat->customer_id)->value('firebase_uid');

        Http::withToken($this->accessToken->token())
            ->acceptJson()
            ->timeout(10)
            ->patch($this->documentUrl($chat), [
                'fields' => [
                    'tenant' => ['stringValue' => (string) tenant()?->getTenantKey()],
                    'customer_uid' => $customerUid === null ? ['nullValue' => null] : ['stringValue' => (string) $customerUid],
                    'staff_uid' => $chat->accepted_by === null ? ['nullValue' => null] : ['stringValue' => self::staffUid($chat->accepted_by)],
                    'status' => ['stringValue' => $chat->status->firestoreValue()],
                    'updated_at' => ['timestampValue' => now()->toIso8601ZuluString('microsecond')],
                ],
            ])
            ->throw();
    }

    /**
     * The Firebase uid a member of staff signs in to Firestore as, through
     * the custom token the staff inbox asks for.
     */
    public static function staffUid(int $userId): string
    {
        return "staff:{$userId}";
    }

    private function documentUrl(ChatRequest $chat): string
    {
        $project = config('services.firebase.project_id');

        return "https://firestore.googleapis.com/v1/projects/{$project}/databases/(default)/documents/{$chat->firestorePath()}";
    }
}
