import { Head, Link, router, useForm } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { AlertIcon, ArrowRightIcon, CheckIcon, ChevronRightIcon, PrinterIcon, TrashIcon, UserIcon } from '@/components/icons';
import { EmptyState } from '@/components/maple/empty-state';
import { ExportButton } from '@/components/maple/export-button';
import { Money } from '@/components/maple/money';
import { PinInput } from '@/components/maple/pin-input';
import { SearchBar } from '@/components/maple/search-bar';
import { SummaryCard } from '@/components/maple/summary-card';
import { PosDialog, PosSheet } from '@/components/pos/pos-panel';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Pagination } from '@/components/ui/pagination';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { minTableWidth, Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Tabs } from '@/components/ui/tabs';
import { lineRows } from '@/lib/bundles';
import type { BundleTag } from '@/lib/bundles';
import { formatRupiah } from '@/lib/money';
import { cn } from '@/lib/utils';
import { CancelDialog } from '@/pages/receipts/show';

type Status = 'completed' | 'open' | 'voided' | 'refunded';
type Line = BundleTag & { id: number; qty: number; name: string; options: string[]; unit_price: number; total: number; voided: boolean; paid: boolean };
type Step = { label: string; meta: string; state: 'done' | 'current' | 'voided' };
type Detail = {
    timeline: Step[];
    lines: Line[];
    money: { subtotal: number; discount: number; service: number; tax: number; rounding: number; total: number; tax_rate: number };
    payments: { id: number; method: string; total: number; received: number; change: number; at: string; by: string | null; refunded: boolean }[];
    actions: {
        reprint: string | null;
        refund: { payment_id: number; total: number; pickup_number: string | null; method: string | null } | null;
        void: { after_kitchen: boolean; status: string; lines: (BundleTag & { id: number; qty: number; name: string; amount: number })[] } | null;
        go_to_bill: string | null;
    };
};
type Row = {
    id: number;
    number: string;
    bill_number: string;
    time: string;
    where: string;
    customer: string;
    phone: string | null;
    items: number;
    total: number;
    method: string | null;
    status: Status;
    detail: Detail;
};
type Filters = { date: 'today' | 'yesterday' | 'last7'; q: string; status: 'all' | Status; method: number | null };
type Summary = { orders: number; dine_in: number; takeaway: number; gross: number; voids: number; void_amount: number; void_waste: number; refunds: number; refund_amount: number };

const STATUS = {
    completed: ['Completed', 'success'],
    open: ['Open bill', 'warning'],
    voided: ['Voided', 'danger'],
    refunded: ['Refunded', 'info'],
} as const;
const DATES = { today: 'Today', yesterday: 'Yesterday', last7: 'Last 7 days' };
const COLS = [146, 110, 170, 150, 70, 130, 110, 120, undefined];
const cell = 'px-0! first:pl-4! last:pr-4!';
const REASONS = ['Guest cancelled', 'Wrong item', 'Kitchen error', 'Out of stock', 'Other'];

const long = (d: Date, o: Intl.DateTimeFormatOptions) => d.toLocaleDateString('en-GB', { timeZone: 'UTC', ...o });
/** "Thursday, 10 December 2026", or "4 – 10 December 2026" for a range. */
function rangeLabel(from: string, to: string) {
    const f = new Date(`${from}T00:00:00Z`);
    const t = new Date(`${to}T00:00:00Z`);
    const day = `${t.getUTCDate()} ${long(t, { month: 'long' })} ${t.getUTCFullYear()}`;
    if (from === to) return `${long(t, { weekday: 'long' })}, ${day}`;
    return `${f.getUTCDate()} ${f.getUTCMonth() === t.getUTCMonth() ? '' : long(f, { month: 'long' }) + ' '}– ${day}`.replace('  ', ' ');
}

export default function OrderHistory({
    orders,
    filters,
    tabs,
    summary,
    methods,
    range,
    open_order,
}: {
    orders: { data: Row[]; current_page: number; last_page: number; total: number };
    filters: Filters;
    tabs: Record<'all' | Status, number>;
    summary: Summary;
    methods: { id: number; name: string }[];
    range: { from: string; to: string };
    open_order: number | null;
}) {
    const [openId, setOpenId] = useState<number | null>(open_order); // a link from Stock History arrives with its order open
    const [voidingId, setVoidingId] = useState<number | null>(null);
    const [refundingId, setRefundingId] = useState<number | null>(null);
    const [q, setQ] = useState(filters.q);
    const open = orders.data.find((o) => o.id === openId);
    const voiding = orders.data.find((o) => o.id === voidingId);
    const refunding = orders.data.find((o) => o.id === refundingId);

    const go = (patch: Partial<Record<keyof Filters | 'page', string | number | null>>) =>
        router.get('/orders', { ...filters, page: undefined, ...patch }, { preserveState: true, preserveScroll: true, replace: true });

    useEffect(() => {
        if (q.trim() === filters.q) return;
        const t = setTimeout(() => go({ q: q.trim() }), 300);
        return () => clearTimeout(t);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [q]);

    return (
        <>
            <Head title="Order History" />
            <div className="flex flex-1 flex-col gap-5 px-4 pb-4 md:px-0 md:pb-px">
                <div className="flex items-center gap-3">
                    <div className="flex min-w-0 flex-1 flex-col gap-1">
                        <h1 className="text-h1 text-foreground">Order History</h1>
                        <p className="text-body text-muted-foreground">{rangeLabel(range.from, range.to)} · all orders of the outlet</p>
                    </div>
                    <Select value={filters.date} onValueChange={(date) => go({ date })}>
                        <SelectTrigger className="w-auto" aria-label="Date range">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            {!(filters.date in DATES) && <SelectItem value={filters.date}>{rangeLabel(range.from, range.to).replace(/^\w+, /, '')}</SelectItem>}
                            {Object.entries(DATES).map(([value, label]) => (
                                <SelectItem key={value} value={value}>
                                    {label}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                    <ExportButton path="/orders/export" query={filters} />
                </div>
                <div className="grid grid-cols-2 gap-4 xl:grid-cols-4">
                    <SummaryCard label="Orders" value={summary.orders.toLocaleString('id-ID')} caption={`Dine in ${summary.dine_in} · Takeaway ${summary.takeaway}`} />
                    <SummaryCard label="Total paid" value={formatRupiah(summary.gross)} caption="After tax, excluding refunds" />
                    <SummaryCard
                        label="Voids"
                        value={summary.voids}
                        caption={`${formatRupiah(summary.void_amount)} · ${summary.void_waste} logged as waste`}
                        tone="destructive"
                    />
                    <SummaryCard label="Refunds" value={summary.refunds} caption={formatRupiah(summary.refund_amount)} tone="info" />
                </div>

                <div className="flex flex-1 flex-col gap-4 rounded-xl bg-card p-5 shadow-e1">
                    <div className="flex flex-wrap items-center gap-3">
                        <Tabs
                            label="Status"
                            value={filters.status}
                            onValueChange={(status) => go({ status })}
                            items={[
                                { value: 'all', label: `All ${tabs.all}` },
                                { value: 'completed', label: `Completed ${tabs.completed}` },
                                { value: 'open', label: `Open ${tabs.open}` },
                                { value: 'voided', label: `Voided ${tabs.voided}` },
                                { value: 'refunded', label: `Refunded ${tabs.refunded}` },
                            ]}
                        />
                        <div className="ml-auto flex flex-wrap items-center gap-3">
                            <SearchBar value={q} onValueChange={setQ} placeholder="Order, table or name..." className="w-[240px]" />
                            <Select value={filters.method ? String(filters.method) : 'all'} onValueChange={(v) => go({ method: v === 'all' ? null : v })}>
                                <SelectTrigger className="w-auto" aria-label="Filter by payment method">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="all">All methods</SelectItem>
                                    {methods.map((m) => (
                                        <SelectItem key={m.id} value={String(m.id)}>
                                            {m.name}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </div>
                    </div>
                    {orders.data.length === 0 ? (
                        <EmptyState kind="no-results" title="No orders" description="Nothing matches these filters." />
                    ) : (
                        <div className="overflow-x-auto rounded-md border border-border">
                            <Table style={minTableWidth(COLS, 110)} className="table-fixed border-separate border-spacing-0">
                                <colgroup>
                                    {COLS.map((w, n) => (
                                        <col key={n} style={w ? { width: w } : undefined} />
                                    ))}
                                </colgroup>
                                <TableHeader>
                                    <TableRow>
                                        {['Order', 'Time', 'Type', 'Customer', 'Items', 'Total', 'Method', 'Status'].map((h) => (
                                            <TableHead key={h} className={cell}>
                                                {h}
                                            </TableHead>
                                        ))}
                                        <TableHead className={cell}>
                                            <span className="sr-only">Details</span>
                                        </TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {orders.data.map((o) => (
                                        <TableRow
                                            key={o.id}
                                            data-selected={o.id === openId || undefined}
                                            onOpen={() => setOpenId(o.id)}
                                            className="h-14 border-t-0 hover:bg-secondary data-[selected]:bg-secondary [&>td]:border-b [&>td]:border-border"
                                        >
                                            <TableCell className={`${cell} text-body-strong`}>
                                                <button type="button" className="text-left outline-none focus-visible:underline" onClick={() => setOpenId(o.id)} aria-label={`Open order ${o.number}`}>
                                                    {o.number}
                                                </button>
                                            </TableCell>
                                            <TableCell className={`${cell} whitespace-nowrap text-body-sm text-subtle-foreground`}>{o.time}</TableCell>
                                            <TableCell className={`${cell} truncate text-body-sm`}>{o.where}</TableCell>
                                            <TableCell className={`${cell} truncate pr-2! text-body-sm`}>{o.customer}</TableCell>
                                            <TableCell className={`${cell} text-body-sm text-subtle-foreground`}>{o.items}</TableCell>
                                            <TableCell className={cn(cell, 'whitespace-nowrap text-body-strong', o.status === 'voided' && 'text-muted-foreground line-through')}>
                                                {formatRupiah(o.total)}
                                            </TableCell>
                                            <TableCell className={`${cell} text-body-sm text-subtle-foreground`}>{o.method ?? '—'}</TableCell>
                                            <TableCell className={cell}>
                                                <Badge tone={STATUS[o.status][1]}>{STATUS[o.status][0]}</Badge>
                                            </TableCell>
                                            <TableCell className={cell}>
                                                <ChevronRightIcon className="size-4 text-muted-foreground" aria-hidden="true" />
                                            </TableCell>
                                        </TableRow>
                                    ))}
                                </TableBody>
                            </Table>
                        </div>
                    )}
                    <div className="flex items-center gap-1.5">
                        <span className="flex-1 text-caption text-muted-foreground">
                            Showing {orders.data.length} of {orders.total.toLocaleString('id-ID')} orders
                        </span>
                        {orders.last_page > 1 && <Pagination page={orders.current_page} pageCount={orders.last_page} onPageChange={(page) => go({ page })} />}
                    </div>
                </div>
            </div>

            {open && (
                <DetailPanel
                    order={open}
                    onClose={() => setOpenId(null)}
                    onVoid={() => {
                        setOpenId(null);
                        setVoidingId(open.id);
                    }}
                    onRefund={() => {
                        setOpenId(null);
                        setRefundingId(open.id);
                    }}
                />
            )}
            {voiding?.detail.actions.void && <VoidDialog key={voiding.id} order={voiding} onClose={() => setVoidingId(null)} />}
            {refunding?.detail.actions.refund && (
                <CancelDialog receipt={{ id: refunding.detail.actions.refund.payment_id, total: refunding.detail.actions.refund.total, pickup_number: refunding.detail.actions.refund.pickup_number, method: refunding.detail.actions.refund.method }} onClose={() => setRefundingId(null)} />
            )}
        </>
    );
}

function DetailPanel({ order: o, onClose, onVoid, onRefund }: { order: Row; onClose: () => void; onVoid: () => void; onRefund: () => void }) {
    const { timeline, lines, money, payments, actions } = o.detail;
    const [label, tone] = STATUS[o.status];

    return (
        <PosSheet open onOpenChange={(v) => !v && onClose()} width={480} title={`Order ${o.number}`} subtitle={[o.where, o.customer, o.phone].filter(Boolean).join(' · ')}>
            <Badge tone={tone} size="md" className="self-start">
                {label}
            </Badge>
            <div className="flex flex-col gap-4">
                <h3 className="text-body-strong">Status history</h3>
                <ol className="flex flex-col">
                    {timeline.map((s, i) => (
                        <TimelineStep key={i} step={s} last={i === timeline.length - 1} />
                    ))}
                </ol>
                <h3 className="text-body-strong">Items</h3>
                <ul className="flex flex-col gap-2 rounded-xl bg-secondary p-3.5">
                    {lineRows(lines, (l) => l.total).map(({ line, ...r }) => {
                        const voided = r.lines.every((l) => l.voided);
                        return (
                            <li key={r.key} className={cn('flex gap-2 text-body', voided && 'text-muted-foreground line-through', r.child && 'pl-6')}>
                                <span className={cn(!r.child && 'text-body-strong', !voided && 'text-link')}>{r.qty}x</span>
                                <span className="flex-1">
                                    {r.name}
                                    {!!line?.options.length && <span className="text-caption text-muted-foreground"> · {line.options.join(', ')}</span>}
                                </span>
                                {r.amount !== null && <Money amount={r.amount} />}
                            </li>
                        );
                    })}
                </ul>
                <dl className="flex flex-col gap-3">
                    <Kv k="Subtotal" v={money.subtotal} />
                    {money.discount > 0 && <Kv k="Bill discount" v={-money.discount} />}
                    {money.service > 0 && <Kv k="Service" v={money.service} />}
                    {(money.tax > 0 || o.status === 'open') && <Kv k={o.status === 'open' ? `Tax ${money.tax_rate}%` : 'Tax'} v={money.tax} />}
                    {money.rounding !== 0 && <Kv k="Rounding" v={money.rounding} />}
                    <Kv k="This order" v={money.total} strong />
                    {payments.map((p) => (
                        <div key={p.id} className="flex flex-col gap-1 border-t border-border pt-3">
                            <Kv k={`Paid with ${p.method} · ${p.at}${p.by ? ` · ${p.by}` : ''}`} v={p.total} />
                            <Kv k="Received" v={p.received} />
                            <Kv k="Change" v={p.change} />
                            {p.refunded && <span className="text-caption text-info">Refunded</span>}
                        </div>
                    ))}
                </dl>
            </div>
            <div className="mt-auto flex items-center gap-2.5">
                {actions.void && (
                    <Button variant="ghost" onClick={onVoid}>
                        <TrashIcon /> Void item
                    </Button>
                )}
                {actions.refund && (
                    <Button variant="ghost" onClick={onRefund}>
                        <TrashIcon /> Cancel and refund
                    </Button>
                )}
                <span className="flex-1" />
                {actions.reprint && (
                    <Button variant="outline" asChild>
                        <Link href={actions.reprint}>
                            <PrinterIcon /> Reprint
                        </Link>
                    </Button>
                )}
                {actions.go_to_bill && (
                    <Button asChild>
                        <Link href={actions.go_to_bill}>
                            Go to bill <ArrowRightIcon />
                        </Link>
                    </Button>
                )}
            </div>
        </PosSheet>
    );
}

function Kv({ k, v, strong }: { k: string; v: number; strong?: boolean }) {
    return (
        <div className="flex items-center justify-between">
            <dt className={cn(strong ? 'text-body-strong text-foreground' : 'text-body text-subtle-foreground')}>{k}</dt>
            <dd className={cn(strong ? 'text-price text-foreground' : 'text-body text-foreground')}>
                <Money amount={v} />
            </dd>
        </div>
    );
}

function TimelineStep({ step, last }: { step: Step; last: boolean }) {
    const dot = { done: 'bg-success text-primary-foreground', voided: 'bg-destructive text-primary-foreground', current: 'bg-warning-soft' }[step.state];

    return (
        <li className="flex gap-3">
            <div className="flex flex-col items-center gap-1">
                <span className={cn('flex size-6 items-center justify-center rounded-full', dot)}>
                    {step.state === 'current' ? <span className="size-2 rounded-full bg-warning-400" /> : <CheckIcon className="size-3 stroke-[2.6]" aria-hidden="true" />}
                </span>
                {!last && <span className={cn('h-5 w-0.5 rounded-full', step.state === 'done' ? 'bg-success' : 'bg-border')} />}
            </div>
            <div className="flex flex-col pt-0.5">
                <span className={cn('text-body-strong', step.state === 'voided' ? 'text-destructive' : 'text-foreground')}>{step.label}</span>
                <span className="text-caption text-muted-foreground">{step.meta}</span>
            </div>
        </li>
    );
}

/**
 * The void endpoint's rules apply as they are: before the kitchen starts the stock goes back; from Cooking on it is written off as waste
 * and a PIN from a user who can approve voids is required. The reason and note travel as one reason; the username is what the PIN check needs.
 */
function VoidDialog({ order: o, onClose }: { order: Row; onClose: () => void }) {
    const v = o.detail.actions.void!;
    const [reason, setReason] = useState(REASONS[0]);
    const [note, setNote] = useState('');
    const form = useForm({ line_ids: [] as number[], reason: '', approver_username: '', approver_pin: '' });
    const picked = v.lines.filter((l) => form.data.line_ids.includes(l.id));
    const rows = lineRows(v.lines, (l) => l.amount).filter((r) => !r.child); // a bundle is one choice: the server voids it as a whole
    const toggle = (ids: number[]) => form.setData('line_ids', form.data.line_ids.includes(ids[0]) ? form.data.line_ids.filter((x) => !ids.includes(x)) : [...form.data.line_ids, ...ids]);
    const names = picked.map((l) => l.name).join(', ') || 'the items';
    const other = Object.entries(form.errors).filter(([k]) => !['reason', 'approver_username', 'approver_pin'].includes(k));

    return (
        <PosDialog onOpenChange={(open) => !open && onClose()} width={600} title="Void items" subtitle={`Order ${o.number} · ${o.where} · status ${v.status}`}>
            <form
                id="void-form"
                className="flex flex-col gap-5"
                onSubmit={(e) => {
                    e.preventDefault();
                    form.transform((d) => ({ ...d, reason: note.trim() ? `${reason} · ${note.trim()}` : reason }));
                    form.post(`/orders/${o.id}/void`, { preserveScroll: true, onSuccess: onClose });
                }}
            >
                <fieldset className="flex flex-col gap-5">
                    <legend className="mb-5 text-body-strong">What to void</legend>
                    <div className="flex flex-col rounded-2xl border border-border px-4 py-1">
                        {rows.map((r, i) => (
                            <div key={r.key} className={cn('flex items-center gap-3 py-2.5', i > 0 && 'border-t border-border')}>
                                <div className="flex-1">
                                    <Checkbox checked={form.data.line_ids.includes(r.lines[0].id)} onCheckedChange={() => toggle(r.lines.map((l) => l.id))} label={`${r.qty}x ${r.name}`}
                                        description={r.bundle ? `Voids the whole bundle: ${r.contents}` : undefined} />
                                </div>
                                <Money amount={r.amount ?? 0} />
                            </div>
                        ))}
                    </div>
                    {form.errors.line_ids && <p role="alert" className="text-body-sm text-destructive">{form.errors.line_ids}</p>}
                </fieldset>
                <div className="grid grid-cols-2 gap-3">
                    <div className="flex flex-col gap-1.5">
                        <label htmlFor="void-reason" className="text-body-strong">
                            Reason
                        </label>
                        <Select value={reason} onValueChange={setReason}>
                            <SelectTrigger id="void-reason">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                {REASONS.map((r) => (
                                    <SelectItem key={r} value={r}>
                                        {r}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        {form.errors.reason && <span className="text-caption text-destructive">{form.errors.reason}</span>}
                    </div>
                    <Input label="Note (optional)" maxLength={150} value={note} onChange={(e) => setNote(e.target.value)} />
                </div>
                <div className="flex items-start gap-2.5 rounded-xl bg-warning-soft p-3.5 text-body-sm text-warning">
                    <AlertIcon className="mt-0.5 size-4 shrink-0" aria-hidden="true" />
                    <p>
                        {v.after_kitchen
                            ? `Already cooking: the stock for ${names} stays deducted and is logged as Waste (void) in Stock History. Voids while Pending return the stock.`
                            : `Not cooked yet: the stock for ${names} goes back to Stock History.`}
                    </p>
                </div>
                {v.after_kitchen && (
                    <div className="flex flex-col gap-2.5 rounded-2xl bg-secondary p-4">
                        <h3 className="flex items-center gap-2 text-body-strong">
                            <UserIcon className="size-4 text-primary" aria-hidden="true" /> Approval needed
                        </h3>
                        <p className="text-caption text-muted-foreground">PIN of the Owner or of a staff member with the Approve void permission (set in User Access).</p>
                        <div className="flex items-end gap-4">
                            <PinInput
                                label={
                                    <span className="flex w-[340px] items-baseline justify-between">
                                        Approver PIN <span className="text-caption font-normal text-muted-foreground">6 digits</span>
                                    </span>
                                }
                                value={form.data.approver_pin}
                                onChange={(p) => form.setData('approver_pin', p)}
                                error={!!form.errors.approver_pin}
                                helper={form.errors.approver_pin}
                            />
                            <Input label="Approver username" autoComplete="off" value={form.data.approver_username} error={form.errors.approver_username} onChange={(e) => form.setData('approver_username', e.target.value)} />
                        </div>
                    </div>
                )}
                {/* Service errors (lines, status) arrive under keys this form does not have. */}
                {other.map(([k, e]) => (
                    <p key={k} role="alert" className="text-body-sm text-destructive">
                        {e}
                    </p>
                ))}
            </form>
            <div className="flex justify-end gap-2.5">
                <Button variant="secondary" onClick={onClose}>
                    Cancel
                </Button>
                <Button type="submit" form="void-form" variant="destructive" disabled={picked.length === 0} loading={form.processing}>
                    <TrashIcon /> Void {picked.length || ''} {picked.length === 1 ? 'item' : 'items'}
                    {picked.length > 0 && <> · {formatRupiah(picked.reduce((n, l) => n + l.amount, 0))}</>}
                </Button>
            </div>
        </PosDialog>
    );
}
