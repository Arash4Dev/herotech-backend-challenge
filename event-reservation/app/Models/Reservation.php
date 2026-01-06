<?php

namespace App\Models;

use App\Enums\ReservationStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $event_id
 * @property int $user_id
 * @property ReservationStatus $status
 * @property \Illuminate\Support\Carbon|null $canceled_at
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read Event $event
 * @property-read User $user
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static>|static query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|static where(string|\Closure $column, mixed $operator = null, mixed $value = null)
 * @method static static|null find(int|string $id)
 * @method static static create(array<string, mixed> $attributes)
 *
 * @mixin \Illuminate\Database\Eloquent\Builder<static>
 */
class Reservation extends Model
{
    use HasFactory;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'event_id',
        'user_id',
        'status',
        'canceled_at',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'canceled_at' => 'datetime',
            'status' => ReservationStatus::class,
        ];
    }

    /**
     * Get the event that owns the reservation.
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    /**
     * Get the user that owns the reservation.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Check if the reservation is confirmed (active).
     */
    public function isConfirmed(): bool
    {
        return $this->status === ReservationStatus::CONFIRMED;
    }

    /**
     * Check if the reservation is canceled.
     */
    public function isCanceled(): bool
    {
        return $this->status === ReservationStatus::CANCELED;
    }
}
