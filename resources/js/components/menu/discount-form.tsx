import { router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { CheckIcon, TrashIcon } from '@/components/icons';
import type { CatalogItem } from '@/components/menu/bundle-list';
import { ScheduleFields } from '@/components/menu/schedule-fields';
import { PosSheet } from '@/components/pos/pos-panel';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { SearchBar } from '@/components/maple/search-bar';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { SegmentedToggle } from '@/components/ui/segmented-toggle';
import { Switch } from '@/components/ui/switch';
import { formatRupiah } from '@/lib/money';
import type { MenuDiscount } from '@/lib/menu-discounts';

const digits = (s: string) => s.replace(/\D/g, '');

/** Side panel to add or edit a menu discount: its value, the items it applies to and when. */
export function DiscountForm({ discount, catalog, categories, onClose }: { discount: MenuDiscount | null; catalog: CatalogItem[]; categories: { id: number; name: string }[]; onClose: () => void }) {
    const form = useForm({
        name: discount?.name ?? '',
        type: discount?.type ?? ('percent' as 'percent' | 'amount'),
        value: discount?.value ?? ('' as number | string),
        scope: discount?.scope ?? ('items' as MenuDiscount['scope']),
        category_ids: discount?.category_ids ?? ([] as number[]),
        menu_item_ids: discount?.menu_item_ids ?? ([] as number[]),
        days: discount?.days ?? [1, 2, 3, 4, 5, 6, 7],
        all_day: !discount?.starts_at,
        starts_at: discount?.starts_at?.slice(0, 5) ?? '',
        ends_at: discount?.ends_at?.slice(0, 5) ?? '',
        starts_on: discount?.starts_on ?? '',
        ends_on: discount?.ends_on ?? '',
        is_active: discount?.is_active ?? true,
    });
    const { data, setData } = form;
    const err = form.errors as Record<string, string>;
    const [category, setCategory] = useState('all');
    const [query, setQuery] = useState('');
    const [busy, setBusy] = useState(false);
    const [confirming, setConfirming] = useState(false);
    // A promo can still list an item archived later: show it so it can be unticked, and never send it (the server only accepts live items).
    const live = new Set(catalog.filter((i) => !i.archived).map((i) => i.id));
    const stale = catalog.filter((i) => i.archived && data.menu_item_ids.includes(i.id));
    const liveCount = data.menu_item_ids.filter((id) => live.has(id)).length;
    const shown = catalog.filter((i) => !i.archived && (category === 'all' || String(i.menu_category_id) === category) && i.name.toLowerCase().includes(query.trim().toLowerCase()));
    const toggle = (id: number, on: boolean) => setData('menu_item_ids', on ? [...data.menu_item_ids, id] : data.menu_item_ids.filter((x) => x !== id));
    const toggleCategory = (id: number, on: boolean) => setData('category_ids', on ? [...data.category_ids, id] : data.category_ids.filter((x) => x !== id));
    // What the promo reaches today; all items and categories also take items added later.
    const covered = data.scope === 'all' ? live.size : data.scope === 'categories' ? catalog.filter((i) => !i.archived && data.category_ids.includes(i.menu_category_id)).length : liveCount;

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        form.transform(({ all_day, ...d }) => ({ ...d, menu_item_ids: d.scope === 'items' ? d.menu_item_ids.filter((id) => live.has(id)) : [], category_ids: d.scope === 'categories' ? d.category_ids : [], starts_at: all_day ? null : d.starts_at, ends_at: all_day ? null : d.ends_at }));
        (discount ? form.put : form.post)(discount ? `/menu-discounts/${discount.id}` : '/menu-discounts', { preserveScroll: true, onSuccess: onClose });
    };

    return (
        <PosSheet open onOpenChange={(o) => !o && onClose()} width={520} title={discount ? 'Edit discount' : 'Add discount'} subtitle={discount ? `${discount.name} · Discounts` : 'A promo on chosen items, applied automatically'}>
            <form className="flex flex-1 flex-col gap-3.5" onSubmit={submit}>
                <Input label="Name" placeholder="e.g. Happy hour" maxLength={60} value={data.name} onChange={(e) => setData('name', e.target.value)} error={err.name} />
                <div className="flex items-start gap-3">
                    <div className="min-w-0 flex-1">
                        <Input label="Value" inputMode="numeric" placeholder={data.type === 'percent' ? '0' : 'Rp 0'}
                            value={data.type === 'percent' ? String(data.value) : data.value ? formatRupiah(Number(data.value)) : ''}
                            onChange={(e) => setData('value', digits(e.target.value))} error={err.value} />
                    </div>
                    <SegmentedToggle aria-label="Discount type" className="mt-[26px] max-xl:h-10" value={data.type} onValueChange={(type) => setData('type', type)}
                        options={[{ value: 'amount', label: 'Rp' }, { value: 'percent', label: '%' }]} />
                </div>

                <div className="flex flex-wrap items-center justify-between gap-2">
                    <span className="text-body-strong">Applies to</span>
                    <SegmentedToggle aria-label="Applies to" className="max-xl:h-10" value={data.scope} onValueChange={(scope) => setData('scope', scope)}
                        options={[{ value: 'all', label: 'All items' }, { value: 'categories', label: 'Categories' }, { value: 'items', label: 'Items' }]} />
                </div>
                {data.scope === 'categories' && (
                    <ul className="flex max-h-[240px] flex-col overflow-y-auto rounded-md border border-border px-3.5">
                        {categories.map((c) => (
                            <li key={c.id} className="border-t border-border first:border-t-0">
                                <label className="flex min-h-10 cursor-pointer items-center gap-2.5 py-1.5 text-body select-none">
                                    <Checkbox checked={data.category_ids.includes(c.id)} onCheckedChange={(v) => toggleCategory(c.id, v === true)} />
                                    {c.name}
                                </label>
                            </li>
                        ))}
                    </ul>
                )}
                {data.scope === 'items' && (
                    <>
                        <div className="flex flex-wrap items-center gap-2">
                            <div className="w-[170px]">
                                <Select value={category} onValueChange={setCategory}>
                                    <SelectTrigger aria-label="Category"><SelectValue /></SelectTrigger>
                                    <SelectContent><SelectItem value="all">All categories</SelectItem>{categories.map((c) => <SelectItem key={c.id} value={String(c.id)}>{c.name}</SelectItem>)}</SelectContent>
                                </Select>
                            </div>
                            <SearchBar value={query} onValueChange={setQuery} placeholder="Search items…" className="min-w-0 flex-1" />
                        </div>
                        <ul className="flex max-h-[240px] flex-col overflow-y-auto rounded-md border border-border px-3.5">
                            {shown.map((i) => (
                                <li key={i.id} className="border-t border-border first:border-t-0">
                                    <label className="flex min-h-10 cursor-pointer items-center gap-2.5 py-1.5 text-body select-none">
                                        <Checkbox checked={data.menu_item_ids.includes(i.id)} onCheckedChange={(v) => toggle(i.id, v === true)} />
                                        {i.name}
                                    </label>
                                </li>
                            ))}
                            {stale.map((i) => (
                                <li key={i.id} className="border-t border-border first:border-t-0">
                                    <label className="flex min-h-10 cursor-pointer items-center gap-2.5 py-1.5 text-body select-none">
                                        <Checkbox checked onCheckedChange={(v) => toggle(i.id, v === true)} />
                                        <span>{i.name}<span className="text-destructive"> · archived</span></span>
                                    </label>
                                </li>
                            ))}
                            {shown.length === 0 && stale.length === 0 && <li className="py-3 text-body-sm text-muted-foreground">No items match</li>}
                        </ul>
                    </>
                )}
                <span className="text-caption text-muted-foreground">{covered} {covered === 1 ? 'item' : 'items'} covered</span>
                {err.category_ids && <span role="alert" className="text-caption text-destructive">{err.category_ids}</span>}
                {err.menu_item_ids && <span role="alert" className="text-caption text-destructive">{err.menu_item_ids}</span>}

                <ScheduleFields data={data} setData={setData} err={err} />
                <Switch label="Active" checked={data.is_active} onCheckedChange={(v) => setData('is_active', v)} />

                <div className="sticky -bottom-7 z-10 -mx-7 mt-auto -mb-7 flex flex-wrap items-center gap-2.5 bg-card px-7 py-7 pt-3.5">
                    {discount && (
                        <Button type="button" variant="ghost" loading={busy}
                            onClick={() => setConfirming(true)}>
                            <TrashIcon /> Delete discount
                        </Button>
                    )}
                    <span className="flex-1" />
                    <Button type="submit" loading={form.processing}><CheckIcon /> Save</Button>
                </div>
            </form>
            {discount && confirming && (
                <Dialog open onOpenChange={(o) => !o && setConfirming(false)}>
                    <DialogContent>
                        <DialogHeader>
                            <DialogTitle>Delete {discount.name}?</DialogTitle>
                            <DialogDescription>Delete this discount? If it is on past orders it is switched off instead.</DialogDescription>
                        </DialogHeader>
                        <DialogFooter>
                            <Button type="button" variant="outline" onClick={() => setConfirming(false)}>Cancel</Button>
                            <Button type="button" variant="destructive" loading={busy}
                                onClick={() => router.delete(`/menu-discounts/${discount.id}`, { preserveScroll: true, onStart: () => setBusy(true), onFinish: () => setBusy(false), onSuccess: onClose })}>
                                Delete discount
                            </Button>
                        </DialogFooter>
                    </DialogContent>
                </Dialog>
            )}
        </PosSheet>
    );
}
