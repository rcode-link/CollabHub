<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class VideoCallRequest extends Model
{
    protected $guarded = [];

    protected $hidden = ['secret_hash'];

    public function videoCall(): BelongsTo
    {
        return $this->belongsTo(VideoCalls::class, 'video_call_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Issue a new secret for polling this request's status, replacing any previous one.
     */
    public function issueSecret(): string
    {
        $secret = Str::random(40);
        $this->update(['secret_hash' => hash('sha256', $secret)]);

        return $secret;
    }

    public function hasSecret(string $secret): bool
    {
        return $this->secret_hash !== null && hash_equals($this->secret_hash, hash('sha256', $secret));
    }
}
