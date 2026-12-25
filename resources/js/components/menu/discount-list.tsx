import { Head } from '@inertiajs/react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { EditIcon, PlusIcon } from '@/components/icons';
import { EmptyState } from '@/components/maple/empty-state';
import { IconButton } from '@/components/maple/icon-button';
import { SearchBar } from '@/components/maple/search-bar';
import { status, when } from '@/components/menu/bundle-list';
import type { CatalogItem } from '@/components/menu/bundle-list';
import { DiscountForm } from '@/components/menu/discount-form';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import type { MenuDiscount } from '@/lib/menu-discounts';
import { formatRupiah } from '@/lib/money';
import { cn } from '@/lib/utils';

const cell = 'px-0! first:pl-4! last:pr-4!';
const off = (d: MenuDiscount) => (d.type === 'percent' ? `−${d.value}%` : `−${formatRupiah(d.value)}`);

/** Discounts tab of Promotions. */
export function DiscountList({ now, discounts, catalog, categories, views }: { now: string; discounts: MenuDiscount[]; catalog: CatalogItem[]; categories: { id: number; name: string }[]; views: ReactNode }) {
    const [query, setQuery] = useState('');
    const [editing, setEditing] = useState<MenuDiscount | 'new' | null>(null);
    const today = new Date(now).toLocaleDateString('en-CA', { timeZone: 'Asia/Jakarta' });
    const shown = discounts.filter((d) => d.name.toLowerCase().includes(query.trim().toLowerCase()));

    return (
        <>
            <Head title="Promotions" />
            <div className="pos-touch flex flex-1 flex-col gap-5 px-4 pb-4 md:px-0 md:pb-px">
                <div className="flex items-center gap-3">
                    <div className="flex min-w-0 flex-1 flex-col gap-1">
                        <h1 className="text-h1 text-foreground">Promotions</h1>
                        <p className="text-body text-muted-foreground">{discounts.length} {discounts.length === 1 ? 'discount' : 'discounts'} · applied automatically when an item is ordered</p>
                    </div>
                    <Button onClick={() => setEditing('new')}>
                        <PlusIcon /> Add discount
                    </Button>
                </div>
                <div className="flex flex-1 flex-col gap-4 rounded-xl bg-card p-5 shadow-e1">
                    <div className="flex flex-wrap items-center gap-3">
                        {views}
                        <SearchBar value={query} onValueChange={setQuery} placeholder="Search discounts…" className="ml-auto w-[240px] max-sm:w-full" />
                    </div>
                    {shown.length === 0 ? (
                        <EmptyState
                            kind={discounts.length ? 'no-results' : 'no-data'}
                            title={discounts.length ? 'No discounts match' : 'No discounts yet'}
                            description={discounts.length ? 'Try another search.' : 'No discounts yet. Add one to run a promo on chosen items.'}
                        />
                    ) : (
                        <div className="overflow-hidden rounded-md border border-border">
                            <Table className="table-fixed lg:min-w-[720px] border-separate border-spacing-0">
                                <colgroup>
                                    <col />
                                    {[110, 220, 170, 95, 56].map((w, i) => (
                                        <col key={i} style={{ width: w }} className={cn(i === 1 && 'max-xl:hidden', i === 2 && 'max-lg:hidden')} />
                                    ))}
                                </colgroup>
                                <TableHeader>
                                    <TableRow>
                                        {['Discount', 'Value', 'Items', 'Available', 'Status'].map((h) => (
                                            <TableHead key={h} className={cn(cell, h === 'Items' && 'max-xl:hidden', h === 'Available' && 'max-lg:hidden')}>
                                                {h}
                                            </TableHead>
                                        ))}
                                        <TableHead className={cell}>
                                            <span className="sr-only">Actions</span>
                                        </TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {shown.map((d) => {
                                        const [label, tone] = status(d, today);
                                        return (
                                            <TableRow key={d.id} onOpen={() => setEditing(d)} className={cn('h-[72px] border-t-0 hover:bg-secondary [&>td]:border-b [&>td]:border-border', editing === d && 'bg-secondary')}>
                                                <TableCell className={cell}>
                                                    <div className="flex min-w-0 flex-col gap-0.5 pr-3">
                                                        <div className="truncate text-body-strong max-sm:whitespace-normal">{d.name}</div>
                                                        <div className="text-caption whitespace-normal lg:hidden">{when(d)}</div>
                                                    </div>
                                                </TableCell>
                                                <TableCell className={`${cell} text-body-strong tabular-nums`}>{off(d)}</TableCell>
                                                <TableCell className={`${cell} pr-3! text-subtle-foreground max-xl:hidden`}>
                                                    <div className="truncate" title={(d.scope === 'categories' ? d.category_names : d.item_names).join(', ')}>
                                                        {d.scope === 'all' ? 'All items' : d.scope === 'categories' ? `Categories · ${d.category_names.join(', ')}` : `${d.item_names.length} ${d.item_names.length === 1 ? 'item' : 'items'} · ${d.item_names.slice(0, 2).join(', ')}`}
                                                    </div>
                                                </TableCell>
                                                <TableCell className={`${cell} pr-3! whitespace-normal text-subtle-foreground max-lg:hidden`}>{when(d)}</TableCell>
                                                <TableCell className={cell}>
                                                    <Badge tone={tone}>{label}</Badge>
                                                </TableCell>
                                                <TableCell className={`${cell} text-right`}>
                                                    <IconButton variant="ghost" size="sm" className="text-muted-foreground" aria-label={`Edit ${d.name}`} icon={<EditIcon />} onClick={() => setEditing(d)} />
                                                </TableCell>
                                            </TableRow>
                                        );
                                    })}
                                </TableBody>
                            </Table>
                        </div>
                    )}
                </div>
            </div>

            {editing && <DiscountForm key={editing === 'new' ? 'new' : editing.id} discount={editing === 'new' ? null : editing} catalog={catalog} categories={categories} onClose={() => setEditing(null)} />}
        </>
    );
}
