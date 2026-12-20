import { orDefault } from '@/lib/numeric';
import { Head, router, useForm } from '@inertiajs/react';
import { ArrowRightIcon, CheckIcon, ChatIcon, EditIcon, InfoIcon, PlusIcon } from '@/components/icons';
import { useState } from 'react';
import { EmptyState } from '@/components/maple/empty-state';
import { FormattedInput } from '@/components/maple/formatted-input';
import { IconButton } from '@/components/maple/icon-button';
import { ParameterSelect } from '@/components/maple/parameter-select';
import { SearchBar } from '@/components/maple/search-bar';
import { SummaryCard } from '@/components/maple/summary-card';
import { PosSheet } from '@/components/pos/pos-panel';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Switch } from '@/components/ui/switch';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Tabs } from '@/components/ui/tabs';
import { formatRupiah } from '@/lib/money';
import { cn } from '@/lib/utils';

type Price = { ingredient: string; price: number; unit: string; bought_on: string; change: number | null };
type Payable = { id: number; number: string; total: number; due_on: string; paid_at: string | null };
type PaymentDue = { total: number; overdue: { count: number; amount: number }; soon: { count: number; amount: number }; next: { supplier: string | null; due_on: string } | null };
type Row = {
    id: number;
    name: string;
    contact_name: string | null;
    phone: string | null;
    payment_terms: string | null;
    lead_time_days: number;
    delivery_days: string[];
    note: string | null;
    is_active: boolean;
    ingredients_count: number;
    supplies: string;
    since: string;
    month_total: number;
    prices: Price[];
    payables: Payable[];
};

const DAYS = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];
const label = (d: string) => d[0].toUpperCase() + d.slice(1);
const days = (n: number) => `${n} ${n === 1 ? 'day' : 'days'}`;
const delivery = (d: string[]) => (d.length === 7 ? 'Daily' : d.length ? d.map(label).join(', ') : 'On order');
// wa.me needs digits with country code; 08xx is the Indonesian local form.
const waLink = (phone: string) => `https://wa.me/${phone.replace(/\D/g, '').replace(/^0/, '62')}`;
const cell = 'px-0! first:pl-4! last:pr-4!';
const SHORT_LIST = 4;

/** "Today", else "Tue, 8 Dec" (receipt dates are business dates, so they are read as plain calendar days). */
function boughtLabel(on: string, today: string) {
    if (on === today) return 'Today';
    return new Date(`${on}T00:00:00Z`).toLocaleDateString('en-GB', { weekday: 'short', day: 'numeric', month: 'short', timeZone: 'UTC' }).replace(/^(\w+) /, '$1, ');
}

/** "23 Dec" for a business date. */
const dueLabel = (on: string) => new Date(`${on}T00:00:00Z`).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', timeZone: 'UTC' });

function dueCaption(d: PaymentDue) {
    const parts = [
        d.overdue.count > 0 && `${d.overdue.count} overdue · ${formatRupiah(d.overdue.amount)}`,
        d.soon.count > 0 && `${d.soon.count} due in 7 days · ${formatRupiah(d.soon.amount)}`,
    ].filter(Boolean);
    if (parts.length) return parts.join(' · ');

    return d.next ? `${d.next.supplier} · due ${dueLabel(d.next.due_on)}` : 'Nothing owed';
}

export default function Suppliers({
    suppliers,
    payment_due,
    today,
    month_total,
    month_receipts,
    price_increases,
    other_stores,
    term_options,
}: {
    suppliers: Row[];
    payment_due: PaymentDue;
    today: string;
    month_total: number;
    month_receipts: number;
    price_increases: number;
    other_stores: { total: number; receipts: number };
    term_options: string[];
}) {
    const [tab, setTab] = useState('active');
    const [query, setQuery] = useState('');
    const [editing, setEditing] = useState<Row | 'new' | null>(null);

    const current = editing && editing !== 'new' ? (suppliers.find((s) => s.id === editing.id) ?? editing) : editing;
    const active = suppliers.filter((s) => s.is_active);
    const q = query.toLowerCase();
    const shown = suppliers.filter(
        (s) => s.is_active === (tab === 'active') && [s.name, s.contact_name ?? '', ...s.prices.map((p) => p.ingredient)].some((t) => t.toLowerCase().includes(q)),
    );

    return (
        <>
            <Head title="Suppliers" />
            <div className="pos-touch flex flex-1 flex-col gap-5 px-4 pb-4 md:px-0 md:pb-px">
                <div className="flex items-center gap-3">
                    <div className="flex min-w-0 flex-1 flex-col gap-1">
                        <h1 className="text-h1 text-foreground">Suppliers</h1>
                        <p className="text-body text-muted-foreground">Who supplies each ingredient · terms, lead time and last prices</p>
                    </div>
                    <Button onClick={() => setEditing('new')}>
                        <PlusIcon /> Add supplier
                    </Button>
                </div>
                <div className="grid grid-cols-2 gap-4 xl:grid-cols-4">
                    <SummaryCard label="Suppliers" value={active.length} caption="all active" />
                    <SummaryCard label="Bought this month" value={formatRupiah(month_total)} caption={other_stores.receipts > 0 ? `${month_receipts} goods receipts · Excl. other stores · ${formatRupiah(other_stores.total)}` : `${month_receipts} goods receipts`} />
                    <SummaryCard label="Payment due" value={formatRupiah(payment_due.total)} caption={dueCaption(payment_due)} tone={payment_due.total > 0 ? 'warning' : undefined} />
                    <SummaryCard label="Price increases" value={`${price_increases} ${price_increases === 1 ? 'item' : 'items'}`} caption="vs their previous purchase" tone="warning" />
                </div>

                <div className="flex flex-1 flex-col gap-4 rounded-xl bg-card p-5 shadow-e1">
                    <div className="flex flex-wrap items-center gap-3">
                        <Tabs
                            label="Status"
                            value={tab}
                            onValueChange={setTab}
                            items={[
                                { value: 'active', label: `Active ${active.length}` },
                                { value: 'inactive', label: `Inactive ${suppliers.length - active.length}` },
                            ]}
                        />
                        <SearchBar value={query} onValueChange={setQuery} placeholder="Supplier or ingredient..." className="ml-auto w-[260px]" />
                    </div>
                    {shown.length === 0 ? (
                        <EmptyState
                            kind={suppliers.length ? 'no-results' : 'no-data'}
                            title={suppliers.length ? 'No suppliers match' : 'No suppliers yet'}
                            description={suppliers.length ? 'Try another search or tab.' : 'Add who you buy ingredients from.'}
                        />
                    ) : (
                        <div className="overflow-hidden rounded-md border border-border">
                            <Table className="table-fixed border-separate border-spacing-0">
                                <colgroup>
                                    {[261, 175, 150, 95, 105, 70, 135].map((w) => (
                                        <col key={w} style={{ width: w }} />
                                    ))}
                                    <col />
                                </colgroup>
                                <TableHeader>
                                    <TableRow>
                                        {['Supplier', 'Contact', 'Payment', 'Lead time', 'Delivery', 'Items', 'This month'].map((h) => (
                                            <TableHead key={h} className={cell}>
                                                {h}
                                            </TableHead>
                                        ))}
                                        <TableHead className={cell}>
                                            <span className="sr-only">Actions</span>
                                        </TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {shown.map((s) => (
                                        <TableRow
                                            key={s.id}
                                            onOpen={() => setEditing(s)}
                                            className={cn('h-[60px] border-t-0 hover:bg-secondary [&>td]:border-b [&>td]:border-border', current !== 'new' && current?.id === s.id && 'bg-secondary')}
                                        >
                                            <TableCell className={cell}>
                                                <div className="flex flex-col">
                                                    <span className="text-body-strong">{s.name}</span>
                                                    <span className="text-caption text-muted-foreground">{s.supplies}</span>
                                                </div>
                                            </TableCell>
                                            <TableCell className={cell}>
                                                <div className="flex flex-col">
                                                    <span>{s.contact_name}</span>
                                                    <span className="text-caption text-muted-foreground">{s.phone}</span>
                                                </div>
                                            </TableCell>
                                            <TableCell className={cell}>{s.payment_terms ?? '—'}</TableCell>
                                            <TableCell className={`${cell} text-subtle-foreground`}>{days(s.lead_time_days)}</TableCell>
                                            <TableCell className={`${cell} text-subtle-foreground`}>{delivery(s.delivery_days)}</TableCell>
                                            <TableCell className={`${cell} text-subtle-foreground`}>{s.ingredients_count}</TableCell>
                                            <TableCell className={`${cell} text-body-strong tabular-nums`}>{formatRupiah(s.month_total)}</TableCell>
                                            <TableCell className={`${cell} text-right`}>
                                                <div className="flex justify-end gap-1">
                                                    {s.phone && (
                                                        <a
                                                            href={waLink(s.phone)}
                                                            target="_blank"
                                                            rel="noreferrer"
                                                            aria-label={`WhatsApp ${s.name}`}
                                                            className="inline-flex size-6 shrink-0 max-xl:size-10 items-center justify-center rounded-full text-muted-foreground outline-none hover:bg-accent focus-visible:ring-3 focus-visible:ring-ring/30 [&_svg]:size-4"
                                                        >
                                                            <ChatIcon />
                                                        </a>
                                                    )}
                                                    <IconButton variant="ghost" size="sm" className="text-muted-foreground" aria-label={`Edit ${s.name}`} icon={<EditIcon />} onClick={() => setEditing(s)} />
                                                </div>
                                            </TableCell>
                                        </TableRow>
                                    ))}
                                </TableBody>
                            </Table>
                        </div>
                    )}
                    {other_stores.receipts > 0 && (
                        <p className="text-body text-muted-foreground">
                            Other stores · {other_stores.receipts} {other_stores.receipts === 1 ? 'receipt' : 'receipts'} · {formatRupiah(other_stores.total)} this month
                        </p>
                    )}
                    <div className="flex items-center gap-2">
                        <InfoIcon className="size-3.5 shrink-0 text-muted-foreground" aria-hidden />
                        <p className="text-caption text-muted-foreground">
                            Last prices and items come from Goods Receipt automatically. Lead time here is the default for ingredients whose main supplier this is.
                        </p>
                    </div>
                </div>
            </div>

            {current && (
                <SupplierSheet key={current === 'new' ? 'new' : current.id} supplier={current === 'new' ? null : current} today={today} terms={term_options} onClose={() => setEditing(null)} />
            )}
        </>
    );
}

function SupplierSheet({ supplier, today, terms, onClose }: { supplier: Row | null; today: string; terms: string[]; onClose: () => void }) {
    const form = useForm({
        name: supplier?.name ?? '',
        contact_name: supplier?.contact_name ?? '',
        phone: supplier?.phone ?? '',
        payment_terms: supplier?.payment_terms ?? '',
        lead_time_days: (supplier?.lead_time_days ?? '') as number | string,
        delivery_days: supplier?.delivery_days ?? ([] as string[]),
        note: supplier?.note ?? '',
        is_active: supplier?.is_active ?? true,
    });
    const [all, setAll] = useState(false);
    const toggle = (d: string) =>
        form.setData('delivery_days', form.data.delivery_days.includes(d) ? form.data.delivery_days.filter((x) => x !== d) : [...form.data.delivery_days, d]);
    const prices = supplier?.prices ?? [];
    const subtitle = supplier
        ? [`Supplier since ${supplier.since}`, `${supplier.ingredients_count} ${supplier.ingredients_count === 1 ? 'ingredient' : 'ingredients'}`, `${formatRupiah(supplier.month_total)} this month`].join(' · ')
        : 'Terms, contact and delivery days';

    return (
        <PosSheet open onOpenChange={(o) => !o && onClose()} width={600} title={supplier ? supplier.name : 'Add supplier'} subtitle={subtitle}>
            <form
                className="flex flex-1 flex-col gap-5"
                onSubmit={(e) => {
                    e.preventDefault();
                    const options = { preserveScroll: true, onSuccess: onClose };
                    form.transform((d) => ({ ...d, lead_time_days: orDefault(d.lead_time_days, 1) }));
                    if (supplier) form.put(`/suppliers/${supplier.id}`, options);
                    else form.post('/suppliers', options);
                }}
            >
                <div className="flex flex-col gap-4">
                    <div className="flex gap-3">
                        <div className="flex-1">
                            <Input label="Supplier name" value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} error={form.errors.name} />
                        </div>
                        <div className="w-[150px] shrink-0">
                            <Input label="Contact person" value={form.data.contact_name} onChange={(e) => form.setData('contact_name', e.target.value)} error={form.errors.contact_name} />
                        </div>
                    </div>
                    <div className="flex gap-3">
                        <div className="flex-1">
                            <Input label="WhatsApp" value={form.data.phone} onChange={(e) => form.setData('phone', e.target.value)} error={form.errors.phone} />
                        </div>
                        <div className="w-[150px] shrink-0">
                            <ParameterSelect id="supplier-payment" label="Payment" optional value={form.data.payment_terms} options={terms} onChange={(v) => form.setData('payment_terms', v)} error={form.errors.payment_terms} />
                        </div>
                        <div className="w-[100px] shrink-0">
                            <FormattedInput label="Lead time" value={form.data.lead_time_days} format={days} placeholder="1" onValue={(v) => form.setData('lead_time_days', v)} error={form.errors.lead_time_days} />
                        </div>
                    </div>
                    <div className="flex flex-col gap-1.5">
                        <span className="text-body-strong">Delivery days</span>
                        <div className="flex gap-1">
                            {DAYS.map((d) => {
                                const on = form.data.delivery_days.includes(d);
                                return (
                                    <button
                                        key={d}
                                        type="button"
                                        aria-pressed={on}
                                        aria-label={label(d)}
                                        onClick={() => toggle(d)}
                                        className={cn(
                                            'h-9 w-10 rounded-xl text-body-strong outline-none focus-visible:ring-3 focus-visible:ring-ring/30',
                                            on ? 'bg-primary text-primary-foreground' : 'border border-input bg-card text-subtle-foreground',
                                        )}
                                    >
                                        {label(d).slice(0, 2)}
                                    </button>
                                );
                            })}
                        </div>
                        {form.errors.delivery_days && <span className="text-caption text-destructive">{form.errors.delivery_days}</span>}
                    </div>

                    {supplier && (
                        <>
                            <div className="flex items-center">
                                <span className="flex-1 text-body-strong">Ingredients and last prices</span>
                                {prices.length > SHORT_LIST && (
                                    <Button type="button" variant="link" size="sm" onClick={() => setAll(!all)}>
                                        {all ? 'Show less' : `All ${prices.length}`} <ArrowRightIcon className={all ? '-rotate-90' : ''} />
                                    </Button>
                                )}
                            </div>
                            {prices.length > 0 ? (
                                <div className="overflow-hidden rounded-md border border-border">
                                    <div className="flex h-10 items-center bg-muted px-4 text-overline font-medium text-muted-foreground">
                                        <span className="flex-1">Ingredient</span>
                                        <span className="w-[140px]">Last price</span>
                                        <span className="w-[100px]">Bought</span>
                                        <span className="w-[70px] text-right">Change</span>
                                    </div>
                                    {(all ? prices : prices.slice(0, SHORT_LIST)).map((p) => (
                                        <div key={p.ingredient} className="flex h-11 items-center border-t border-border px-4">
                                            <span className="flex-1 text-body-strong">{p.ingredient}</span>
                                            <span className="w-[140px] tabular-nums">
                                                {formatRupiah(p.price)} / {p.unit.toLowerCase()}
                                            </span>
                                            <span className="w-[100px] text-subtle-foreground">{boughtLabel(p.bought_on, today)}</span>
                                            <span className={cn('w-[70px] text-right text-body-strong tabular-nums', p.change ? (p.change > 0 ? 'text-warning' : 'text-success') : 'text-subtle-foreground')}>
                                                {p.change ? `${p.change > 0 ? '+' : '−'}${Math.abs(p.change)}%` : '—'}
                                            </span>
                                        </div>
                                    ))}
                                </div>
                            ) : (
                                <p className="text-caption text-muted-foreground">No goods received from this supplier yet.</p>
                            )}
                            <p className="text-caption text-muted-foreground">Filled from Goods Receipt. Change = last price vs the purchase before it.</p>
                        </>
                    )}
                    {supplier && supplier.payables.length > 0 && (
                        <>
                            <span className="text-body-strong">Payments</span>
                            <div className="overflow-hidden rounded-md border border-border">
                                {supplier.payables.map((r) => {
                                    const overdue = !r.paid_at && r.due_on < today;
                                    return (
                                        <div key={r.id} className="flex h-11 items-center gap-3 border-t border-border px-4 first:border-t-0">
                                            <span className="flex-1 text-body-strong">{r.number}</span>
                                            <span className={cn('w-[110px]', overdue ? 'text-destructive' : 'text-subtle-foreground')}>{r.paid_at ? 'Paid' : `${overdue ? 'Overdue' : 'Due'} ${dueLabel(r.due_on)}`}</span>
                                            <span className="w-[100px] text-right tabular-nums">{formatRupiah(r.total)}</span>
                                            <Button
                                                type="button"
                                                size="sm"
                                                variant={r.paid_at ? 'ghost' : 'outline'}
                                                aria-label={`${r.paid_at ? 'Undo paid' : 'Mark paid'} ${r.number}`}
                                                onClick={() => (r.paid_at ? router.delete(`/supplier-payables/${r.id}/paid`, { preserveScroll: true }) : router.post(`/supplier-payables/${r.id}/paid`, {}, { preserveScroll: true }))}
                                            >
                                                {r.paid_at ? 'Undo' : 'Mark paid'}
                                            </Button>
                                        </div>
                                    );
                                })}
                            </div>
                        </>
                    )}
                    <Input label="Note" value={form.data.note} onChange={(e) => form.setData('note', e.target.value)} error={form.errors.note} />
                    {supplier && !supplier.is_active && (
                        <div className="flex items-center gap-3 rounded-lg border border-border px-4 py-3">
                            <div className="flex-1 text-body-strong">Active</div>
                            <Switch aria-label="Active" checked={form.data.is_active} onCheckedChange={(v) => form.setData('is_active', v)} />
                        </div>
                    )}
                </div>
                <div className="mt-auto flex items-center justify-end gap-2.5">
                    {supplier?.is_active && (
                        <Button type="button" variant="ghost" className="mr-auto" onClick={() => router.delete(`/suppliers/${supplier.id}`, { preserveScroll: true, onSuccess: onClose })}>
                            Deactivate
                        </Button>
                    )}
                    <Button type="submit" loading={form.processing}>
                        <CheckIcon /> {supplier ? 'Save changes' : 'Add supplier'}
                    </Button>
                </div>
            </form>
        </PosSheet>
    );
}
