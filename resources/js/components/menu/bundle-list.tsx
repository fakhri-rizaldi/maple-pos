import { Head, usePage } from '@inertiajs/react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { EditIcon, PlusIcon } from '@/components/icons';
import { DeleteOrArchiveDialog } from '@/components/maple/delete-or-archive-dialog';
import { EmptyState } from '@/components/maple/empty-state';
import { IconButton } from '@/components/maple/icon-button';
import { MenuPhoto } from '@/components/maple/menu-photo';
import { SearchBar } from '@/components/maple/search-bar';
import { BundleForm } from '@/components/menu/bundle-form';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { contents } from '@/lib/bundles';
import type { Bundle } from '@/lib/bundles';
import { beforeTax, formatRupiah } from '@/lib/money';
import { cn } from '@/lib/utils';

/** Any menu item, archived ones included; `cost` is null without a recipe. `option_cost`: extra cost of its required options, [cheapest, dearest]. */
export type CatalogItem = { id: number; name: string; price: number; menu_category_id: number; archived: boolean; cost: number | null; option_cost?: [number, number] | null };
type Parts = { items: { menu_item_id: number; qty: number | string }[]; groups: { pick: number; options: { menu_item_id: number; upcharge: number | string }[] }[] };

const sum = (ns: number[]) => ns.reduce((a, b) => a + b, 0);

/** The menu page's tax mode: with tax included, a margin counts what is paid less the PPN inside it (BillMath::beforeTax). */
export type TaxMode = { rate: number; included: boolean };
export const useTaxMode = (): TaxMode => usePage<{ tax?: TaxMode }>().props.tax ?? { rate: 0, included: false };

/** Normal price counted for one pick of a group: the average option, less its upcharge (the guest pays that on top of the bundle price). */
export const pickPrice = (g: Parts['groups'][number], catalog: CatalogItem[]) =>
    g.options.length ? Math.round(sum(g.options.map((o) => (catalog.find((i) => i.id === o.menu_item_id)?.price ?? 0) - Number(o.upcharge))) / g.options.length) : 0;

/** Normal price, guest saving, cost and margin of a bundle without upcharges. Cost is null when an item inside has no recipe. */
export function figures(b: Parts, price: number, catalog: CatalogItem[], tax: TaxMode = { rate: 0, included: false }) {
    const item = (id: number) => catalog.find((i) => i.id === id);
    // What the outlet keeps of what the guest pays (bundle price + upcharges): less the PPN inside it when prices include tax.
    const kept = (paid: number) => beforeTax(paid, tax.rate, tax.included);
    const normal = sum(b.items.map((i) => (item(i.menu_item_id)?.price ?? 0) * Number(i.qty))) + sum(b.groups.map((g) => pickPrice(g, catalog) * g.pick));
    const known = [...b.items, ...b.groups.flatMap((g) => g.options)].every((i) => item(i.menu_item_id)?.cost != null);
    const cost = known
        ? Math.round(sum(b.items.map((i) => item(i.menu_item_id)!.cost! * Number(i.qty))) + sum(b.groups.map((g) => (g.options.length ? (sum(g.options.map((o) => item(o.menu_item_id)!.cost!)) / g.options.length) * g.pick : 0))))
        : null;
    const pct = (paid: number, c: number, k = kept(paid)) => (k > 0 ? Math.round(((k - c) / k) * 100) : null);
    // One unit's HPP with its required options at their cheapest (dear = false) or dearest.
    const unitCost = (id: number, dear: boolean) => (item(id)?.cost ?? 0) + (item(id)?.option_cost?.[dear ? 1 : 0] ?? 0);
    const fixedCost = (dear: boolean) => sum(b.items.map((i) => unitCost(i.menu_item_id, dear) * Number(i.qty)));
    // What the guest's picks can do to the profit: every pick on the option that earns least (upcharge − HPP), or on the one that earns most.
    const extreme = (best: boolean) => b.groups.reduce((acc, g) => {
        const earn = g.options.map((o) => ({ up: Number(o.upcharge), cost: unitCost(o.menu_item_id, !best) }));
        if (!earn.length) return acc;
        const o = earn.reduce((x, y) => ((y.up - y.cost > x.up - x.cost) === best ? y : x));
        return { paid: acc.paid + o.up * g.pick, cost: acc.cost + o.cost * g.pick };
    }, { paid: price, cost: fixedCost(!best) });
    const [lo, hi] = [extreme(false), extreme(true)];
    const costRange = [
        fixedCost(false) + sum(b.groups.map((g) => (g.options.length ? Math.min(...g.options.map((o) => unitCost(o.menu_item_id, false))) * g.pick : 0))),
        fixedCost(true) + sum(b.groups.map((g) => (g.options.length ? Math.max(...g.options.map((o) => unitCost(o.menu_item_id, true))) * g.pick : 0))),
    ] as const;
    // The guest's saving per pick: normal price of what they took (fixed items + the chosen option's menu price) less what they paid (price + upcharge).
    const saving = (o: Parts['groups'][number]['options'][number]) => (item(o.menu_item_id)?.price ?? 0) - Number(o.upcharge);
    const base = sum(b.items.map((i) => (item(i.menu_item_id)?.price ?? 0) * Number(i.qty))) - price;
    const best = b.groups.map((g) => (g.options.length ? Math.max(...g.options.map(saving)) * g.pick : 0));
    const worst = b.groups.map((g) => (g.options.length ? Math.min(...g.options.map(saving)) * g.pick : 0));
    const savesRange = [base + sum(worst), base + sum(best)] as const;
    /** The first option that makes the bundle dearer than buying the items separately, the other groups at their best. */
    const dearPick = b.groups.flatMap((g, n) => g.options.filter((o) => base + saving(o) * g.pick + sum(best) - best[n] < 0)).map((o) => item(o.menu_item_id)?.name)[0] ?? null;
    /** Portions in one bundle, each carrying the per-portion overhead the menu page uses: fixed items by qty, plus every pick. */
    const portions = sum(b.items.map((i) => Number(i.qty))) + sum(b.groups.map((g) => g.pick));
    return {
        normal, saves: normal - price, cost, portions, savesRange, dearPick,
        /** HPP range over the picks and the required options; null without full costs. */
        costRange: known ? costRange : null,
        // The list's one margin is the dearest case (required options at their dearest), never rosier than the form's range.
        margin: known && price > 0 ? pct(lo.paid, lo.cost) : null,
        /** Margin range over the guest's picks (equal when no pick changes it); null without full costs. */
        marginRange: known && price > 0 ? [pct(lo.paid, lo.cost), pct(hi.paid, hi.cost)] as const : null,
        /** Profit range (price + upcharges − HPP) before overhead. */
        profitRange: known ? [kept(lo.paid) - lo.cost, kept(hi.paid) - hi.cost] as const : null,
    };
}

const DAYS = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
const date = (iso: string, o: Intl.DateTimeFormatOptions = { day: 'numeric', month: 'short' }) => new Date(`${iso}T00:00:00Z`).toLocaleDateString('en-GB', { timeZone: 'UTC', ...o });

/** The schedule columns a bundle and a menu discount share. */
export type Scheduled = Pick<Bundle, 'days' | 'starts_at' | 'ends_at' | 'starts_on' | 'ends_on' | 'is_active'>;

/** "Always", "Sat–Sun", "Daily 14:00–17:00", "24–26 Dec". */
export function when(b: Scheduled) {
    const { starts_on: from, ends_on: to } = b;
    const dates = from && to ? (from === to ? date(from) : `${from.slice(0, 7) === to.slice(0, 7) ? date(from, { day: 'numeric' }) : date(from)}–${date(to)}`) : from ? `From ${date(from)}` : to ? `Until ${date(to)}` : '';
    const days = [...b.days].sort();
    const run = days.length > 1 && days[days.length - 1] - days[0] === days.length - 1;
    const week = days.length === 7 ? '' : run ? `${DAYS[days[0] - 1]}–${DAYS[days[days.length - 1] - 1]}` : days.map((d) => DAYS[d - 1]).join(', ');
    const hours = b.starts_at && b.ends_at ? `${b.starts_at.slice(0, 5)}–${b.ends_at.slice(0, 5)}` : '';
    return [dates, week || (hours && !dates ? 'Daily' : ''), hours].filter(Boolean).join(' ') || 'Always';
}

export function status(b: Scheduled & { sold_out?: boolean }, today: string): [string, 'success' | 'info' | 'danger' | 'neutral'] {
    if (!b.is_active) return ['Inactive', 'neutral'];
    if (b.ends_on && b.ends_on < today) return ['Ended', 'neutral'];
    if (b.starts_on && b.starts_on > today) return ['Scheduled', 'info'];
    return b.sold_out ? ['Sold out', 'danger'] : ['Active', 'success'];
}

const cell = 'px-0! first:pl-4! last:pr-4!';

/** Bundles tab of the Menu List. */
export function BundleList({ now, bundles, catalog, categories, views, overhead = null }: { now: string; bundles: Bundle[]; catalog: CatalogItem[]; categories: { id: number; name: string }[]; views: ReactNode; overhead?: number | null }) {
    const [query, setQuery] = useState('');
    const [editing, setEditing] = useState<Bundle | 'new' | null>(null);
    const [deleting, setDeleting] = useState<Bundle | null>(null);
    const tax = useTaxMode();
    const today = new Date(now).toLocaleDateString('en-CA', { timeZone: 'Asia/Jakarta' });
    const shown = bundles.filter((b) => b.name.toLowerCase().includes(query.trim().toLowerCase()));

    return (
        <>
            <Head title="Menu List" />
            <div className="pos-touch flex flex-1 flex-col gap-5 px-4 pb-4 md:px-0 md:pb-px">
                <div className="flex items-center gap-3">
                    <div className="flex min-w-0 flex-1 flex-col gap-1">
                        <h1 className="text-h1 text-foreground">Menu List</h1>
                        <p className="text-body text-muted-foreground">
                            {catalog.filter((i) => !i.archived).length} items · {bundles.length} {bundles.length === 1 ? 'bundle' : 'bundles'} · bundles show as their own category on POS and the QR menu
                        </p>
                    </div>
                    <Button onClick={() => setEditing('new')}>
                        <PlusIcon /> Add bundle
                    </Button>
                </div>
                <div className="flex flex-1 flex-col gap-4 rounded-xl bg-card p-5 shadow-e1">
                    <div className="flex flex-wrap items-center gap-3">
                        {views}
                        <SearchBar value={query} onValueChange={setQuery} placeholder="Search bundles..." className="ml-auto w-[240px] max-sm:w-full" />
                    </div>
                    {shown.length === 0 ? (
                        <EmptyState
                            kind={bundles.length ? 'no-results' : 'no-data'}
                            title={bundles.length ? 'No bundles match' : 'No bundles yet'}
                            description={bundles.length ? 'Try another search.' : 'Sell items together at one price, with choices for the guest.'}
                        />
                    ) : (
                        <div className="overflow-hidden rounded-md border border-border">
                            <Table className="table-fixed lg:min-w-[820px] border-separate border-spacing-0">
                                <colgroup>
                                    <col />
                                    {[120, 120, 110, 80, 150, 95, 56].map((w, i) => (
                                        <col key={i} style={{ width: w }} className={cn(i === 1 && 'max-xl:hidden', i < 5 && 'max-lg:hidden')} />
                                    ))}
                                </colgroup>
                                <TableHeader>
                                    <TableRow>
                                        {['Bundle', 'Price', 'Normal price', 'Guest saves', 'Margin', 'Available', 'Status'].map((h) => (
                                            <TableHead key={h} className={cn(cell, h === 'Normal price' && 'max-xl:hidden', !['Bundle', 'Status'].includes(h) && 'max-lg:hidden')}>
                                                {h}
                                            </TableHead>
                                        ))}
                                        <TableHead className={cell}>
                                            <span className="sr-only">Actions</span>
                                        </TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {shown.map((b) => {
                                        const f = figures(b, b.price, catalog, tax);
                                        const [label, tone] = status(b, today);
                                        return (
                                            <TableRow key={b.id} onOpen={() => setEditing(b)} className={cn('h-[72px] border-t-0 hover:bg-secondary [&>td]:border-b [&>td]:border-border', editing === b && 'bg-secondary')}>
                                                <TableCell className={cell}>
                                                    <div className="flex items-center gap-3 pr-3">
                                                        <MenuPhoto src={b.photo_url} category="Bundles" className={cn('size-12 rounded-md max-sm:hidden', !b.is_active && 'opacity-50')} />
                                                        <div className="flex min-w-0 flex-col gap-0.5">
                                                            <div className="truncate text-body-strong max-sm:whitespace-normal">{b.name}</div>
                                                            {/* Narrow screens keep name, status and edit; the price and the days move under the name. */}
                                                            <div className="text-caption whitespace-normal lg:hidden">{formatRupiah(b.price)} · {when(b)}</div>
                                                            <div className="truncate text-caption text-muted-foreground" title={contents(b)}>{contents(b)}</div>
                                                        </div>
                                                    </div>
                                                </TableCell>
                                                <TableCell className={`${cell} text-body-strong tabular-nums max-lg:hidden`}>{formatRupiah(b.price)}</TableCell>
                                                <TableCell className={cn(cell, 'tabular-nums text-subtle-foreground max-xl:hidden', f.saves > 0 && 'line-through')}>{formatRupiah(f.normal)}</TableCell>
                                                <TableCell className={cn(cell, 'tabular-nums max-lg:hidden', f.saves > 0 ? 'text-success' : 'text-muted-foreground')}>{f.saves > 0 ? formatRupiah(f.saves) : '—'}</TableCell>
                                                <TableCell className={`${cell} tabular-nums max-lg:hidden`}>{f.margin === null ? '—' : `${f.margin}%`}</TableCell>
                                                <TableCell className={`${cell} pr-3! whitespace-normal text-subtle-foreground max-lg:hidden`}>{when(b)}</TableCell>
                                                <TableCell className={cell}>
                                                    <Badge tone={tone}>{label}</Badge>
                                                </TableCell>
                                                <TableCell className={`${cell} text-right`}>
                                                    <IconButton variant="ghost" size="sm" className="text-muted-foreground" aria-label={`Edit ${b.name}`} icon={<EditIcon />} onClick={() => setEditing(b)} />
                                                </TableCell>
                                            </TableRow>
                                        );
                                    })}
                                </TableBody>
                            </Table>
                        </div>
                    )}
                    <p className="text-caption text-muted-foreground">Stock is taken from each item in the bundle by its recipe. If one item is sold out, the bundle is sold out too. The kitchen ticket lists every item.</p>
                </div>
            </div>

            {deleting && <DeleteOrArchiveDialog name={deleting.name} kind="bundle" referenced={false} url={`/bundles/${deleting.id}`} onClose={() => setDeleting(null)} />}
            {editing && (
                <BundleForm
                    key={editing === 'new' ? 'new' : editing.id}
                    bundle={editing === 'new' ? null : editing}
                    catalog={catalog}
                    categories={categories}
                    overhead={overhead}
                    onClose={() => setEditing(null)}
                    onDelete={(b) => { setEditing(null); setDeleting(b); }}
                />
            )}
        </>
    );
}
