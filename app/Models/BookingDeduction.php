<?php

namespace App\Models;

use App\Models\Concerns\BelongsToLandlord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One itemised deduction (amount + plain reason) against a {@see Booking}. */
class BookingDeduction extends Model
{
    use BelongsToLandlord;

    protected $fillable = ['booking_id', 'landlord_id', 'reason', 'amount', 'created_by_id'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2'];
    }

    // --- Relationships ---

    public function resolveLandlordId(): ?int
    {
        return Booking::withoutGlobalScopes()->whereKey($this->booking_id)->value('landlord_id');
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }
}
