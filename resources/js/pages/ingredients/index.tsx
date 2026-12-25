import { blankZero, orDefault } from '@/lib/numeric';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { ArrowRightIcon, CheckIcon, DatabaseIcon, EditIcon, PlusIcon, TrashIcon } from '@/components/icons';
import { useEffect, useState } from 'react';
import { EmptyState } from '@/components/maple/empty-state';
import { FormattedInput } from '@/components/maple/formatted-input';
import { DeleteOrArchiveDialog } from '@/components/maple/delete-or-archive-dialog';
import { IconButton } from '@/components/maple/icon-button';
import { ParameterSelect } from '@/components/maple/parameter-select';
import { SearchBar } from '@/components/maple/search-bar';
import { SummaryCard } from '@/components/maple/summary-card';
import { PosSheet } from '@/components/pos/pos-panel';
import { Badge } from '@/components/ui/badge';
import { Checkbox } from '@/components/ui/checkbox';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Pagination } from '@/components/ui/pagination';
import { Switch } from '@/components/ui/switch';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Tabs } from '@/components/ui/tabs';
import { formatRupiah } from '@/lib/money';
import { signed } from '@/lib/opname';
import { stockText } from '@/lib/restock';

type PurchaseUnit = { id: number; name: string; contains_qty: number; last_price: number | null };
const PAGE_SIZE = 8;
type Row = {
    id: number;
    archived: boolean;
    referenced: boolean;
    used_in: string[];
    also_in_recipes: string[];
    name: string;
    category: string | null;
    base_unit_id: number;
    unit: string;
    stock_qty: number;
    min_stock: number;
    avg_cost: number;
    recipe_cost: number;
    yield_pct: number;
    low_stock: boolean;
    supplier_id: number | null;
    lead_time_days: number | null;
    effective_lead_time: number;
    buy_every_days: number;
    is_active: boolean;
    purchase_units: PurchaseUnit[];
    menu_items_count: number;
    shared_batch_qty: number | null;
    shared_menu_item_ids: number[];
};
type MenuItemRow = { id: number; name: string };
type UnitRow = { id: number; name: string; symbol: string; type: string; factor: number; is_base: boolean };
type SupplierRow = { id: number; name: string; lead_time_days: number };

const num = (n: number) => n.toLocaleString('id-ID', { maximumFractionDigits: 3 });
const cost = (n: number) => n.toLocaleString('id-ID', { maximumFractionDigits: 2 });
const days = (n: number) => `${n} ${n === 1 ? 'day' : 'days'}`;
const NONE = 'none';
const cell = 'px-0! first:pl-4! last:pr-4!';

export default function Ingredients({
    ingredients,
    units,
    suppliers,
    category_options,
    menu_items,
}: {
    ingredients: Row[];
    units: UnitRow[];
    suppliers: SupplierRow[];
    category_options: string[];
    menu_items: MenuItemRow[] | null;
}) {
    const [tab, setTab] = useState('all');
    const [query, setQuery] = useState('');
    const [category, setCategory] = useState('all');
    const [editing, setEditing] = useState<Row | 'new' | null>(null);
    const [deleting, setDeleting] = useState<Row | null>(null);
    const [page, setPage] = useState(1);
    const canOpname = usePage().props.auth.user.permissions.some((p) => p === 'stock.opname' || p === 'stock.opname_approve');

    const active = ingredients.filter((i) => i.is_active);
    const low = active.filter((i) => i.low_stock && i.stock_qty > 0);
    const out = active.filter((i) => i.stock_qty <= 0);
    const below = active.filter((i) => i.stock_qty < 0);
    const categories = [...new Set(active.map((i) => i.category).filter((c): c is string => !!c))].sort();
    const stockValue = active.reduce((sum, i) => sum + Math.max(i.stock_qty, 0) * i.avg_cost, 0);
    const shown = ingredients.filter(
        (i) =>
            (tab === 'archived' ? i.archived : tab === 'inactive' ? !i.is_active && !i.archived : i.is_active) &&
            (tab !== 'low' || (i.low_stock && i.stock_qty > 0)) &&
            (tab !== 'out' || i.stock_qty <= 0) &&
            (tab !== 'below' || i.stock_qty < 0) &&
            (category === 'all' || i.category === category) &&
            i.name.toLowerCase().includes(query.toLowerCase()),
    );

    const pageCount = Math.max(1, Math.ceil(shown.length / PAGE_SIZE));
    const current = Math.min(page, pageCount);
    const rows = shown.slice((current - 1) * PAGE_SIZE, current * PAGE_SIZE);
    useEffect(() => setPage(1), [tab, query, category]);
    const archived = ingredients.filter((i) => i.archived).length;
    const inactive = ingredients.length - active.length - archived;

    return (
        <>
            <Head title="Master Ingredients" />
            <div className="pos-touch flex flex-1 flex-col gap-5 px-4 pb-4 md:px-0 md:pb-px">
                <div className="flex items-center gap-3 max-sm:flex-wrap">
                    <div className="flex min-w-0 flex-1 flex-col gap-1 max-sm:basis-full">
                        <h1 className="text-h1 text-foreground">Master Ingredients</h1>
                        <p className="text-body text-muted-foreground">Raw materials used in recipes · stock, units, cost and suppliers</p>
                    </div>
                    {canOpname && (
                        <Button asChild variant="outline">
                            <Link href="/stock-opname">
                                <DatabaseIcon /> Stock Opname
                            </Link>
                        </Button>
                    )}
                    <Button onClick={() => setEditing('new')}>
                        <PlusIcon /> Add ingredient
                    </Button>
                </div>
                <div className="grid grid-cols-2 gap-4 xl:grid-cols-4">
                    <SummaryCard label="Ingredients" value={active.length} caption={`in ${categories.length} categories`} />
                    <SummaryCard label="Low stock" value={low.length} caption="below minimum stock" tone="warning" />
                    <SummaryCard label="Out of stock" value={out.length} caption="menus using it are sold out" tone="destructive" />
                    <SummaryCard label="Stock value" value={formatRupiah(stockValue)} caption="at average cost" />
                </div>

                <div className="flex flex-1 flex-col gap-4 rounded-xl bg-card p-5 shadow-e1">
                    <div className="flex flex-wrap items-center gap-3">
                        <Tabs
                            label="Stock status"
                            value={tab}
                            onValueChange={setTab}
                            items={[
                                { value: 'all', label: `All ${active.length}` },
                                { value: 'low', label: `Low stock ${low.length}` },
                                { value: 'out', label: `Out of stock ${out.length}` },
                                ...(below.length || tab === 'below' ? [{ value: 'below', label: `Below zero ${below.length}` }] : []),
                                ...(inactive || tab === 'inactive' ? [{ value: 'inactive', label: `Inactive ${inactive}` }] : []),
                                ...(archived || tab === 'archived' ? [{ value: 'archived', label: `Archived ${archived}` }] : []),
                            ]}
                        />
                        <div className="ml-auto flex items-center gap-3 max-sm:w-full">
                            <SearchBar value={query} onValueChange={setQuery} placeholder="Search ingredients..." className="w-60 max-sm:w-auto max-sm:min-w-0 max-sm:flex-1" />
                            <Select value={category} onValueChange={setCategory}>
                                <SelectTrigger className="w-auto" aria-label="Filter by category">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="all">All categories</SelectItem>
                                    {categories.map((c) => (
                                        <SelectItem key={c} value={c}>
                                            {c}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </div>
                    </div>

                    {shown.length === 0 ? (
                        <EmptyState
                            kind={ingredients.length ? 'no-results' : 'no-data'}
                            title={ingredients.length ? 'No ingredients match' : 'No ingredients yet'}
                            description={ingredients.length ? 'Try another search or filter.' : 'Add the raw materials your recipes use.'}
                        />
                    ) : (
                        <div className="overflow-hidden rounded-md border border-border">
                            <Table className="table-fixed border-separate border-spacing-0">
                                <colgroup>
                                    {[246, 120, 130, 110, 170, 150, 105].map((w) => (
                                        <col key={w} style={{ width: w }} />
                                    ))}
                                    <col />
                                </colgroup>
                                <TableHeader>
                                    <TableRow>
                                        {['Ingredient', 'Stock', 'Status', 'Min stock', 'Purchase unit', 'Cost / base unit', 'Lead time'].map((h) => (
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
                                    {rows.map((i) => {
                                        const pu = i.purchase_units[0];
                                        return (
                                            <TableRow
                                                key={i.id}
                                                onOpen={i.archived ? undefined : () => setEditing(i)}
                                                className={`h-14 border-t-0 hover:bg-secondary [&>td]:border-b [&>td]:border-border ${i.is_active ? '' : 'opacity-60'} ${editing !== 'new' && editing?.id === i.id ? 'bg-secondary' : ''}`}
                                            >
                                                <TableCell className={cell}>
                                                    <div className="flex flex-col">
                                                        <span className="text-body-strong">{i.name}</span>
                                                        <span className="text-caption text-muted-foreground">{i.category}</span>
                                                    </div>
                                                </TableCell>
                                                <TableCell className={`${cell} tabular-nums`}>
                                                    {i.stock_qty < 0 ? (
                                                        <div className="flex flex-col whitespace-normal pr-3 text-destructive">
                                                            <span>{signed(i.stock_qty, (n) => stockText(n, i.unit))}</span>
                                                            <span className="text-caption">Below zero, record the purchase</span>
                                                        </div>
                                                    ) : (
                                                        stockText(i.stock_qty, i.unit)
                                                    )}
                                                </TableCell>
                                                <TableCell className={cell}>
                                                    {i.stock_qty <= 0 ? (
                                                        <Badge tone="danger">Out of stock</Badge>
                                                    ) : i.low_stock ? (
                                                        <Badge tone="warning">Low stock</Badge>
                                                    ) : (
                                                        <Badge tone="success">In stock</Badge>
                                                    )}
                                                </TableCell>
                                                <TableCell className={`${cell} tabular-nums text-subtle-foreground`}>{stockText(i.min_stock, i.unit)}</TableCell>
                                                <TableCell className={cell}>{pu ? `${pu.name} · ${num(pu.contains_qty)} ${i.unit}` : '—'}</TableCell>
                                                <TableCell className={`${cell} text-body-strong tabular-nums`}>
                                                    Rp {cost(i.recipe_cost)} / {i.unit}
                                                </TableCell>
                                                <TableCell className={`${cell} text-subtle-foreground`}>{days(i.effective_lead_time)}</TableCell>
                                                <TableCell className={`${cell} text-right`}>
                                                    {i.archived ? (
                                                        <Button variant="outline" size="sm" onClick={() => router.post(`/ingredients/${i.id}/restore`, {}, { preserveScroll: true })}>
                                                            Restore
                                                        </Button>
                                                    ) : (
                                                        <IconButton variant="ghost" size="sm" className="text-muted-foreground" aria-label={`Edit ${i.name}`} icon={<EditIcon />} onClick={() => setEditing(i)} />
                                                    )}
                                                </TableCell>
                                            </TableRow>
                                        );
                                    })}
                                </TableBody>
                            </Table>
                        </div>
                    )}
                    <div className="flex items-center gap-1.5">
                        <p className="flex-1 text-caption text-muted-foreground">
                            Showing {rows.length} of {shown.length} ingredients
                        </p>
                        {pageCount > 1 && <Pagination page={current} pageCount={pageCount} onPageChange={setPage} />}
                    </div>
                </div>
            </div>

            {deleting && <DeleteOrArchiveDialog name={deleting.name} kind="ingredient" referenced={deleting.referenced} usedIn={deleting.used_in} url={`/ingredients/${deleting.id}`} onClose={() => setDeleting(null)} />}
            {editing && (
                <IngredientSheet
                    key={editing === 'new' ? 'new' : editing.id}
                    ingredient={editing === 'new' ? null : editing}
                    units={units}
                    suppliers={suppliers}
                    categoryOptions={category_options}
                    menuItems={menu_items}
                    onDelete={(row) => {
                        setEditing(null);
                        setDeleting(row);
                    }}
                    onClose={() => setEditing(null)}
                />
            )}
        </>
    );
}

function IngredientSheet({
    ingredient,
    units,
    suppliers,
    categoryOptions,
    menuItems,
    onDelete,
    onClose,
}: {
    ingredient: Row | null;
    units: UnitRow[];
    suppliers: SupplierRow[];
    categoryOptions: string[];
    menuItems: MenuItemRow[] | null;
    onDelete: (row: Row) => void;
    onClose: () => void;
}) {
    const bases = units.filter((u) => u.is_base);
    const canOpname = usePage().props.auth.user.permissions.some((p) => p === 'stock.opname' || p === 'stock.opname_approve');
    const form = useForm({
        name: ingredient?.name ?? '',
        category: ingredient?.category ?? '',
        base_unit_id: ingredient?.base_unit_id ?? bases[0]?.id,
        yield_pct: ingredient?.yield_pct ?? 100,
        min_stock: blankZero(ingredient?.min_stock) as number | string,
        supplier_id: ingredient?.supplier_id ?? (null as number | null),
        lead_time_days: ingredient?.lead_time_days ?? (null as number | null),
        buy_every_days: ingredient?.buy_every_days ?? (7 as number | string),
        is_active: ingredient?.is_active ?? true,
        // Shared by cycle (frying oil...): null batch = not shared. Only sent with costs.manage (menuItems != null).
        shared_batch_qty: (ingredient?.shared_batch_qty ?? null) as number | string | null,
        shared_menu_item_ids: ingredient?.shared_menu_item_ids ?? ([] as number[]),
        // contains_qty is stored in base units, so existing rows are shown in the base unit.
        purchase_units: (ingredient?.purchase_units ?? []).map((p) => ({
            id: p.id as number | undefined,
            name: p.name,
            contains_qty: p.contains_qty,
            unit_id: ingredient!.base_unit_id,
        })),
    });
    // Saved units read as a plain table; the pencil on a name turns that row into inputs again.
    const [open, setOpen] = useState<number[]>([]);
    const base = units.find((u) => u.id === form.data.base_unit_id);
    const sameType = units.filter((u) => u.type === base?.type);
    const supplier = suppliers.find((s) => s.id === form.data.supplier_id);
    const unit = base?.symbol ?? '';
    const setLine = (n: number, patch: Partial<(typeof form.data.purchase_units)[number]>) =>
        form.setData('purchase_units', form.data.purchase_units.map((p, k) => (k === n ? { ...p, ...patch } : p)));
    const err = form.errors as Record<string, string>;
    const saved = ingredient?.purchase_units ?? [];
    const subtitle = ingredient
        ? [ingredient.name, ingredient.category, ingredient.menu_items_count > 0 && `used in ${ingredient.menu_items_count} menu ${ingredient.menu_items_count === 1 ? 'item' : 'items'}`].filter(Boolean).join(' · ')
        : 'Raw material used in recipes';

    return (
        <PosSheet open onOpenChange={(o) => !o && onClose()} width={600} title={ingredient ? 'Edit ingredient' : 'Add ingredient'} subtitle={subtitle}>
            <form
                className="flex flex-1 flex-col gap-5"
                onSubmit={(e) => {
                    e.preventDefault();
                    const options = { preserveScroll: true, onSuccess: onClose };
                    form.transform((d) => ({
                        ...d,
                        min_stock: orDefault(d.min_stock, 0),
                        ...(menuItems ? { shared_batch_qty: d.shared_batch_qty || null } : { shared_batch_qty: undefined, shared_menu_item_ids: undefined }),
                    }));
                    if (ingredient) form.put(`/ingredients/${ingredient.id}`, options);
                    else form.post('/ingredients', options);
                }}
            >
                <div className="flex flex-col gap-4">
                    <div className="flex gap-3">
                        <div className="flex-1">
                            <Input label="Name" value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} error={form.errors.name} />
                        </div>
                        <div className="w-[180px] shrink-0">
                            <ParameterSelect id="ingredient-category" label="Category" optional value={form.data.category} options={categoryOptions} onChange={(v) => form.setData('category', v)} error={form.errors.category} />
                        </div>
                    </div>
                    <div className="flex gap-3">
                        <div className="flex flex-1 flex-col gap-1.5">
                            <span className="text-body-strong">Base unit</span>
                            <Select
                                value={String(form.data.base_unit_id)}
                                onValueChange={(v) =>
                                    form.setData((d) => ({
                                        ...d,
                                        base_unit_id: Number(v),
                                        purchase_units: d.purchase_units.map((p) => ({ ...p, unit_id: Number(v) })),
                                    }))
                                }
                            >
                                <SelectTrigger aria-label="Base unit" disabled={!!ingredient && ingredient.stock_qty !== 0}>
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    {bases.map((u) => (
                                        <SelectItem key={u.id} value={String(u.id)}>
                                            {u.symbol} ({u.name.toLowerCase()})
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            {form.errors.base_unit_id && <span className="text-caption text-destructive">{form.errors.base_unit_id}</span>}
                        </div>
                        <div className="flex-1">
                            <FormattedInput
                                label="Min stock"
                                value={form.data.min_stock}
                                format={(v) => `${num(v)} ${unit}`}
                                placeholder="0"
                                onValue={(v) => form.setData('min_stock', v)}
                                error={form.errors.min_stock}
                            />
                        </div>
                        <div className="w-[120px] shrink-0">
                            <FormattedInput label="Yield" value={form.data.yield_pct} format={(v) => `${v}%`} onValue={(v) => form.setData('yield_pct', v as unknown as number)} error={form.errors.yield_pct} />
                        </div>
                    </div>
                    <p className="text-caption text-muted-foreground">
                        Base unit: recipes, stock and costs use it. Yield: usable part after trimming, 1 kg bought gives {(10 * Number(form.data.yield_pct || 0)).toLocaleString('id-ID')} g for recipes.
                        {ingredient && ingredient.stock_qty !== 0 && ' The base unit is locked while there is stock.'}
                    </p>

                    {ingredient && (
                        <div className="flex items-center gap-3 rounded-xl border border-border px-4 py-3">
                            <div className="flex flex-1 flex-col">
                                <span className="text-caption text-muted-foreground">Current stock</span>
                                <span className="text-body-strong tabular-nums whitespace-pre">
                                    {num(ingredient.stock_qty)} {ingredient.unit}
                                    {Math.abs(ingredient.stock_qty) >= 1000 && ['g', 'ml'].includes(ingredient.unit) && `  (${stockText(ingredient.stock_qty, ingredient.unit)})`}
                                </span>
                            </div>
                            {ingredient.stock_qty <= 0 ? (
                                <Badge tone="danger">Out of stock</Badge>
                            ) : ingredient.low_stock ? (
                                <Badge tone="warning">Low stock</Badge>
                            ) : (
                                <Badge tone="success">In stock</Badge>
                            )}
                            {canOpname ? (
                                <Button asChild variant="link" size="sm" className="shrink-0">
                                    <Link href="/stock-opname">
                                        Adjust in Stock Opname <ArrowRightIcon />
                                    </Link>
                                </Button>
                            ) : (
                                <span className="w-[166px] shrink-0" aria-hidden />
                            )}
                        </div>
                    )}

                    <div className="flex flex-col gap-2">
                        <div className="flex items-center justify-between">
                            <span className="text-body-strong">Purchase units</span>
                            <Button
                                type="button"
                                variant="ghost"
                                size="sm"
                                onClick={() =>
                                    form.setData('purchase_units', [
                                        ...form.data.purchase_units,
                                        { id: undefined, name: '', contains_qty: 1, unit_id: form.data.base_unit_id },
                                    ])
                                }
                            >
                                <PlusIcon /> Add unit
                            </Button>
                        </div>
                        {form.data.purchase_units.length > 0 && (
                            <div className="overflow-hidden rounded-md border border-border">
                                <div className="flex h-10 items-center bg-muted px-4 text-overline font-medium text-muted-foreground">
                                    <span className="flex-1">Unit</span>
                                    <span className="w-[110px]">Contains</span>
                                    <span className="w-[110px] text-right">Last price</span>
                                    <span className="w-[70px] text-right">Per {unit}</span>
                                    <span className="w-9" />
                                </div>
                                {form.data.purchase_units.map((p, n) => {
                                    const last = saved.find((u) => u.id === p.id)?.last_price ?? null;
                                    const editable = p.id === undefined || open.includes(n);
                                    const remove = (
                                        <IconButton
                                            variant="ghost"
                                            size="sm"
                                            className="text-muted-foreground"
                                            aria-label="Remove unit"
                                            icon={<TrashIcon />}
                                            onClick={() => (form.setData('purchase_units', form.data.purchase_units.filter((_, k) => k !== n)), setOpen(open.filter((k) => k < n)))}
                                        />
                                    );
                                    return editable ? (
                                        <div key={p.id ?? `new-${n}`} className="grid grid-cols-[1fr_6rem_6rem_auto] items-start gap-2 border-t border-border p-2">
                                            <Input
                                                aria-label="Purchase unit name"
                                                placeholder="e.g. Bag 5 kg"
                                                value={p.name}
                                                onChange={(e) => setLine(n, { name: e.target.value })}
                                                error={err[`purchase_units.${n}.name`]}
                                            />
                                            <Input
                                                aria-label="Contains"
                                                type="number"
                                                min={0}
                                                step="any"
                                                value={p.contains_qty}
                                                onChange={(e) => setLine(n, { contains_qty: e.target.value as unknown as number })}
                                                error={err[`purchase_units.${n}.contains_qty`]}
                                            />
                                            <div>
                                                <Select value={String(p.unit_id)} onValueChange={(v) => setLine(n, { unit_id: Number(v) })}>
                                                    <SelectTrigger aria-label="Contains unit">
                                                        <SelectValue />
                                                    </SelectTrigger>
                                                    <SelectContent>
                                                        {sameType.map((u) => (
                                                            <SelectItem key={u.id} value={String(u.id)}>
                                                                {u.symbol}
                                                            </SelectItem>
                                                        ))}
                                                    </SelectContent>
                                                </Select>
                                                {err[`purchase_units.${n}.unit_id`] && <span className="text-caption text-destructive">{err[`purchase_units.${n}.unit_id`]}</span>}
                                            </div>
                                            <div className="flex h-[38px] items-center">{remove}</div>
                                        </div>
                                    ) : (
                                        <div key={p.id} className="flex h-11 items-center border-t border-border px-4">
                                            <button type="button" aria-label={`Edit unit ${p.name}`} onClick={() => setOpen([...open, n])} className="flex-1 text-left text-body-strong outline-none focus-visible:underline">
                                                {p.name}
                                            </button>
                                            <span className="w-[110px] tabular-nums">
                                                {num(Number(p.contains_qty))} {unit}
                                            </span>
                                            <span className="w-[110px] text-right tabular-nums">{last ? formatRupiah(last) : '—'}</span>
                                            <span className="w-[70px] text-right tabular-nums text-subtle-foreground">{last ? `Rp ${cost(last / Number(p.contains_qty))}` : '—'}</span>
                                            <span className="flex w-9 justify-end">{remove}</span>
                                        </div>
                                    );
                                })}
                            </div>
                        )}
                        {form.data.purchase_units.length === 0 && <p className="text-caption text-muted-foreground">Add the way you buy it, e.g. Bag 5 kg.</p>}
                        {err.purchase_units && <span className="text-caption text-destructive">{err.purchase_units}</span>}
                    </div>

                    {ingredient && (
                        <div className="flex flex-col gap-2.5 rounded-2xl bg-secondary p-4">
                            <div className="flex gap-3">
                                {[
                                    ['Average cost', ingredient.avg_cost, 'weighted, as bought'],
                                    ['Cost in recipes', ingredient.avg_cost / ((form.data.yield_pct || 100) / 100), `average ÷ ${form.data.yield_pct || 100}% yield`],
                                ].map(([label, value, sub]) => (
                                    <div key={label as string} className="flex flex-1 flex-col">
                                        <span className="text-caption text-muted-foreground">{label}</span>
                                        <span className="text-h4 tabular-nums">
                                            Rp {cost(value as number)} / {ingredient.unit}
                                        </span>
                                        <span className="text-caption text-subtle-foreground">{sub}</span>
                                    </div>
                                ))}
                                <div className="flex-1" aria-hidden />
                            </div>
                            <p className="text-caption text-muted-foreground">
                                Updated on every goods receipt: (stock value + purchase value) ÷ (stock qty + purchase qty). Not edited by hand.
                            </p>
                        </div>
                    )}

                    <div className="flex gap-3">
                        <div className="flex flex-1 flex-col gap-1.5">
                            <span className="text-body-strong">Main supplier</span>
                            <Select
                                value={form.data.supplier_id ? String(form.data.supplier_id) : NONE}
                                onValueChange={(v) => form.setData('supplier_id', v === NONE ? null : Number(v))}
                            >
                                <SelectTrigger aria-label="Main supplier">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value={NONE}>No supplier</SelectItem>
                                    {suppliers.map((s) => (
                                        <SelectItem key={s.id} value={String(s.id)}>
                                            {s.name}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </div>
                        <div className="w-[110px] shrink-0">
                            <FormattedInput
                                label="Lead time"
                                value={form.data.lead_time_days}
                                format={days}
                                placeholder={supplier ? days(supplier.lead_time_days) : '1 day'}
                                onValue={(v) => form.setData('lead_time_days', v === '' ? null : (v as unknown as number))}
                                error={form.errors.lead_time_days}
                            />
                        </div>
                        <div className="w-[110px] shrink-0">
                            <FormattedInput
                                label="Buy every"
                                value={form.data.buy_every_days}
                                format={days}
                                onValue={(v) => form.setData('buy_every_days', v)}
                                error={form.errors.buy_every_days}
                            />
                        </div>
                    </div>
                    <p className="text-caption text-muted-foreground">
                        Lead time follows the main supplier (Master Data &gt; Suppliers); change it here only for this ingredient.
                    </p>

                    {menuItems && (
                        <div className="flex flex-col gap-3 rounded-lg border border-border px-4 py-3">
                            <div className="flex items-center gap-3">
                                <div className="flex-1">
                                    <div className="text-body-strong">Shared by cycle</div>
                                    <div className="text-caption text-muted-foreground">Costed per replacement (e.g. frying oil)</div>
                                </div>
                                <Switch aria-label="Shared by cycle" checked={form.data.shared_batch_qty !== null} onCheckedChange={(v) => form.setData('shared_batch_qty', v ? '' : null)} />
                            </div>
                            {form.data.shared_batch_qty !== null && (
                                <>
                                    {!!ingredient?.also_in_recipes.length && (
                                        <p className="text-caption text-muted-foreground">
                                            Also used per portion in: {ingredient.also_in_recipes.join(', ')}. Each portion takes its recipe amount from stock; Replace takes one batch.
                                        </p>
                                    )}
                                    <FormattedInput
                                        label={`Batch size (${unit})`}
                                        value={form.data.shared_batch_qty}
                                        format={(v) => `${num(v)} ${unit}`}
                                        placeholder={`e.g. 5000 ${unit}`}
                                        onValue={(v) => form.setData('shared_batch_qty', v)}
                                        error={err.shared_batch_qty}
                                    />
                                    <fieldset className="flex flex-col gap-1.5">
                                        <legend className="text-body-strong">Menu items sharing it</legend>
                                        <div className="flex max-h-44 flex-col gap-1 overflow-y-auto">
                                            {menuItems.map((m) => (
                                                <Checkbox
                                                    key={m.id}
                                                    label={m.name}
                                                    checked={form.data.shared_menu_item_ids.includes(m.id)}
                                                    onCheckedChange={(v) => form.setData('shared_menu_item_ids', v ? [...form.data.shared_menu_item_ids, m.id] : form.data.shared_menu_item_ids.filter((id) => id !== m.id))}
                                                />
                                            ))}
                                        </div>
                                    </fieldset>
                                </>
                            )}
                        </div>
                    )}

                    {ingredient && !ingredient.is_active && (
                        <div className="flex items-center gap-3 rounded-lg border border-border px-4 py-3">
                            <div className="flex-1">
                                <div className="text-body-strong">Active</div>
                                <div className="text-caption text-muted-foreground">Off: hidden from new recipes and receipts; history stays</div>
                            </div>
                            <Switch aria-label="Active" checked={form.data.is_active} onCheckedChange={(v) => form.setData('is_active', v)} />
                        </div>
                    )}
                </div>
                <div className="mt-auto flex items-center justify-end gap-2.5">
                    {ingredient && (
                        <Button type="button" variant="ghost" className="mr-auto" onClick={() => onDelete(ingredient)}>
                            <TrashIcon /> Delete
                        </Button>
                    )}
                    <Button type="button" variant="secondary" onClick={onClose}>
                        Cancel
                    </Button>
                    <Button type="submit" loading={form.processing}>
                        <CheckIcon /> {ingredient ? 'Save changes' : 'Add ingredient'}
                    </Button>
                </div>
            </form>
        </PosSheet>
    );
}
