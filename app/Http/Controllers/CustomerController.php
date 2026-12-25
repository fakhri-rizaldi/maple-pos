<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\Setting;
use App\Services\Audit;
use App\Services\BusinessDay;
use App\Services\Customers;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Everything here sits behind master.customers: full phone numbers are shown to its holders only. */
class CustomerController extends Controller
{
    private const PER_PAGE = 20;

    private const RECENT_VISITS = 20;

    public function index(Request $request): Response
    {
        $v = $request->validate([
            'tab' => ['nullable', 'in:all,regulars'],
            'q' => ['nullable', 'string', 'max:60'],
            'seen' => ['nullable', 'in:any,7,30,90'],
        ]);
        $filters = ['tab' => $v['tab'] ?? 'all', 'q' => $v['q'] ?? '', 'seen' => $v['seen'] ?? 'any'];

        $needed = (int) Setting::get('customer_regular_visits');
        $days = max(1, (int) Setting::get('customer_regular_days'));
        // A visit is a business day with a paid bill; "within the last D days" counts today and the D-1 days before it.
        $today = BusinessDay::date();
        $recentFrom = $today->subDays($days - 1)->toDateString();
        $now = CarbonImmutable::now();

        $base = fn (): Builder => Customer::query()
            ->leftJoinSub(
                DB::table('bills')->where('status', 'paid')->whereNotNull('customer_id')->groupBy('customer_id')
                    ->selectRaw('customer_id, count(distinct business_date) as visits, count(distinct business_date) filter (where business_date >= ?) as recent, max(opened_at) as last_at', [$recentFrom]),
                'v', 'v.customer_id', '=', 'customers.id')
            // Total spent: what the customer paid, refunded payments excluded.
            ->leftJoinSub(
                DB::table('payments')->join('bills', 'bills.id', '=', 'payments.bill_id')->whereNull('payments.refunded_at')->whereNotNull('bills.customer_id')->groupBy('bills.customer_id')
                    ->selectRaw('bills.customer_id, sum(payments.total) as spent'),
                's', 's.customer_id', '=', 'customers.id');

        $list = $base()->select('customers.*')->selectRaw('coalesce(v.visits, 0) as visits, coalesce(v.recent, 0) as recent, v.last_at, coalesce(s.spent, 0) as spent');
        if ($filters['tab'] === 'regulars') {
            $list->whereRaw('coalesce(v.recent, 0) >= ?', [$needed]);
        }
        if ($filters['seen'] !== 'any') {
            $list->where('v.last_at', '>=', $now->subDays((int) $filters['seen']));
        }
        if (($q = trim($filters['q'])) !== '') {
            $digits = preg_replace('/^(?:62)?0/', '62', preg_replace('/\D+/', '', $q));
            $list->where(fn (Builder $w) => $w->where('customers.name', 'ilike', '%'.addcslashes($q, '%_\\').'%')
                ->when(strlen($digits) >= 3, fn (Builder $p) => $p->orWhere('customers.phone', 'like', "%$digits%")));
        }
        $page = $list->orderByRaw('coalesce(v.visits, 0) desc')->orderByRaw('v.last_at desc nulls last')->orderBy('customers.id')->paginate(self::PER_PAGE)->withQueryString();

        $totals = $base()->selectRaw("count(*) as total, count(*) filter (where customers.id in (select customer_id from bills where status = 'paid' and customer_id is not null group by customer_id having min(opened_at) >= ?)) as new_month, count(*) filter (where coalesce(v.recent, 0) >= ?) as regulars", [$today->startOfMonth(), $needed])->first();

        return Inertia::render('customers/index', [
            'customers' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(), 'data' => $this->rows(collect($page->items()), $needed, $now)],
            'filters' => $filters,
            'summary' => [
                'customers' => (int) $totals->total,
                'new_month' => (int) $totals->new_month,
                'month_name' => $today->format('F'),
                'regulars' => (int) $totals->regulars,
                'repeat_rate' => $this->repeatRate(),
                'regular_rule' => "$needed+ visits in $days days",
            ],
        ]);
    }

    /** The share of customers with a visit who came back within 30 days of their first visit day (whole percent; null before any visit). */
    private function repeatRate(): ?int
    {
        $r = DB::selectOne("
            select count(*) as visitors, count(*) filter (where exists (
                select 1 from bills b where b.customer_id = f.customer_id and b.status = 'paid' and b.business_date > f.first_day and b.business_date <= f.first_day + 30
            )) as returned
            from (select customer_id, min(business_date) as first_day from bills where status = 'paid' and customer_id is not null group by customer_id) f");

        return $r->visitors > 0 ? (int) round($r->returned / $r->visitors * 100) : null;
    }

    /** Page rows with favourites and recent visits: one query each for the whole page, never one per customer. */
    private function rows(Collection $customers, int $needed, CarbonInterface $now): Collection
    {
        $ids = $customers->pluck('id')->all();
        $paidLines = fn () => DB::table('order_lines as l')->join('orders as o', 'o.id', '=', 'l.order_id')->join('bills as b', 'b.id', '=', 'o.bill_id')
            ->where('b.status', 'paid')->whereNull('l.voided_at')->whereNotIn('o.status', ['waiting', 'rejected', 'voided']);

        $favourites = $paidLines()->whereIn('b.customer_id', $ids)->groupBy('b.customer_id', 'l.name')->selectRaw('b.customer_id, l.name, sum(l.qty) as qty')->get()
            ->groupBy('customer_id')->map(fn (Collection $g) => $g->sortBy([['qty', 'desc'], ['name', 'asc']])->take(3)->map(fn ($r) => ['name' => $r->name, 'qty' => (int) $r->qty])->values());

        $visits = collect(DB::select('
            select * from (
                select b.id, b.customer_id, b.opened_at, t.name as table_name,
                    row_number() over (partition by b.customer_id order by b.opened_at desc, b.id desc) as rn
                from bills b left join tables t on t.id = b.table_id
                where b.status = ? and b.customer_id in ('.implode(',', array_fill(0, max(1, count($ids)), '?')).')
            ) x where rn <= ? order by customer_id, rn', ['paid', ...($ids ?: [0]), self::RECENT_VISITS]));
        $billIds = $visits->pluck('id')->all();
        $items = $paidLines()->whereIn('b.id', $billIds)->groupBy('b.id', 'l.name')->selectRaw('b.id as bill_id, l.name, sum(l.qty) as qty')->orderBy('l.name')->get()->groupBy('bill_id');
        $totals = DB::table('payments')->whereIn('bill_id', $billIds)->whereNull('refunded_at')->groupBy('bill_id')->selectRaw('bill_id, sum(total) as total')->pluck('total', 'bill_id');
        $visits = $visits->groupBy('customer_id');

        return $customers->map(function (Customer $c) use ($favourites, $visits, $items, $totals, $needed, $now) {
            $mine = $visits->get($c->id, collect());
            $count = (int) $c->visits;
            $spent = (int) $c->spent;

            return [
                'id' => $c->id,
                'name' => $c->name,
                'phone' => Customers::format($c->phone),
                'note' => $c->note,
                'removed' => $c->anonymised_at !== null,
                'regular' => $c->recent >= $needed,
                'visits' => $count,
                'spent' => $spent,
                'per_visit' => $count > 0 ? (int) round($spent / $count) : 0,
                'since' => $c->first_seen_at->setTimezone('Asia/Jakarta')->format('j M Y'),
                'last_visit' => $c->last_at ? self::when(CarbonImmutable::parse($c->last_at), $now) : null,
                'last_day' => $c->last_at ? self::when(CarbonImmutable::parse($c->last_at), $now, false) : null,
                'last_where' => $mine->first()?->table_name ?? ($mine->isNotEmpty() ? 'Takeaway' : null),
                'favourites' => $favourites->get($c->id, collect()),
                'recent_visits' => $mine->map(fn ($v) => [
                    'when' => self::when(CarbonImmutable::parse($v->opened_at), $now),
                    'where' => $v->table_name ?? 'Takeaway',
                    'items' => collect($items->get($v->id, []))->map(fn ($i) => "{$i->qty}x {$i->name}")->implode(', '),
                    'total' => (int) ($totals[$v->id] ?? 0),
                ])->values(),
            ];
        })->values();
    }

    /** "Today, 12:10", "Yesterday, 19:40" or "8 Dec 2026" (just the day word, without the clock, when $clock is false). */
    private static function when(CarbonInterface $at, CarbonInterface $now, bool $clock = true): string
    {
        $at = $at->setTimezone('Asia/Jakarta');
        $day = BusinessDay::date($at)->toDateString();
        $today = BusinessDay::date($now);
        if ($day === $today->toDateString() || $day === $today->subDay()->toDateString()) {
            return ($day === $today->toDateString() ? 'Today' : 'Yesterday').($clock ? ', '.$at->format('H:i') : '');
        }

        return $at->format('j M Y');
    }

    public function update(Request $request, Customer $customer): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'phone' => ['required', 'string', 'max:30', fn ($a, $v, $fail) => preg_match(Customers::PHONE_RULE, preg_replace('/[\s\-]+/', '', $v)) || $fail('Enter a valid phone number.')],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $phone = Customers::normalizePhone($data['phone']) ?? throw ValidationException::withMessages(['phone' => 'Enter a valid phone number.']);
        DB::transaction(function () use ($customer, $data, $phone) {
            // Locked like removeData: a removal that got there first must not be overwritten.
            $customer = Customer::lockForUpdate()->findOrFail($customer->id);
            abort_if($customer->anonymised_at, 422, 'Personal data of this customer was removed.');
            if (Customer::where('phone', $phone)->whereKeyNot($customer->id)->exists()) {
                throw ValidationException::withMessages(['phone' => 'Another customer already has this number.']);
            }
            $customer->forceFill(['name' => trim($data['name']), 'phone' => $phone, 'note' => ($data['note'] ?? null) ?: null])->save();
            Audit::log('customer.updated', $customer); // no personal data in the log
        });
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Customer saved']);

        return back();
    }

    /** UU PDP: erase who the guest is, keep what was sold. Irreversible: the customer stops matching by phone, so a later order makes a new customer. */
    public function removeData(Request $request, Customer $customer): RedirectResponse
    {
        $request->validate(['confirm' => ['required', 'in:REMOVE']]);
        DB::transaction(function () use ($customer) {
            $customer = Customer::lockForUpdate()->findOrFail($customer->id);
            abort_if($customer->anonymised_at, 422, 'Personal data of this customer was already removed.');
            DB::table('payments')->whereIn('bill_id', DB::table('bills')->where('customer_id', $customer->id)->select('id'))->update(['guest_name' => null]); // split guests' names
            DB::table('bills')->where('customer_id', $customer->id)->update(['guest_name' => 'Removed guest', 'guest_phone' => null]);
            $customer->forceFill(['name' => 'Removed guest', 'phone' => null, 'note' => null, 'anonymised_at' => now()])->save();
            Audit::log('customer.personal_data_removed', $customer);
        });
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Personal data removed']);

        return back();
    }
}
