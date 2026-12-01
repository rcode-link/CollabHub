<?php

namespace App\Http\Controllers;

use Agence104\LiveKit\AccessToken;
use Agence104\LiveKit\AccessTokenOptions;
use Agence104\LiveKit\VideoGrant;
use App\Events\ChatMessageCreated;
use App\Events\StartVideoCall;
use App\Events\VideoCallJoinApproved;
use App\Events\VideoCallJoinDenied;
use App\Events\VideoCallJoinRequest;
use App\Helpers\Enums\ChatTypes;
use App\Models\Chat;
use App\Models\ChatMessage;
use App\Models\VideoCallRequest;
use App\Models\VideoCalls;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

class VideoCallController extends Controller
{
    public function startVideoCall(Request $request, $chat)
    {
        $chatData = Chat::with('users')->findOrFail($chat);
        $this->authorize('view', $chatData);

        $title = $chatData->type === ChatTypes::USER->value ? $chatData->users->pluck('name')->join('-').Carbon::now() : $chatData->title;

        $chatMessage = ChatMessage::create([
            'user_id' => Auth::id(),
            'chat_id' => $chat,
        ]);

        $chatMessage->videocalls()->create([
            'title' => $title ?? Str::random(15),
            'users' => $chatData->users->pluck('id')->toArray(),
            'slug' => Str::uuid(),
        ]);
        $chatMessage->load('videocalls', 'user');
        foreach ($chatData->users->where(fn ($obj) => $obj->id !== Auth::id())->all() as $user) {
            StartVideoCall::dispatch($user->id, $chatMessage);
        }

        ChatMessageCreated::dispatch($chatMessage);

        return response()->json($chatMessage->videocalls);
    }

    public function getVideoCallToken(Request $request, $id)
    {
        $user = $this->resolveUser($request);

        $video = VideoCalls::whereSlug($id)->where('is_active', true)
            ->with('callable')
            ->firstOrFail();

        abort_if(! $video->canIJoinVideoCall($request->get('currentTime'), $user), 500, 'Call is not available');

        if ($this->isAuthenticated($user) && $video->isParticipant($user['id'])) {
            return response()->json(['token' => $this->generateToken($user, $video)]);
        }

        $joinRequest = $this->findOrCreateJoinRequest($video, $user);

        if ($joinRequest->status === 'approved') {
            return response()->json(['token' => $this->generateToken($user, $video)]);
        }

        return response()->json($this->joinRequestPayload($joinRequest), 202);
    }

    public function createJoinRequest(Request $request, $slug)
    {
        $user = $this->resolveUser($request);

        $video = VideoCalls::whereSlug($slug)->where('is_active', true)->firstOrFail();

        $joinRequest = $this->findOrCreateJoinRequest($video, $user);

        return response()->json($this->joinRequestPayload($joinRequest), $joinRequest->status === 'approved' ? 200 : 202);
    }

    public function getRequestStatus(Request $request, $slug, $id)
    {
        $video = VideoCalls::whereSlug($slug)->where('is_active', true)->firstOrFail();
        $joinRequest = $video->joinRequests()->findOrFail($id);

        abort_unless($joinRequest->hasSecret((string) $request->query('secret', '')), 404);

        $data = [
            'status' => $joinRequest->status,
            'request_id' => $joinRequest->id,
        ];

        if ($joinRequest->status === 'approved') {
            $user = [
                'id' => $joinRequest->user_id ?? Str::random(15),
                'name' => $joinRequest->name,
            ];
            $data['token'] = $this->generateToken($user, $video);
        }

        return response()->json($data);
    }

    public function listPendingRequests($slug)
    {
        $video = $this->activeCallForParticipant($slug);

        $requests = $video->joinRequests()
            ->where('status', 'pending')
            ->orderBy('created_at')
            ->get(['id', 'name', 'user_id', 'status', 'created_at']);

        return response()->json($requests);
    }

    public function approveRequest($slug, $id)
    {
        $video = $this->activeCallForParticipant($slug);
        $joinRequest = $video->joinRequests()->where('status', 'pending')->findOrFail($id);

        $joinRequest->update(['status' => 'approved']);

        VideoCallJoinApproved::dispatch($joinRequest);

        return response()->json(['status' => 'approved']);
    }

    public function denyRequest($slug, $id)
    {
        $video = $this->activeCallForParticipant($slug);
        $joinRequest = $video->joinRequests()->where('status', 'pending')->findOrFail($id);

        $joinRequest->update(['status' => 'denied']);

        VideoCallJoinDenied::dispatch($joinRequest);

        return response()->json(['status' => 'denied']);
    }

    private function activeCallForParticipant(string $slug): VideoCalls
    {
        $video = VideoCalls::whereSlug($slug)->where('is_active', true)->with('callable')->firstOrFail();

        abort_unless($video->isParticipant((int) Auth::id()), 403);

        return $video;
    }

    /**
     * Signed-in users resume their own open request; guests always get a new one,
     * since a display name proves nothing about who is asking.
     *
     * @param  array{id: int|string, name: string}  $user
     */
    private function findOrCreateJoinRequest(VideoCalls $video, array $user): VideoCallRequest
    {
        $existing = $this->isAuthenticated($user)
            ? $video->joinRequests()->where('user_id', $user['id'])->whereIn('status', ['pending', 'approved'])->first()
            : null;

        if ($existing) {
            return $existing;
        }

        $joinRequest = $video->joinRequests()->create([
            'name' => $user['name'],
            'user_id' => $this->isAuthenticated($user) ? $user['id'] : null,
            'status' => 'pending',
        ]);

        VideoCallJoinRequest::dispatch($video->slug, $joinRequest);

        return $joinRequest;
    }

    /**
     * @return array{status: string, request_id: int, secret: string}
     */
    private function joinRequestPayload(VideoCallRequest $joinRequest): array
    {
        return [
            'status' => $joinRequest->status,
            'request_id' => $joinRequest->id,
            'secret' => $joinRequest->issueSecret(),
        ];
    }

    /**
     * @param  array{id: int|string, name: string}  $user
     */
    private function isAuthenticated(array $user): bool
    {
        return is_int($user['id']);
    }

    private function resolveUser(Request $request): array
    {
        if ($request->header('authorization') && $request->header('authorization') != 'Bearer null') {
            $userToken = preg_replace('/Bearer |/', '', $request->header('authorization'));
            $tokenModel = PersonalAccessToken::findToken($userToken);

            if ($tokenModel) {
                $user = $tokenModel->tokenable;

                return ['id' => $user->id, 'name' => $user->name];
            }
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
        ]);

        return ['id' => Str::random(15), 'name' => $validated['name']];
    }

    private function generateToken(array $user, VideoCalls $video): string
    {
        $tokenOptions = (new AccessTokenOptions)
            ->setIdentity((string) $user['id'])
            ->setTtl(6 * 60 * 60)
            ->setName($user['name']);

        $videoGrant = (new VideoGrant)
            ->setRoomJoin(true)
            ->setRoomName($video->slug);

        return (new AccessToken(apiKey: config('livekit.key'), apiSecret: config('livekit.secret')))
            ->init($tokenOptions)
            ->setGrant($videoGrant)
            ->toJwt();
    }
}
