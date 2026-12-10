<?php

namespace App\Http\Resources\V1;

use App\Models\ChatRequest;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A customer's chat with the agency, as the app shows it. The messages are
 * not here: the app reads and writes them in Firestore, at `firestore_path`.
 * Of the member of staff, only a first name is shown.
 *
 * @mixin ChatRequest
 */
class ChatRequestResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->public_id,
            'status' => $this->status->firestoreValue(),
            'firestore_path' => $this->firestorePath(),
            'opening_message' => $this->opening_message,
            'accepted_by' => $this->acceptedBy === null ? null : ['first_name' => $this->acceptedBy->first_name],
            'accepted_at' => $this->accepted_at?->toIso8601String(),
            'closed_at' => $this->closed_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
