<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Chat\CancelChatAction;
use App\Actions\Chat\CloseChatAction;
use App\Actions\Chat\RequestChatAction;
use App\Http\Controllers\Controller;
use App\Http\Resources\V1\ChatRequestResource;
use App\Models\ChatRequest;
use App\Models\User;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The signed-in customer's chat with the agency (CP-16 Part 2): asking for
 * one, seeing the open one, cancelling it before anyone accepts, and closing
 * it. A chat is found by its public id among the customer's own only, so
 * another customer's id is simply not found.
 */
class ChatRequestController extends Controller
{
    /**
     * The customer's open chat, or `{"data": null}` when there is none.
     */
    public function current(Request $request): ChatRequestResource|JsonResponse
    {
        $chat = ChatRequest::query()
            ->open()
            ->where('customer_id', $this->customer($request)->id)
            ->with('acceptedBy')
            ->latest('id')
            ->first();

        return $chat === null ? response()->json(['data' => null]) : ChatRequestResource::make($chat);
    }

    public function store(Request $request, RequestChatAction $requestChat): JsonResponse
    {
        $input = $request->validate([
            'message' => ['required', 'string', 'min:1', 'max:1000'],
        ]);

        return ChatRequestResource::make($requestChat->handle($this->customer($request), $input['message']))
            ->response()
            ->setStatusCode(201);
    }

    public function close(Request $request, string $chat, CloseChatAction $closeChat): ChatRequestResource
    {
        $customer = $this->customer($request);

        return ChatRequestResource::make($closeChat->handle($customer, $this->ownChat($customer, $chat))->load('acceptedBy'));
    }

    public function destroy(Request $request, string $chat, CancelChatAction $cancelChat): ChatRequestResource
    {
        $customer = $this->customer($request);

        return ChatRequestResource::make($cancelChat->handle($customer, $this->ownChat($customer, $chat)));
    }

    private function ownChat(User $customer, string $publicId): ChatRequest
    {
        return ChatRequest::query()
            ->where('public_id', $publicId)
            ->where('customer_id', $customer->id)
            ->firstOrFail();
    }

    /**
     * @throws AuthenticationException
     */
    private function customer(Request $request): User
    {
        $customer = $request->user();

        if (! $customer instanceof User) {
            throw new AuthenticationException;
        }

        return $customer;
    }
}
