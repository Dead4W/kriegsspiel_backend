<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property string $instance_id
 * @property int $user_id
 * @property string $status
 * @property int|null $room_id
 * @property \Illuminate\Support\Carbon|null $last_seen_at
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \App\Models\User|null $user
 * @property-read \App\Models\Room|null $room
 */
class Worker extends Model
{
    public const STATUS_FREE = 'free';
    public const STATUS_BUSY = 'busy';
    public const STATUS_OFFLINE = 'offline';

    protected $fillable = [
        'instance_id',
        'user_id',
        'status',
        'room_id',
        'last_seen_at',
    ];

    protected $casts = [
        'last_seen_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(Room::class);
    }
}
