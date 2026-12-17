import { Head, router, useForm } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { ArrowRightIcon, CheckIcon, TrashIcon, XCircleIcon, XIcon } from '@/components/icons';
import { EmptyState } from '@/components/maple/empty-state';
import { IconButton } from '@/components/maple/icon-button';
import { SearchBar } from '@/components/maple/search-bar';
import { SummaryCard } from '@/components/maple/summary-card';
import { PosDialog } from '@/components/pos/pos-panel';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Avatar, AvatarFallback } from '@/components/ui/avatar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Pagination } from '@/components/ui/pagination';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Sheet, SheetClose, SheetContent, SheetDescription, SheetTitle } from '@/components/ui/sheet';
import { minTableWidth, Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Tabs } from '@/components/ui/tabs';
import { formatRupiah } from '@/lib/money';
import { cn } from '@/lib/utils';

type Visit = { when: string; where: string; items: string; total: number };
type Row = {
    id: number;
    name: string;
    phone: string | null;
    note: string | null;
    removed: boolean;
    regular: boolean;
    visits: number;
    spent: number;
    per_visit: number;
    since: string;
    last_visit: string | null;
    last_day: string | null;
    last_where: string | null;
    favourites: { name: string; qty: number }[];
    recent_visits: Visit[];
};
type Filters = { tab: 'all' | 'regulars'; q: string; seen: 'any' | '7' | '30' | '90' };
type Summary = { customers: number; new_month: number; month_name: string; regulars: number; repeat_rate: number | null; regular_rule: string };

const SEEN = { any: 'any time', '7': '7 days', '30': '30 days', '90': '90 days' };
const COLS = [266, 150, 90, 180, 150, 175, undefined];
const cell = 'px-0! first:pl-4! last:pr-4!';
const SHORT_LIST = 4;
const initials = (name: string) =>
    name
        .split(' ')
        .map((w) => w[0])
        .join('')
        .slice(0, 2)
        .toUpperCase();

export default function Customers({ customers, filters, summary }: { customers: { data: Row[]; current_page: number; last_page: number; total: number }; filters: Filters; summary: Summary }) {
    const [openId, setOpenId] = useState<number | null>(null);
    const [removingId, setRemovingId] = useState<number | null>(null);
    const [q, setQ] = useState(filters.q);
    const open = customers.data.find((c) => c.id === openId);
    const removing = customers.data.find((c) => c.id === removingId);
    const filtered = filters.tab !== 'all' || filters.q !== '' || filters.seen !== 'any';

    const go = (patch: Partial<Record<keyof Filters | 'page', string | number | null>>) =>
        router.get('/customers', { ...filters, page: undefined, ...patch }, { preserveState: true, preserveScroll: true, replace: true });

    useEffect(() => {
        if (q.trim() === filters.q) return;
        const t = setTimeout(() => go({ q: q.trim() }), 300);
        return () => clearTimeout(t);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [q]);

    return (
        <>
            <Head title="Customers" />
            <div className="flex flex-1 flex-col gap-5 px-4 pb-4 md:px-0 md:pb-px">
                <div className="flex items-center gap-3">
                    <div className="flex min-w-0 flex-1 flex-col gap-1">
                        <h1 className="text-h1 text-foreground">Customers</h1>
                        <p className="text-body text-muted-foreground">Guests from table QR and takeaway orders · matched by phone number</p>
                    </div>
                    {/* Export is not built yet: its slot stays empty so the header keeps the design's layout. */}
                    <div aria-hidden className="hidden w-[116px] md:block" />
                </div>
                <div className="grid grid-cols-2 gap-4 xl:grid-cols-4">
                    <SummaryCard label="Customers" value={summary.customers.toLocaleString('id-ID')} caption="each one matched by phone" />
                    <SummaryCard label="New this month" value={summary.new_month.toLocaleString('id-ID')} caption={`first visit in ${summary.month_name}`} />
                    <SummaryCard label="Regulars" value={summary.regulars.toLocaleString('id-ID')} caption={summary.regular_rule} />
                    <SummaryCard label="Repeat rate" value={summary.repeat_rate === null ? '—' : `${summary.repeat_rate}%`} caption="came back within 30 days" tone="success" />
                </div>

                <div className="flex flex-1 flex-col gap-4 rounded-xl bg-card p-5 shadow-e1">
                    <div className="flex flex-wrap items-center gap-3">
                        <Tabs
                            label="Show"
                            value={filters.tab}
                            onValueChange={(tab) => go({ tab })}
                            items={[
                                { value: 'all', label: `All ${summary.customers}` },
                                { value: 'regulars', label: `Regulars ${summary.regulars}` },
                            ]}
                        />
                        <div className="ml-auto flex flex-wrap items-center gap-3">
                            <SearchBar value={q} onValueChange={setQ} placeholder="Name or phone..." className="w-[240px]" />
                            <Select value={filters.seen} onValueChange={(seen) => go({ seen })}>
                                <SelectTrigger className="w-auto" aria-label="Last visit">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    {Object.entries(SEEN).map(([value, label]) => (
                                        <SelectItem key={value} value={value}>
                                            Last visit: {label}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </div>
                    </div>
                    {customers.data.length === 0 ? (
                        <EmptyState
                            kind={filtered ? 'no-results' : 'no-data'}
                            title={filtered ? 'No customers match' : 'No customers yet'}
                            description={filtered ? 'Try another search or filter.' : 'Guests who leave a phone number when they order appear here.'}
                        />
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
                                        {['Customer', 'Phone', 'Visits', 'Last visit', 'Total spent', 'Favorite'].map((h) => (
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
                                    {customers.data.map((c) => (
                                        <TableRow
                                            key={c.id}
                                            data-selected={c.id === openId || c.id === removingId || undefined}
                                            onClick={() => setOpenId(c.id)}
                                            className="h-[60px] cursor-pointer border-t-0 hover:bg-secondary data-[selected]:bg-secondary [&>td]:border-b [&>td]:border-border"
                                        >
                                            <TableCell className={cell}>
                                                <div className="flex items-center gap-2.5">
                                                    <Avatar size="sm">
                                                        <AvatarFallback>{initials(c.name)}</AvatarFallback>
                                                    </Avatar>
                                                    <div className="flex min-w-0 items-center gap-1.5">
                                                        <span className="truncate text-body-strong">{c.name}</span>
                                                        {c.regular && <Badge tone="primary">Regular</Badge>}
                                                    </div>
                                                </div>
                                            </TableCell>
                                            <TableCell className={cn(cell, !c.phone && 'text-subtle-foreground')}>{c.phone ?? '—'}</TableCell>
                                            <TableCell className={`${cell} text-body-strong`}>{c.visits}</TableCell>
                                            <TableCell className={cell}>
                                                {c.last_visit ? (
                                                    <div className="flex flex-col">
                                                        <span>{c.last_visit}</span>
                                                        <span className="text-caption text-muted-foreground">{c.last_where}</span>
                                                    </div>
                                                ) : (
                                                    <span className="text-subtle-foreground">—</span>
                                                )}
                                            </TableCell>
                                            <TableCell className={`${cell} whitespace-nowrap text-body-strong tabular-nums`}>{formatRupiah(c.spent)}</TableCell>
                                            <TableCell className={`${cell} truncate text-subtle-foreground`}>{c.favourites[0]?.name ?? '—'}</TableCell>
                                            <TableCell className={`${cell} text-right`}>
                                                <IconButton
                                                    variant="ghost"
                                                    size="sm"
                                                    className="text-muted-foreground"
                                                    aria-label={`Open ${c.name}`}
                                                    icon={<ArrowRightIcon />}
                                                    onClick={(e) => {
                                                        e.stopPropagation();
                                                        setOpenId(c.id);
                                                    }}
                                                />
                                            </TableCell>
                                        </TableRow>
                                    ))}
                                </TableBody>
                            </Table>
                        </div>
                    )}
                    <div className="flex items-center gap-1.5">
                        <span className="flex-1 text-caption text-muted-foreground">
                            Showing {customers.data.length} of {customers.total.toLocaleString('id-ID')} customers
                        </span>
                        {customers.last_page > 1 && <Pagination page={customers.current_page} pageCount={customers.last_page} onPageChange={(page) => go({ page })} />}
                    </div>
                </div>
            </div>

            {open && (
                <DetailPanel
                    key={open.id}
                    customer={open}
                    onClose={() => setOpenId(null)}
                    onRemove={() => {
                        setOpenId(null);
                        setRemovingId(open.id);
                    }}
                />
            )}
            {removing && <RemoveDialog key={removing.id} customer={removing} onClose={() => setRemovingId(null)} />}
        </>
    );
}

function DetailPanel({ customer: c, onClose, onRemove }: { customer: Row; onClose: () => void; onRemove: () => void }) {
    const [all, setAll] = useState(false);
    const form = useForm({ name: c.name, phone: c.phone ?? '', note: c.note ?? '' });
    const visits = all ? c.recent_visits : c.recent_visits.slice(0, SHORT_LIST);

    return (
        <Sheet open onOpenChange={(o) => !o && onClose()}>
            <SheetContent close={false} style={{ width: 540, maxWidth: '100%' }} className="gap-5 overflow-y-auto border-l-0 p-7 sm:max-w-none lg:max-w-none">
                <div className="flex items-center gap-3">
                    <Avatar size="lg">
                        <AvatarFallback>{initials(c.name)}</AvatarFallback>
                    </Avatar>
                    <div className="flex min-w-0 flex-1 flex-col gap-0.5">
                        <div className="flex items-center gap-2">
                            <SheetTitle className="text-h3">{c.name}</SheetTitle>
                            {c.regular && <Badge tone="primary">Regular</Badge>}
                        </div>
                        <SheetDescription className="text-body text-muted-foreground">{[`Customer since ${c.since}`, c.phone].filter(Boolean).join(' · ')}</SheetDescription>
                    </div>
                    <SheetClose asChild>
                        <IconButton variant="ghost" icon={<XIcon />} aria-label="Close" />
                    </SheetClose>
                </div>
                <dl className="grid grid-cols-4 gap-3 rounded-2xl bg-secondary p-4">
                    {[
                        ['Visits', c.visits],
                        ['Total spent', formatRupiah(c.spent)],
                        ['Per visit', formatRupiah(c.per_visit)],
                        ['Last visit', c.last_day ?? '—'],
                    ].map(([k, v]) => (
                        <div key={k} className="flex flex-col">
                            <dt className="text-caption text-muted-foreground">{k}</dt>
                            <dd className="text-h4 text-foreground">{v}</dd>
                        </div>
                    ))}
                </dl>
                <h3 className="text-body-strong">Favorite items</h3>
                <div className="flex flex-wrap gap-2">
                    {c.favourites.length ? (
                        c.favourites.map((f) => (
                            <Badge key={f.name} size="md">
                                {f.name} × {f.qty}
                            </Badge>
                        ))
                    ) : (
                        <span className="text-caption text-muted-foreground">No paid orders yet.</span>
                    )}
                </div>
                {c.removed ? (
                    <p className="text-caption text-muted-foreground">Personal data of this guest was removed. Orders and sales stay in the reports.</p>
                ) : (
                    <form
                        id="customer-form"
                        className="flex flex-col gap-5"
                        onSubmit={(e) => {
                            e.preventDefault();
                            form.put(`/customers/${c.id}`, { preserveScroll: true });
                        }}
                    >
                        <div className="flex gap-3">
                            <div className="flex-1">
                                <Input label="Name" value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} error={form.errors.name} />
                            </div>
                            <div className="w-[190px] shrink-0">
                                <Input label="Phone" inputMode="tel" value={form.data.phone} onChange={(e) => form.setData('phone', e.target.value)} error={form.errors.phone} />
                            </div>
                        </div>
                        <Input label="Staff note (not shown to the guest)" value={form.data.note} onChange={(e) => form.setData('note', e.target.value)} error={form.errors.note} />
                    </form>
                )}
                <div className="flex items-center">
                    <h3 className="flex-1 text-body-strong">Recent visits</h3>
                    {c.visits > SHORT_LIST && c.recent_visits.length > SHORT_LIST && (
                        <Button type="button" variant="link" size="sm" onClick={() => setAll(!all)}>
                            {all ? 'Show less' : `All ${c.visits} visits`} <ArrowRightIcon className={all ? '-rotate-90' : ''} />
                        </Button>
                    )}
                </div>
                {visits.length ? (
                    <ul className="flex flex-col rounded-2xl border border-border px-4 py-1">
                        {visits.map((v, i) => (
                            <li key={i} className={cn('flex items-center gap-3 py-2.5', i > 0 && 'border-t border-border')}>
                                <div className="flex min-w-0 flex-1 flex-col">
                                    <span className="text-body-strong">
                                        {v.when} · {v.where}
                                    </span>
                                    <span className="text-caption text-muted-foreground">{v.items}</span>
                                </div>
                                <span className="text-body-strong tabular-nums">{formatRupiah(v.total)}</span>
                            </li>
                        ))}
                    </ul>
                ) : (
                    <p className="text-caption text-muted-foreground">No paid visits yet.</p>
                )}
                {!c.removed && (
                    <div className="mt-auto flex items-center gap-2.5">
                        <Button type="button" variant="ghost" onClick={onRemove}>
                            <TrashIcon /> Remove personal data
                        </Button>
                        <span className="flex-1" />
                        <Button type="submit" form="customer-form" loading={form.processing}>
                            <CheckIcon /> Save changes
                        </Button>
                    </div>
                )}
            </SheetContent>
        </Sheet>
    );
}

/** Irreversible: the name, phone and note go, the sales stay. The guest's word REMOVE must be typed. */
function RemoveDialog({ customer: c, onClose }: { customer: Row; onClose: () => void }) {
    const form = useForm({ confirm: '' });

    return (
        <PosDialog onOpenChange={(o) => !o && onClose()} width={480} title="Remove personal data" subtitle={[c.name, c.phone, `${c.visits} ${c.visits === 1 ? 'visit' : 'visits'}`].filter(Boolean).join(' · ')}>
            <Alert className="rounded-xl border-0 bg-error-100 p-3.5 has-[>svg]:grid-cols-[18px_1fr] has-[>svg]:gap-x-3">
                <XCircleIcon className="size-[18px] text-error-600" />
                <AlertTitle className="text-body text-error-700">This cannot be undone</AlertTitle>
                <AlertDescription className="text-body-sm text-foreground">Use it when the guest asks to be forgotten.</AlertDescription>
            </Alert>
            <ul className="flex flex-col gap-2.5">
                <li className="flex items-center gap-2.5 text-body">
                    <XIcon className="size-4 shrink-0 text-destructive" aria-hidden /> Name, phone and staff note are erased
                </li>
                <li className="flex items-center gap-2.5 text-body">
                    <CheckIcon className="size-4 shrink-0 text-success" aria-hidden /> Orders and sales stay in reports as "Removed guest"
                </li>
                <li className="flex items-center gap-2.5 text-body">
                    <CheckIcon className="size-4 shrink-0 text-success" aria-hidden /> Written to the audit log with who removed it and when
                </li>
            </ul>
            <form
                id="remove-form"
                onSubmit={(e) => {
                    e.preventDefault();
                    form.post(`/customers/${c.id}/remove-data`, { preserveScroll: true, onSuccess: onClose });
                }}
            >
                <Input label="Type REMOVE to confirm" autoComplete="off" value={form.data.confirm} onChange={(e) => form.setData('confirm', e.target.value)} error={form.errors.confirm} />
            </form>
            <div className="flex justify-end gap-2.5">
                <Button variant="secondary" onClick={onClose}>
                    Cancel
                </Button>
                <Button type="submit" form="remove-form" variant="destructive" disabled={form.data.confirm !== 'REMOVE'} loading={form.processing}>
                    <TrashIcon /> Remove data
                </Button>
            </div>
        </PosDialog>
    );
}
