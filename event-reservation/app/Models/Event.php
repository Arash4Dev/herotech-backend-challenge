<?php

namespace App\Models;

use App\Enums\EventStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $title
 * @property string|null $description
 * @property \Illuminate\Support\Carbon $starts_at
 * @property \Illuminate\Support\Carbon $ends_at
 * @property int $capacity
 * @property int $reserved_count
 * @property EventStatus $status
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read int $remaining_capacity
 * @property-read \Illuminate\Database\Eloquent\Collection<int, Reservation> $reservations
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static>|static query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|static where(string|\Closure $column, mixed $operator = null, mixed $value = null)
 * @method static static|null find(int|string $id)
 * @method static static create(array<string, mixed> $attributes)
 *
 * @mixin \Illuminate\Database\Eloquent\Builder<static>
 */
class Event extends Model
{
    use HasFactory;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'title',
        'description',
        'starts_at',
        'ends_at',
        'capacity',
        'reserved_count',
        'status',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'capacity' => 'integer',
            'reserved_count' => 'integer',
            'status' => EventStatus::class,
        ];
    }

    /**
     * Get the reservations for the event.
     */
    public function reservations(): HasMany
    {
        return $this->hasMany(Reservation::class);
    }

    /**
     * Get the remaining capacity for the event.
     */
    public function getRemainingCapacityAttribute(): int
    {
        return $this->capacity - $this->reserved_count;
    }

    /**
     * Check if the event is published and accepting reservations.
     */
    public function isPublished(): bool
    {
        return $this->status === EventStatus::PUBLISHED;
    }

    /**
     * Check if the event has available capacity.
     */
    public function hasCapacity(): bool
    {
        return $this->reserved_count < $this->capacity;
    }
}
