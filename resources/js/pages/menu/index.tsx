import { Head, router, useForm } from '@inertiajs/react';
import { CheckIcon, EditIcon, InfoIcon, MoreIcon, PlusIcon, StarIcon, TrashIcon } from '@/components/icons';
import { useEffect, useMemo, useState } from 'react';
import { MenuPhoto } from '@/components/maple/menu-photo';
import { DeleteOrArchiveDialog } from '@/components/maple/delete-or-archive-dialog';
import { EmptyState } from '@/components/maple/empty-state';
import { IconButton } from '@/components/maple/icon-button';
import { ImageUpload } from '@/components/maple/image-upload';
import { SearchBar } from '@/components/maple/search-bar';
import { BundleList } from '@/components/menu/bundle-list';
import type { CatalogItem } from '@/components/menu/bundle-list';
import { DiscountList } from '@/components/menu/discount-list';
import { PosSheet } from '@/components/pos/pos-panel';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { Combobox } from '@/components/ui/combobox';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Pagination } from '@/components/ui/pagination';
import { Switch } from '@/components/ui/switch';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Tabs } from '@/components/ui/tabs';
import { Textarea } from '@/components/ui/textarea';
import type { Bundle } from '@/lib/bundles';
import type { MenuDiscount } from '@/lib/menu-discounts';
import { formatRupiah } from '@/lib/money';
import { cn } from '@/lib/utils';
import { blankZero, orDefault } from '@/lib/numeric';

type Line = { ingredient_id: number | null; qty: number | string; unit_id: number | null };
type Choice = { id?: number; name: string; price_delta: number | string; is_active: boolean; recipe: Line[] };
type Group = { id?: number; name: string; min_select: number | string; max_select: number | string; choices: Choice[] };
type Item = {
    id: number;
    archived: boolean;
    referenced: boolean;
    menu_category_id: number;
    category: string;
    name: string;
    description: string | null;
    price: number;
    photo_url: string | null;
    is_available: boolean;
    show_in_qr: boolean;
    allow_notes: boolean;
    rating: { avg: number; count: number } | null;
    comments: { stars: number; comment: string; date: string }[];
    cost: number;
    margin: number | null;
    updated_at: string;
    recipe: Line[];
    option_groups: Group[];
};
type Breakdown = { recipe: number; shared: { name: string; amount: number; cycles: number }[]; hpp: number; hpp_pct: number | null; overhead: number | null; full: number | null; net: number | null };
type Category = { id: number; name: string };
type Ingredient = { id: number; name: string; base_unit_id: number; unit: string; stock_qty: number; low_stock: boolean; shared: boolean; recipe_cost: number };
type UnitRow = { id: number; symbol: string; type: string; factor: number };
type Catalog = { ingredients: Ingredient[]; units: UnitRow[] };

const num = (n: number) => n.toLocaleString('en-US', { maximumFractionDigits: 3 });
const tone = ['primary', 'info', 'warning', 'success'] as const;
const PAGE_SIZE = 8;
const ZONE = 'Asia/Jakarta';

/** Stock as the kitchen says it: grams and millilitres switch to kg and L from 1000. */
function stockText(qty: number, unit: string) {
    if (qty >= 1000 && unit === 'g') return `${num(qty / 1000)} kg`;
    if (qty >= 1000 && unit === 'ml') return `${num(qty / 1000)} L`;
    return `${num(qty)} ${unit}`;
}

/** "Today, 09:12", "Yesterday, 18:40" or "8 Dec 2026", by the outlet's day. */
function updatedLabel(iso: string, now: string) {
    const day = (d: Date) => d.toLocaleDateString('en-CA', { timeZone: ZONE });
    const at = new Date(iso);
    const time = at.toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit', timeZone: ZONE });
    const today = new Date(now);
    if (day(at) === day(today)) return `Today, ${time}`;
    if (day(at) === day(new Date(today.getTime() - 86_400_000))) return `Yesterday, ${time}`;
    return at.toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric', timeZone: ZONE });
}

const cell = 'px-0! first:pl-4! last:pr-4!';

type Props = { now: string; categories: Category[]; ingredients: Ingredient[]; units: UnitRow[]; catalog: CatalogItem[]; breakdowns: Record<number, Breakdown> | null; overhead_per_portion: number | null };

/** Items, Bundles and Discounts; a user with only one of them gets that list and no switch. */
export default function MenuPage({ items, bundles, discounts, catalog, ...props }: Props & { items: Item[] | null; bundles: Bundle[] | null; discounts: MenuDiscount[] | null }) {
    const [view, setView] = useState(() => new URLSearchParams(window.location.search).get('view') ?? 'items'); // ?view=bundles: the link of an Insights card
    const tabs = [
        items && { value: 'items', label: `Items ${items.filter((i) => !i.archived).length}` },
        bundles && { value: 'bundles', label: `Bundles ${bundles.length}` },
        discounts && { value: 'discounts', label: `Discounts ${discounts.length}` },
    ].filter((t) => !!t);
    const views = tabs.length > 1 && <Tabs label="Menu List" value={view} onValueChange={setView} items={tabs} />;
    if (discounts && (view === 'discounts' || (!items && !bundles))) return <DiscountList now={props.now} discounts={discounts} catalog={catalog} categories={props.categories} views={views} />;
    if (bundles && (view === 'bundles' || !items)) return <BundleList now={props.now} bundles={bundles} catalog={catalog} categories={props.categories} views={views} overhead={props.overhead_per_portion} />;

    return items && <Items {...props} items={items} views={views} />;
}

function Items({ now, items, categories, ingredients, units, breakdowns, views }: Omit<Props, 'catalog'> & { items: Item[]; views: React.ReactNode }) {
    const [tab, setTab] = useState('all');
    const [status, setStatus] = useState('all');
    const [query, setQuery] = useState('');
    const [page, setPage] = useState(1);
    const [editing, setEditing] = useState<Item | 'new' | null>(null);
    const [deleting, setDeleting] = useState<Item | null>(null);

    const live = items.filter((i) => !i.archived);
    const count = (id?: number) => live.filter((i) => id === undefined || i.menu_category_id === id).length;
    const shown = items.filter(
        (i) =>
            i.archived === (status === 'archived') &&
            (tab === 'all' || String(i.menu_category_id) === tab) &&
            (status === 'all' || status === 'archived' || i.is_available === (status === 'available')) &&
            i.name.toLowerCase().includes(query.toLowerCase()),
    );
    const pageCount = Math.max(1, Math.ceil(shown.length / PAGE_SIZE));
    const current = Math.min(page, pageCount);
    const rows = shown.slice((current - 1) * PAGE_SIZE, current * PAGE_SIZE);
    const unavailable = live.filter((i) => !i.is_available).length;
    const archivedCount = items.length - live.length;
    useEffect(() => setPage(1), [tab, status, query]);

    // The list switch saves like the panel does: the same endpoint with the item's own fields; recipe and options are left out, so they stay as they are.
    const toggle = (i: Item, is_available: boolean) =>
        router.put(
            `/menu/${i.id}`,
            { menu_category_id: i.menu_category_id, name: i.name, description: i.description ?? '', price: i.price, is_available, show_in_qr: i.show_in_qr, allow_notes: i.allow_notes },
            { preserveScroll: true },
        );

    return (
        <>
            <Head title="Menu List" />
            <div className="pos-touch flex flex-1 flex-col gap-5 px-4 pb-4 md:px-0 md:pb-px">
                <div className="flex items-center gap-3">
                    <div className="flex min-w-0 flex-1 flex-col gap-1">
                        <h1 className="text-h1 text-foreground">Menu List</h1>
                        <p className="text-body text-muted-foreground">
                            {live.length} items in {categories.length} categories · {unavailable} sold out today
                        </p>
                    </div>
                    <Button onClick={() => setEditing('new')}>
                        <PlusIcon /> Add item
                    </Button>
                </div>
                <div className="flex flex-1 flex-col gap-4 rounded-xl bg-card p-5 shadow-e1">
                    <div className="flex flex-wrap items-center gap-3">
                        {views}
                        <Tabs
                            className="max-w-full overflow-x-auto rounded-full [scrollbar-width:none]"
                            label="Category"
                            value={tab}
                            onValueChange={setTab}
                            items={[{ value: 'all', label: `All ${count()}` }, ...categories.map((c) => ({ value: String(c.id), label: `${c.name} ${count(c.id)}` }))]}
                        />
                        <div className="ml-auto flex items-center gap-3 max-sm:w-full">
                            <SearchBar value={query} onValueChange={setQuery} placeholder="Search menu items..." className="w-[260px] max-sm:w-auto max-sm:min-w-0 max-sm:flex-1" />
                            <Select value={status} onValueChange={setStatus}>
                                <SelectTrigger className="w-auto" aria-label="Filter by status">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="all">All status</SelectItem>
                                    <SelectItem value="available">Available</SelectItem>
                                    <SelectItem value="unavailable">Unavailable</SelectItem>
                                    {archivedCount > 0 && <SelectItem value="archived">Archived</SelectItem>}
                                </SelectContent>
                            </Select>
                        </div>
                    </div>

                    {shown.length === 0 ? (
                        <EmptyState
                            kind={items.length ? 'no-results' : 'no-data'}
                            title={items.length ? 'No items match' : 'No menu items yet'}
                            description={items.length ? 'Try another search or filter.' : 'Add the dishes and drinks you sell.'}
                        />
                    ) : (
                        <div className="overflow-hidden rounded-md border border-border">
                            <Table className="table-fixed border-separate border-spacing-0">
                                <colgroup>
                                    {[376, 130, 120, 180, 150, 100].map((w) => (
                                        <col key={w} style={{ width: w }} />
                                    ))}
                                    <col />
                                </colgroup>
                                <TableHeader>
                                    <TableRow>
                                        {['Item', 'Category', 'Price', 'Availability', 'Updated'].map((h) => (
                                            <TableHead key={h} className={cell}>
                                                {h}
                                            </TableHead>
                                        ))}
                                        <TableHead className={cell}>
                                            <span className="sr-only">Actions</span>
                                        </TableHead>
                                        <TableHead className={cell} aria-hidden />
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {rows.map((i) => (
                                        <TableRow key={i.id} onOpen={i.archived ? undefined : () => setEditing(i)} className="h-[72px] border-t-0 hover:bg-secondary [&>td]:border-b [&>td]:border-border">
                                            <TableCell className={cell}>
                                                <div className="flex items-center gap-3 pr-3">
                                                    <MenuPhoto src={i.photo_url} category={i.category} className={`size-12 rounded-md ${i.is_available ? '' : 'opacity-50'}`} />
                                                    <div className="min-w-0">
                                                        <div className="truncate text-body-strong">{i.name}</div>
                                                        <div className="truncate text-caption text-muted-foreground">{i.description}</div>
                                                        {i.rating && <div className="flex items-center gap-1 text-caption text-subtle-foreground"><StarIcon size={11} filled className="text-warning-400" /> {i.rating.avg.toFixed(1)} ({i.rating.count})</div>}
                                                    </div>
                                                </div>
                                            </TableCell>
                                            <TableCell className={cell}>
                                                <Badge tone={tone[categories.findIndex((c) => c.id === i.menu_category_id) % tone.length]}>{i.category}</Badge>
                                            </TableCell>
                                            <TableCell className={`${cell} text-body-strong tabular-nums`}>{formatRupiah(i.price)}</TableCell>
                                            <TableCell className={cell}>
                                                <div className="flex items-center gap-3">
                                                    <Switch size="sm" className="mr-[11px]" aria-label={`${i.name} available`} checked={i.is_available} onCheckedChange={(v) => toggle(i, v)} />
                                                    {i.is_available ? <span className="text-body-sm text-success">Available</span> : <Badge tone="danger">Sold out</Badge>}
                                                </div>
                                            </TableCell>
                                            <TableCell className={`${cell} text-body-sm text-muted-foreground`}>{updatedLabel(i.updated_at, now)}</TableCell>
                                            <TableCell className={cell}>
                                                <div className="flex items-center">
                                                    {i.archived ? (
                                                        <Button variant="outline" size="sm" onClick={() => router.post(`/menu/${i.id}/restore`, {}, { preserveScroll: true })}>
                                                            Restore
                                                        </Button>
                                                    ) : (
                                                        <>
                                                            <IconButton variant="ghost" aria-label={`Edit ${i.name}`} icon={<EditIcon />} onClick={() => setEditing(i)} />
                                                            <DropdownMenu>
                                                                <DropdownMenuTrigger asChild>
                                                                    <IconButton variant="ghost" aria-label={`More actions for ${i.name}`} icon={<MoreIcon />} />
                                                                </DropdownMenuTrigger>
                                                                <DropdownMenuContent align="end">
                                                                    <DropdownMenuItem variant="destructive" onSelect={() => setDeleting(i)}>
                                                                        <TrashIcon /> Delete item
                                                                    </DropdownMenuItem>
                                                                </DropdownMenuContent>
                                                            </DropdownMenu>
                                                        </>
                                                    )}
                                                </div>
                                            </TableCell>
                                            <TableCell className={cell} aria-hidden />
                                        </TableRow>
                                    ))}
                                </TableBody>
                            </Table>
                        </div>
                    )}
                    <div className="flex items-center gap-1.5">
                        <p className="flex-1 text-caption text-muted-foreground">
                            Showing {rows.length} of {shown.length} items
                        </p>
                        {pageCount > 1 && <Pagination page={current} pageCount={pageCount} onPageChange={setPage} />}
                    </div>
                </div>
            </div>

            {deleting && <DeleteOrArchiveDialog name={deleting.name} kind="menu item" referenced={deleting.referenced} url={`/menu/${deleting.id}`} onClose={() => setDeleting(null)} />}
            {editing && (
                <ItemSheet
                    key={editing === 'new' ? 'new' : editing.id}
                    item={editing === 'new' ? null : editing}
                    categories={categories}
                    catalog={{ ingredients, units }}
                    breakdown={editing === 'new' ? null : breakdowns?.[editing.id] ?? null}
                    onClose={() => setEditing(null)}
                />
            )}
        </>
    );
}

function ItemSheet({ item, categories, catalog, breakdown, onClose }: { item: Item | null; categories: Category[]; catalog: Catalog; breakdown: Breakdown | null; onClose: () => void }) {
    const [tab, setTab] = useState('details');
    const form = useForm({
        menu_category_id: item?.menu_category_id ?? ('' as number | string),
        name: item?.name ?? '',
        description: item?.description ?? '',
        price: item?.price ?? ('' as number | string),
        is_available: item?.is_available ?? true,
        show_in_qr: item?.show_in_qr ?? true,
        allow_notes: item?.allow_notes ?? true,
        photo: null as File | null,
        remove_photo: false,
        recipe: item?.recipe ?? ([] as Line[]),
        // Min 0 / Max 1 / price 0 are the defaults: shown empty with a placeholder, restored on submit.
        option_groups: (item?.option_groups ?? ([] as Group[])).map((g): Group => ({
            ...g,
            min_select: blankZero(g.min_select),
            max_select: blankZero(g.max_select),
            choices: g.choices.map((c) => ({ ...c, price_delta: blankZero(c.price_delta) })),
        })),
    });
    const err = form.errors as Record<string, string>;
    const preview = useMemo(() => (form.data.photo ? URL.createObjectURL(form.data.photo) : form.data.remove_photo ? undefined : item?.photo_url ?? undefined), [form.data.photo, form.data.remove_photo, item]);
    const category = categories.find((c) => c.id === form.data.menu_category_id);
    const cost = Math.round(form.data.recipe.reduce((sum, l) => sum + lineCost(l, catalog), 0));
    const price = Number(form.data.price) || 0;
    const hasErrors = (prefix: string) => Object.keys(err).some((k) => k === prefix || k.startsWith(`${prefix}.`));

    const setGroup = (g: number, patch: Partial<Group>) => form.setData('option_groups', form.data.option_groups.map((x, k) => (k === g ? { ...x, ...patch } : x)));
    const setChoice = (g: number, c: number, patch: Partial<Choice>) =>
        setGroup(g, { choices: form.data.option_groups[g].choices.map((x, k) => (k === c ? { ...x, ...patch } : x)) });

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        const options = { preserveScroll: true, onSuccess: onClose, onError: (e: Record<string, string>) => setTab(tabOf(e)) };
        // A file needs multipart, and PHP only reads multipart on POST; the _method field turns it into the PUT route.
        // An empty list is sent as '' because multipart drops empty arrays; the server reads '' as "cleared", a missing key as "unchanged".
        form.transform((d) => ({
            ...d,
            ...(item && { _method: 'put' }),
            recipe: d.recipe.length ? d.recipe : '',
            option_groups: d.option_groups.length
                ? d.option_groups.map((g) => ({
                      ...g,
                      min_select: orDefault(g.min_select, 0),
                      max_select: orDefault(g.max_select, 1),
                      choices: g.choices.map((c) => ({ ...c, price_delta: orDefault(c.price_delta, 0), recipe: c.recipe.length ? c.recipe : '' })),
                  }))
                : '',
        }));
        form.post(item ? `/menu/${item.id}` : '/menu', { ...options, forceFormData: !!form.data.photo });
    };

    return (
        <PosSheet open onOpenChange={(o) => !o && onClose()} width={520} title={item ? 'Edit item' : 'Add item'} subtitle={item ? [item.name, category?.name, tab === 'recipe' && formatRupiah(price)].filter(Boolean).join(' · ') : 'New menu item'}>
                <form className="flex flex-1 flex-col gap-5" onSubmit={submit}>
                    <Tabs
                        className="gap-5"
                        variant="underline"
                        label="Item sections"
                        value={tab}
                        onValueChange={setTab}
                        items={[
                            {
                                value: 'details',
                                label: 'Details',
                                content: (
                                    <div className="flex flex-col gap-3.5">
                                        <span className="text-body-strong">Photo</span>
                                        <ImageUpload
                                            zoneClassName="h-40"
                                            value={preview}
                                            error={err.photo}
                                            onFile={(f) => form.setData((d) => ({ ...d, photo: f, remove_photo: false }))}
                                            onRemove={() => form.setData((d) => ({ ...d, photo: null, remove_photo: true }))}
                                        />
                                        <Input label="Name" placeholder="e.g. Chicken Biryani" value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} error={form.errors.name} />
                                        <div className="grid grid-cols-2 gap-3">
                                            <div className="flex flex-col gap-1.5">
                                                <span className="text-body-strong">Category</span>
                                                <Select value={String(form.data.menu_category_id)} onValueChange={(v) => form.setData('menu_category_id', Number(v))}>
                                                    <SelectTrigger aria-label="Category">
                                                        <SelectValue placeholder="Choose category" />
                                                    </SelectTrigger>
                                                    <SelectContent>
                                                        {categories.map((c) => (
                                                            <SelectItem key={c.id} value={String(c.id)}>
                                                                {c.name}
                                                            </SelectItem>
                                                        ))}
                                                    </SelectContent>
                                                </Select>
                                                {form.errors.menu_category_id && <span className="text-caption text-destructive">{form.errors.menu_category_id}</span>}
                                            </div>
                                            <Input
                                                label="Price"
                                                inputMode="numeric"
                                                placeholder="Rp 0"
                                                value={price ? formatRupiah(price) : ''}
                                                onChange={(e) => form.setData('price', e.target.value.replace(/\D/g, ''))}
                                                error={form.errors.price}
                                            />
                                        </div>
                                        <Textarea label="Description" className="h-[88px] min-h-0 resize-none" placeholder="Short line shown under the name" value={form.data.description} onChange={(e) => form.setData('description', e.target.value)} error={form.errors.description} />
                                        <div className="flex flex-col gap-1 rounded-lg border border-border px-4 py-1">
                                            {(
                                                [
                                                    ['is_available', 'Available', 'Guests and the cashier can order it'],
                                                    ['show_in_qr', 'Show in QR menu', 'Visible on the table QR menu'],
                                                    ['allow_notes', 'Allow kitchen notes', 'Guests can add a note like "no onion"'],
                                                ] as const
                                            ).map(([key, title, help]) => (
                                                <div key={key} className="flex items-center gap-3 border-t border-border py-3 first:border-t-0">
                                                    <div className="flex-1">
                                                        <div className="text-body-strong">{title}</div>
                                                        <div className="text-caption text-muted-foreground">{help}</div>
                                                    </div>
                                                    <Switch className="mr-[11px]" aria-label={title} checked={form.data[key]} onCheckedChange={(v) => form.setData(key, v)} />
                                                </div>
                                            ))}
                                        </div>
                                    </div>
                                ),
                            },
                            {
                                value: 'recipe',
                                label: <TabLabel text="Recipe" bad={hasErrors('recipe')} />,
                                content: (
                                    <div className="flex flex-col gap-3">
                                        <p className="flex items-start gap-2.5 rounded-md bg-info-soft p-3 text-body-sm text-info">
                                            <InfoIcon className="size-4 shrink-0" />
                                            Ingredients used for one portion. Each sale deducts them from stock; Stock Opname compares this with the physical count.
                                        </p>
                                        <LineRows lines={form.data.recipe} onChange={(l) => form.setData('recipe', l)} catalog={catalog} errors={err} prefix="recipe" showCost />
                                        <div className="grid grid-cols-3 gap-3 rounded-lg bg-secondary p-4">
                                            <Summary label="Cost per portion" value={formatRupiah(cost)} />
                                            <Summary label="Selling price" value={formatRupiah(price)} />
                                            <Summary
                                                label="Margin"
                                                value={form.data.recipe.length && price > 0 ? `${Math.round(((price - cost) / price) * 100)}%` : '—'}
                                                className="text-success"
                                            />
                                        </div>
                                        {breakdown && <CostSection b={breakdown} />}
                                    </div>
                                ),
                            },
                            {
                                value: 'options',
                                label: <TabLabel text="Options" bad={hasErrors('option_groups')} />,
                                content: (
                                    <div className="flex flex-col gap-4">
                                        <p className="rounded-md bg-info-soft p-3 text-body-sm text-info">
                                            Choices guests pick for this item, like temperature or extras. A choice can change the price and add or remove recipe ingredients (use a negative quantity to remove).
                                        </p>
                                        {form.data.option_groups.map((g, gi) => (
                                            <div key={g.id ?? `new-${gi}`} className="flex flex-col gap-3 rounded-xl border border-border p-3">
                                                <div className="grid grid-cols-[1fr_5rem_5rem_auto] items-end gap-2">
                                                    <Input label="Group name" placeholder="e.g. Extras" value={g.name} onChange={(e) => setGroup(gi, { name: e.target.value })} error={err[`option_groups.${gi}.name`]} />
                                                    <Input label="Min" type="number" min={0} placeholder="0" value={g.min_select} onChange={(e) => setGroup(gi, { min_select: e.target.value })} error={err[`option_groups.${gi}.min_select`]} />
                                                    <Input label="Max" type="number" min={1} placeholder="1" value={g.max_select} onChange={(e) => setGroup(gi, { max_select: e.target.value })} error={err[`option_groups.${gi}.max_select`]} />
                                                    <Button type="button" variant="ghost" size="icon" aria-label="Remove group" onClick={() => form.setData('option_groups', form.data.option_groups.filter((_, k) => k !== gi))}>
                                                        <TrashIcon />
                                                    </Button>
                                                </div>
                                                <div className="flex items-center gap-2 text-caption text-muted-foreground">
                                                    <Badge tone={Number(g.min_select) >= 1 ? 'primary' : 'neutral'}>{Number(g.min_select) >= 1 ? 'Required' : 'Optional'}</Badge>
                                                    Guests pick {orDefault(g.min_select, 0)}–{orDefault(g.max_select, 1)} of {g.choices.length}
                                                </div>
                                                {err[`option_groups.${gi}.choices`] && <span className="text-caption text-destructive">{err[`option_groups.${gi}.choices`]}</span>}
                                                {g.choices.map((c, ci) => (
                                                    <div key={c.id ?? `new-${ci}`} className="flex flex-col gap-2 rounded-lg bg-secondary/60 p-3">
                                                        <div className="grid grid-cols-[1fr_7rem_auto] items-end gap-2">
                                                            <Input aria-label="Choice name" placeholder="Choice, e.g. Extra cheese" value={c.name} onChange={(e) => setChoice(gi, ci, { name: e.target.value })} error={err[`option_groups.${gi}.choices.${ci}.name`]} />
                                                            <Input aria-label="Price change" type="number" step={500} placeholder="Rp 0" value={c.price_delta} onChange={(e) => setChoice(gi, ci, { price_delta: e.target.value })} error={err[`option_groups.${gi}.choices.${ci}.price_delta`]} />
                                                            <Button type="button" variant="ghost" size="icon" aria-label="Remove choice" onClick={() => setGroup(gi, { choices: g.choices.filter((_, k) => k !== ci) })}>
                                                                <TrashIcon />
                                                            </Button>
                                                        </div>
                                                        <LineRows
                                                            lines={c.recipe}
                                                            onChange={(l) => setChoice(gi, ci, { recipe: l })}
                                                            catalog={catalog}
                                                            errors={err}
                                                            prefix={`option_groups.${gi}.choices.${ci}.recipe`}
                                                            addLabel="Adjust ingredient"
                                                            allowNegative
                                                            showCost
                                                        />
                                                        <OptionCost recipe={c.recipe} delta={Number(c.price_delta) || 0} catalog={catalog} />
                                                    </div>
                                                ))}
                                                <Button
                                                    type="button"
                                                    variant="outline"
                                                    size="sm"
                                                    className="self-start"
                                                    onClick={() => setGroup(gi, { choices: [...g.choices, { name: '', price_delta: '', is_active: true, recipe: [] }] })}
                                                >
                                                    <PlusIcon /> Add choice
                                                </Button>
                                            </div>
                                        ))}
                                        <Button
                                            type="button"
                                            variant="outline"
                                            size="sm"
                                            className="self-start"
                                            onClick={() =>
                                                form.setData('option_groups', [
                                                    ...form.data.option_groups,
                                                    { name: '', min_select: '', max_select: '', choices: [{ name: '', price_delta: '', is_active: true, recipe: [] }] },
                                                ])
                                            }
                                        >
                                            <PlusIcon /> Add option group
                                        </Button>
                                    </div>
                                ),
                            },
                            ...(item?.rating ? [{
                                value: 'ratings',
                                label: `Ratings ${item.rating.count}`,
                                content: (
                                    <div className="flex flex-col gap-3">
                                        <p className="flex items-center gap-1.5 text-body-strong"><StarIcon size={16} filled className="text-warning-400" /> {item.rating.avg.toFixed(1)} from {item.rating.count} {item.rating.count === 1 ? 'rating' : 'ratings'}</p>
                                        {item.comments.length === 0 && <p className="text-body text-muted-foreground">No comments yet.</p>}
                                        {/* Guest text: always plain text, never markup. */}
                                        {item.comments.map((c, k) => (
                                            <div key={k} className="flex flex-col gap-0.5 border-t border-border pt-3 first:border-t-0 first:pt-0">
                                                <p className="text-caption text-muted-foreground">{'★'.repeat(c.stars)} · {c.date}</p>
                                                <p className="text-body [overflow-wrap:anywhere] whitespace-pre-wrap">{c.comment}</p>
                                            </div>
                                        ))}
                                    </div>
                                ),
                            }] : []),
                        ]}
                    />
                    <div className="mt-auto flex items-center justify-end gap-2.5">
                        <Button type="button" variant="secondary" onClick={onClose}>
                            Cancel
                        </Button>
                        <Button type="submit" loading={form.processing}>
                            <CheckIcon /> {item ? 'Save changes' : 'Add item'}
                        </Button>
                    </div>
                </form>
        </PosSheet>
    );
}

/** The tab holding the first server error, so a failed save is never silent. */
function tabOf(errors: Record<string, string>) {
    const first = Object.keys(errors)[0] ?? '';
    return first.startsWith('option_groups') ? 'options' : first.startsWith('recipe') ? 'recipe' : 'details';
}

function TabLabel({ text, bad }: { text: string; bad: boolean }) {
    return (
        <>
            {text}
            {bad && <span className="size-2 rounded-full bg-destructive" role="img" aria-label="has errors" />}
        </>
    );
}

/** Owner only (the prop is absent otherwise): recipe + shared ingredients = HPP, then overhead per portion and net profit. */
function CostSection({ b }: { b: Breakdown }) {
    const row = (label: string, value: string, strong = false, className = '') => (
        <div key={label} className={`flex items-center justify-between gap-3 py-1.5 ${strong ? 'text-body-strong' : 'text-body-sm'} ${className}`}>
            <span>{label}</span>
            <span className="tabular-nums">{value}</span>
        </div>
    );
    return (
        <section aria-label="Cost" className="flex flex-col divide-y divide-border rounded-lg border border-border px-4 py-2">
            <h3 className="py-1.5 text-body-strong">Cost</h3>
            {row('Recipe ingredients', formatRupiah(b.recipe))}
            {b.shared.map((s) => row(`${s.name} (${s.cycles > 0 ? `from ${s.cycles} ${s.cycles === 1 ? 'cycle' : 'cycles'}` : 'not enough data'})`, formatRupiah(s.amount)))}
            {row(`HPP${b.hpp_pct !== null ? ` (${b.hpp_pct}% of price)` : ''}`, formatRupiah(b.hpp), true)}
            {row('Overhead per portion', b.overhead === null ? '—' : formatRupiah(b.overhead))}
            {row('Full cost', b.full === null ? '—' : formatRupiah(b.full), true)}
            {row('Net profit per portion', b.net === null ? '—' : formatRupiah(b.net), true, b.net !== null && b.net < 0 ? 'text-destructive' : '')}
        </section>
    );
}

function Summary({ label, value, className }: { label: string; value: string; className?: string }) {
    return (
        <div className="flex flex-col gap-0.5">
            <div className="text-caption text-muted-foreground">{label}</div>
            <div className={`text-h4 tabular-nums ${className ?? ''}`}>{value}</div>
        </div>
    );
}

function lineCost(l: Line, { ingredients, units }: Catalog) {
    const ing = ingredients.find((i) => i.id === l.ingredient_id);
    const unit = units.find((u) => u.id === l.unit_id);
    return ing && unit ? Number(l.qty || 0) * unit.factor * ing.recipe_cost : 0;
}

/** What a choice adds to the ingredient cost, against what the guest pays for it. Nothing when the choice changes no ingredient. */
function OptionCost({ recipe, delta, catalog }: { recipe: Line[] | ''; delta: number; catalog: Catalog }) {
    const lines = recipe || [];
    if (!lines.some((l) => l.ingredient_id)) return null;
    const extra = Math.round(lines.reduce((n, l) => n + lineCost(l, catalog), 0));
    const money = (n: number) => (n < 0 ? `−${formatRupiah(-n)}` : formatRupiah(n));
    const [note, tone] = extra < 0 ? ['saves on ingredients', 'text-muted-foreground']
        : delta > 0 ? [`margin ${Math.round(((delta - extra) / delta) * 100)}%`, delta - extra < 0 ? 'text-destructive' : 'text-success']
        : extra > 0 ? ['free, you pay it', 'text-destructive'] : ['no cost', 'text-muted-foreground'];
    return <p data-option-cost className={cn('text-caption', tone)}>Extra cost {money(extra)} · {note}</p>;
}

/** Rows of ingredient + qty + unit (+ cost), used by the recipe and by each option choice. */
function LineRows({
    lines,
    onChange,
    catalog,
    errors,
    prefix,
    showCost,
    allowNegative,
    addLabel = 'Add ingredient',
}: {
    lines: Line[];
    onChange: (lines: Line[]) => void;
    catalog: Catalog;
    errors: Record<string, string>;
    prefix: string;
    showCost?: boolean;
    allowNegative?: boolean;
    addLabel?: string;
}) {
    const set = (n: number, patch: Partial<Line>) => onChange(lines.map((l, k) => (k === n ? { ...l, ...patch } : l)));
    return (
        <div className="flex flex-col gap-3">
            {lines.length > 0 && (
                <div className="flex items-center gap-2.5 text-overline text-muted-foreground">
                    <span className="flex-1">Ingredient</span>
                    <span className="w-16">Qty</span>
                    <span className="w-[76px]">Unit</span>
                    {showCost && <span className="w-[72px] text-right">Cost</span>}
                    <span className="w-6" />
                </div>
            )}
            <div className="flex flex-col">
            {lines.map((l, n) => {
                const ing = catalog.ingredients.find((i) => i.id === l.ingredient_id);
                const unitsOfType = catalog.units.filter((u) => u.type === catalog.units.find((b) => b.id === ing?.base_unit_id)?.type);
                const e = (f: string) => errors[`${prefix}.${n}.${f}`];
                return (
                    <div key={n} className="border-b border-border py-2.5">
                        <div className="flex items-center gap-2.5">
                            <div className="min-w-0 flex-1">
                                {ing ? (
                                    <>
                                        <div className="truncate text-body-strong">{ing.name}</div>
                                        <div className={`flex items-center gap-1.5 text-caption ${ing.low_stock ? 'text-warning' : 'text-muted-foreground'}`}>
                                            {ing.low_stock && <span className="size-1.5 rounded-full bg-warning-400" />}
                                            {ing.low_stock ? 'Low stock' : 'In stock'} · {stockText(ing.stock_qty, ing.unit)}
                                        </div>
                                    </>
                                ) : (
                                    <Combobox
                                        aria-label="Ingredient"
                                        className="rounded-sm h-8"
                                        placeholder="Pick ingredient"
                                        searchPlaceholder="Search ingredients"
                                        emptyText="No ingredient found"
                                        value=""
                                        options={catalog.ingredients.map((i) => ({ value: String(i.id), label: i.shared ? `${i.name} · Shared` : i.name }))}
                                        onValueChange={(v) => {
                                            const next = catalog.ingredients.find((i) => i.id === Number(v))!;
                                            set(n, { ingredient_id: next.id, unit_id: next.base_unit_id });
                                        }}
                                    />
                                )}
                                {e('ingredient_id') && <span className="text-caption text-destructive">{e('ingredient_id')}</span>}
                                {e('qty') && <span className="block text-caption text-destructive">{e('qty')}</span>}
                                {e('unit_id') && <span className="block text-caption text-destructive">{e('unit_id')}</span>}
                            </div>
                            <Input aria-label="Quantity" className="h-8 w-16 rounded-sm px-2.5" type="number" step="any" min={allowNegative ? undefined : 0} value={l.qty} onChange={(ev) => set(n, { qty: ev.target.value })} error={!!e('qty')} />
                            <Select value={l.unit_id ? String(l.unit_id) : ''} onValueChange={(v) => set(n, { unit_id: Number(v) })}>
                                <SelectTrigger aria-label="Unit" className="w-[76px] rounded-sm pr-2 pl-2.5 data-[size=default]:h-8">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    {unitsOfType.map((u) => (
                                        <SelectItem key={u.id} value={String(u.id)}>
                                            {u.symbol}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            {showCost && <div className="w-[72px] text-right text-body text-subtle-foreground tabular-nums">{formatRupiah(lineCost(l, catalog))}</div>}
                            <IconButton variant="ghost" size="sm" className="text-muted-foreground" aria-label="Remove ingredient" icon={<TrashIcon />} onClick={() => onChange(lines.filter((_, k) => k !== n))} />
                        </div>
                        {ing?.shared && (
                            <p className="mt-1 text-caption text-muted-foreground">
                                Only what this dish uses up, e.g. for sautéing. Oil reused in the fryer is counted when you tap Replace.
                            </p>
                        )}
                    </div>
                );
            })}
            </div>
            {errors[prefix] && <span className="text-caption text-destructive">{errors[prefix]}</span>}
            <Button type="button" variant="outline" size="sm" className="self-start" onClick={() => onChange([...lines, { ingredient_id: null, qty: '', unit_id: null }])}>
                <PlusIcon /> {addLabel}
            </Button>
        </div>
    );
}
