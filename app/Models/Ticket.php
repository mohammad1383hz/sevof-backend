<?php

namespace App\Models;

use App\Models\Concerns\HasPublicToken;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Ticket extends Model
{
    use HasPublicToken;
    use HasFactory;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'last_reply_at' => 'datetime',
            'closed_at' => 'datetime',
            'referred_at' => 'datetime',
            'referral_resolved_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function replies(): HasMany
    {
        return $this->hasMany(TicketReply::class)->oldest();
    }

    public function latestReply(): HasMany
    {
        return $this->hasMany(TicketReply::class)->latestOfMany();
    }

    public function latestStaffReply(): HasOne
    {
        return $this->hasOne(TicketReply::class)->ofMany(['id' => 'max'], fn ($q) => $q->where('is_staff_reply', true));
    }

    public function referrer(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'referred_by');
    }

    /** ارجاع‌شده به مدیر و هنوز رسیدگی‌نشده */
    public function scopeReferredPending($query)
    {
        return $query->whereNotNull('referred_at')->whereNull('referral_resolved_at');
    }

    public function isReferredPending(): bool
    {
        return $this->referred_at !== null && $this->referral_resolved_at === null;
    }

    public function isClosed(): bool
    {
        return $this->status === 'closed';
    }
}
