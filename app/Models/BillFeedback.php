<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/** The guest's feedback link of one bill. The token is the only key; nothing here identifies the guest. */
class BillFeedback extends Model
{
    protected $table = 'bill_feedback';

    protected $guarded = [];

    protected $casts = ['sent_at' => 'datetime'];

    public function bill(): BelongsTo
    {
        return $this->belongsTo(Bill::class);
    }

    public function ratings(): HasMany
    {
        return $this->hasMany(ItemRating::class);
    }

    /** The link of a bill, made on first need. Concurrent first requests agree on one row. */
    public static function forBill(Bill $bill): self
    {
        return static::where('bill_id', $bill->id)->first() ?? static::createOrFirst(['bill_id' => $bill->id], ['token' => Str::random(40)]);
    }

    public function url(): string
    {
        return url("/f/{$this->token}");
    }

    /** How long after the bill was closed the guest can rate. */
    private const OPEN_DAYS = 7;

    /** Paid, not cancelled and closed less than 7 days ago: only then can the guest rate. A refund turns the bill into 'cancelled'. */
    public function ratable(): bool
    {
        return $this->bill->status === 'paid' && $this->bill->closed_at > now()->subDays(self::OPEN_DAYS);
    }

    /** Each item bought and still standing, once (bundle contents are ordinary lines of their items). */
    public function items(): Collection
    {
        $ids = OrderLine::whereHas('order', fn ($q) => $q->where('bill_id', $this->bill_id))
            ->whereNull('voided_at')->whereNotNull('payment_id')->orderBy('id')->pluck('menu_item_id')->unique();

        return MenuItem::whereIn('id', $ids)->get(['id', 'name', 'photo_path'])->sortBy(fn ($m) => $ids->search($m->id))->values();
    }
}
