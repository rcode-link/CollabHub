<?php

namespace App\Models;

use Agence104\LiveKit\RoomCreateOptions;
use Agence104\LiveKit\RoomServiceClient;
use Eloquent;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * App\Models\VideoCalls
 *
 * @property int $id
 * @property string $title
 * @property array $users
 * @property int $chat_message_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @method static Builder|VideoCalls newModelQuery()
 * @method static Builder|VideoCalls newQuery()
 * @method static Builder|VideoCalls query()
 * @method static Builder|VideoCalls whereChatMessageId($value)
 * @method static Builder|VideoCalls whereCreatedAt($value)
 * @method static Builder|VideoCalls whereId($value)
 * @method static Builder|VideoCalls whereTitle($value)
 * @method static Builder|VideoCalls whereUpdatedAt($value)
 * @method static Builder|VideoCalls whereUsers($value)
 *
 * @property string|null $slug
 *
 * @method static Builder|VideoCalls whereSlug($value)
 *
 * @property string $callable_type
 * @property int $callable_id
 * @property int $is_active
 * @property-read Model|\Eloquent $callable
 *
 * @method static Builder|VideoCalls whereCallableId($value)
 * @method static Builder|VideoCalls whereCallableType($value)
 * @method static Builder|VideoCalls whereIsActive($value)
 *
 * @mixin Eloquent
 */
class VideoCalls extends Model
{
    protected $guarded = [];

    protected $daysOfWeek = [
        'MO',
        'TU',
        'WE',
        'TH',
        'FR',
        'SA',
        'SU',
    ];

    protected $casts = [
        'users' => 'array',
    ];

    public function callable(): \Illuminate\Database\Eloquent\Relations\MorphTo
    {
        return $this->morphTo();
    }

    public function joinRequests(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(VideoCallRequest::class, 'video_call_id');
    }

    /**
     * Invited users of a chat call, or the organiser and invitees of an event call.
     */
    public function isParticipant(int $userId): bool
    {
        if (in_array($userId, $this->users ?? [])) {
            return true;
        }

        if ($this->callable_type === Event::class) {
            $event = $this->callable;

            return $event !== null
                && ((int) $event->user_id === $userId || $event->user()->whereKey($userId)->exists());
        }

        return false;
    }

    private function getRoom($slug)
    {

        $data = (new RoomServiceClient(host: 'https://'.config('livekit.url'), apiKey: config('livekit.key'), apiSecret: config('livekit.secret')));
        if (! $data->listRooms([$slug])->getRooms()->count()) {
            $opts = (new RoomCreateOptions)
                ->setName($slug)
                ->setEmptyTimeout(10)
                ->setMaxParticipants(3);
            $data->createRoom($opts);
        }

        return $data;
    }

    /**
     * @throws \Exception
     */
    public function canIJoinVideoCall($currentTime, $user): bool
    {
        $current = Carbon::parse($currentTime)->setTimezone('UTC');

        $data = $this->getRoom($this->slug);
        try {
            $listOfUsers = $data->listParticipants($this->slug);
        } catch (\Throwable $e) {
            // Room doesn't exist yet on LiveKit — that's fine, first joiner creates it
            $listOfUsers = [];
        }

        switch ($this->callable::class) {
            case Event::class:
                $startDate = Carbon::parse($currentTime)->setTimezone('UTC')->hour($this->callable->start_time->hour)->minute($this->callable->start_time->minute)->add('minute', -15);
                $endDate = Carbon::parse($currentTime)->setTimezone('UTC')->hour($this->callable->end_time->hour)->minute($this->callable->end_time->minute);
                if ($this->callable->freq_until && $this->callable->freq_until < now()) {
                    return false;
                }
                $isAfterStartTime = $startDate < $current;
                $isBellowEndTime = $endDate > $current;

                if (! $isAfterStartTime || ! $isBellowEndTime) {
                    return false;
                }
                $currentDay = $this->daysOfWeek[now()->dayOfWeek - 1];
                $isDay = str_contains($this->callable->freq_settings, $currentDay);
                if ($this->callable->freq === 'WEEKLY' && ! $isDay) {
                    return false;
                }
                break;
            case ChatMessage::class:
                break;
        }

        return true;
    }
}
