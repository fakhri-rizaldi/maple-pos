<?php

namespace App\Services;

use App\Models\Bill;
use App\Models\Customer;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Customers come from orders, and only with a phone number: the same normalised phone is the same customer, no phone means no customer. */
class Customers
{
    /** The phone format of the guest QR form and the POS takeaway form; the customer edit form uses it too (after dropping spaces and dashes). */
    public const PHONE_RULE = '/^(\+62|08)\d{7,13}$/';

    /** Digits only, a leading 0 or +62 becomes 62 ("0812…", "+62 812…", "62812…" are one number). Null when it does not look like a phone. */
    public static function normalizePhone(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone);
        $digits = preg_replace('/^(?:62)?0/', '62', $digits); // also "+62 0812…"

        // 62 plus 7-14 digits: exactly what PHONE_RULE lets through (08 + 7-13 digits, or +62 + 7-13 digits).
        return preg_match('/^62\d{7,14}$/', $digits) ? $digits : null;
    }

    /** "0812 7788 9900": the local form of a stored number, grouped by four. */
    public static function format(?string $phone): ?string
    {
        return $phone ? trim(chunk_split('0'.substr($phone, 2), 4, ' ')) : null;
    }

    /** Last four digits only, for people who may not see customer phones. */
    public static function mask(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone);

        return $digits === '' ? null : '•••• '.substr($digits, -4);
    }

    /** A phone as the viewer may see it: in full for holders of master.customers, last four digits for the rest. */
    public static function visiblePhone(?string $phone, ?User $viewer): ?string
    {
        return $viewer?->can('master.customers') ? $phone : self::mask($phone);
    }

    /** Link a new bill to its customer, creating the customer on the first visit. A guest without a usable phone stays unlinked. */
    public static function link(Bill $bill): void
    {
        if (! $phone = self::normalizePhone($bill->guest_phone)) {
            return;
        }
        // insertOrIgnore: two guests racing on the same new number agree on one row (unique index on phone).
        // The customer row is locked while the bill is linked, so a removal of personal data either finishes first (the phone is gone: a new customer is made)
        // or waits and scrubs this bill too. A bill is never linked to an anonymised customer.
        DB::transaction(function () use ($bill, $phone) {
            foreach ([1, 2] as $_) {
                DB::table('customers')->insertOrIgnore(['name' => $bill->guest_name, 'phone' => $phone, 'first_seen_at' => $bill->opened_at, 'created_at' => now(), 'updated_at' => now()]);
                if ($customer = Customer::where('phone', $phone)->whereNull('anonymised_at')->lockForUpdate()->first()) {
                    $bill->forceFill(['customer_id' => $customer->id])->save();

                    return;
                }
            }
            throw new \RuntimeException('Could not link the bill to a customer.');
        });
    }

    /** Existing bills that carry a phone become customers and are linked. Idempotent: linked bills are skipped, a number is created once. */
    public static function backfill(): void
    {
        DB::table('bills')->whereNull('customer_id')->whereNotNull('guest_phone')->orderBy('id')->chunkById(500, function ($bills) {
            foreach ($bills as $row) {
                self::link(Bill::findOrFail($row->id));
            }
        });
        // The first seen time is the earliest bill, whatever order the bills were linked in.
        DB::statement('update customers c set first_seen_at = b.first from (select customer_id, min(opened_at) as first from bills where customer_id is not null group by customer_id) b where b.customer_id = c.id and c.first_seen_at > b.first');
    }
}
