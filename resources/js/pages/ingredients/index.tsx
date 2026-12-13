import { Head, router, useForm } from '@inertiajs/react';
import { EditIcon, PlusIcon, TrashIcon } from '@/components/icons';
import { useState } from 'react';
import { EmptyState } from '@/components/maple/empty-state';
import { PageHeader } from '@/components/maple/page-header';
import { SearchBar } from '@/components/maple/search-bar';
import { StatCard } from '@/components/maple/stat-card';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Switch } from '@/components/ui/switch';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Tabs } from '@/components/ui/tabs';
import { formatRupiah } from '@/lib/money';

type PurchaseUnit = { id: number; name: string; contains_qty: number; last_price: number | null };
type Row = {
    id: number;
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
    is_active: boolean;
    purchase_units: PurchaseUnit[];
};
type UnitRow = { id: number; name: string; symbol: string; type: string; factor: number; is_base: boolean };
type SupplierRow = { id: number; name: string; lead_time_days: number };

const num = (n: number) => n.toLocaleString('id-ID', { maximumFractionDigits: 3 });
const cost = (n: number) => n.toLocaleString('id-ID', { maximumFractionDigits: 2 });
const days = (n: number) => `${n} ${n === 1 ? 'day' : 'days'}`;
const NONE = 'none';

export default function Ingredients({
    ingredients,
    units,
    suppliers,
}: {
    ingredients: Row[];
    units: UnitRow[];
    suppliers: SupplierRow[];
}) {
    const [tab, setTab] = useState('all');
    const [query, setQuery] = useState('');
    const [category, setCategory] = useState('all');
    const [editing, setEditing] = useState<Row | 'new' | null>(null);

    const active = ingredients.filter((i) => i.is_active);
    const low = active.filter((i) => i.low_stock && i.stock_qty > 0);
    const out = active.filter((i) => i.stock_qty <= 0);
    const categories = [...new Set(active.map((i) => i.category).filter((c): c is string => !!c))].sort();
    const stockValue = active.reduce((sum, i) => sum + Math.max(i.stock_qty, 0) * i.avg_cost, 0);
    const shown = ingredients.filter(
        (i) =>
            (tab === 'inactive' ? !i.is_active : i.is_active) &&
            (tab !== 'low' || (i.low_stock && i.stock_qty > 0)) &&
            (tab !== 'out' || i.stock_qty <= 0) &&
            (category === 'all' || i.category === category) &&
            i.name.toLowerCase().includes(query.toLowerCase()),
    );

    return (
        <>
            <Head title="Master Ingredients" />
            <div className="flex flex-col gap-5 p-4 md:p-6">
                <PageHeader
                    title="Master Ingredients"
                    subtitle="Raw materials used in recipes · stock, units, cost and suppliers"
                    actions={
                        <Button onClick={() => setEditing('new')}>
                            <PlusIcon /> Add ingredient
                        </Button>
                    }
                />
                <div className="grid grid-cols-2 gap-3 xl:grid-cols-4">
                    <StatCard label="Ingredients" value={active.length} helper={`in ${categories.length} categories`} />
                    <StatCard label="Low stock" value={low.length} helper="below minimum stock" tone="amber" />
                    <StatCard label="Out of stock" value={out.length} helper="at or below zero" tone="crimson" />
                    <StatCard label="Stock value" value={formatRupiah(stockValue)} helper="at average cost" />
                </div>

                <div className="flex flex-col gap-4 rounded-xl bg-card p-5 shadow-e1">
                    <div className="flex flex-wrap items-center gap-3">
                        <Tabs
                            label="Stock status"
                            value={tab}
                            onValueChange={setTab}
                            items={[
                                { value: 'all', label: `All ${active.length}` },
                                { value: 'low', label: `Low stock ${low.length}` },
                                { value: 'out', label: `Out of stock ${out.length}` },
                                { value: 'inactive', label: `Inactive ${ingredients.length - active.length}` },
                            ]}
                        />
                        <div className="ml-auto flex items-center gap-3">
                            <SearchBar value={query} onValueChange={setQuery} placeholder="Search ingredients..." className="w-60" />
                            <Select value={category} onValueChange={setCategory}>
                                <SelectTrigger className="w-40" aria-label="Filter by category">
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
                        <div className="overflow-x-auto rounded-lg border border-border">
                            <Table>
                                <TableHeader>
                                    <TableRow className="h-10 hover:bg-transparent">
                                        <TableHead>Ingredient</TableHead>
                                        <TableHead>Stock</TableHead>
                                        <TableHead>Status</TableHead>
                                        <TableHead>Min stock</TableHead>
                                        <TableHead>Purchase unit</TableHead>
                                        <TableHead>Cost / base unit</TableHead>
                                        <TableHead>Lead time</TableHead>
                                        <TableHead />
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {shown.map((i) => {
                                        const pu = i.purchase_units[0];
                                        return (
                                            <TableRow key={i.id} className={i.is_active ? '' : 'opacity-60'}>
                                                <TableCell>
                                                    <div className="leading-tight">
                                                        <div className="font-medium">{i.name}</div>
                                                        <div className="text-caption text-muted-foreground">{i.category}</div>
                                                    </div>
                                                </TableCell>
                                                <TableCell className="tabular-nums">
                                                    {num(i.stock_qty)} {i.unit}
                                                </TableCell>
                                                <TableCell>
                                                    {i.stock_qty <= 0 ? (
                                                        <Badge tone="danger">Out of stock</Badge>
                                                    ) : i.low_stock ? (
                                                        <Badge tone="warning">Low stock</Badge>
                                                    ) : (
                                                        <Badge tone="success">In stock</Badge>
                                                    )}
                                                </TableCell>
                                                <TableCell className="tabular-nums">
                                                    {num(i.min_stock)} {i.unit}
                                                </TableCell>
                                                <TableCell>{pu ? `${pu.name} · ${num(pu.contains_qty)} ${i.unit}` : '—'}</TableCell>
                                                <TableCell className="tabular-nums">
                                                    Rp {cost(i.avg_cost)} / {i.unit}
                                                </TableCell>
                                                <TableCell>{days(i.effective_lead_time)}</TableCell>
                                                <TableCell className="text-right">
                                                    <Button variant="ghost" size="icon" aria-label={`Edit ${i.name}`} onClick={() => setEditing(i)}>
                                                        <EditIcon />
                                                    </Button>
                                                </TableCell>
                                            </TableRow>
                                        );
                                    })}
                                </TableBody>
                            </Table>
                        </div>
                    )}
                    <p className="text-caption text-muted-foreground">
                        Showing {shown.length} of {ingredients.length} ingredients
                    </p>
                </div>
            </div>

            {editing && (
                <IngredientSheet
                    key={editing === 'new' ? 'new' : editing.id}
                    ingredient={editing === 'new' ? null : editing}
                    units={units}
                    suppliers={suppliers}
                    categories={categories}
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
    categories,
    onClose,
}: {
    ingredient: Row | null;
    units: UnitRow[];
    suppliers: SupplierRow[];
    categories: string[];
    onClose: () => void;
}) {
    const bases = units.filter((u) => u.is_base);
    const form = useForm({
        name: ingredient?.name ?? '',
        category: ingredient?.category ?? '',
        base_unit_id: ingredient?.base_unit_id ?? bases[0]?.id,
        yield_pct: ingredient?.yield_pct ?? 100,
        min_stock: ingredient?.min_stock ?? 0,
        supplier_id: ingredient?.supplier_id ?? (null as number | null),
        lead_time_days: ingredient?.lead_time_days ?? (null as number | null),
        is_active: ingredient?.is_active ?? true,
        // contains_qty is stored in base units, so existing rows are shown in the base unit.
        purchase_units: (ingredient?.purchase_units ?? []).map((p) => ({
            id: p.id as number | undefined,
            name: p.name,
            contains_qty: p.contains_qty,
            unit_id: ingredient!.base_unit_id,
        })),
    });
    const base = units.find((u) => u.id === form.data.base_unit_id);
    const sameType = units.filter((u) => u.type === base?.type);
    const supplier = suppliers.find((s) => s.id === form.data.supplier_id);
    const setLine = (n: number, patch: Partial<(typeof form.data.purchase_units)[number]>) =>
        form.setData('purchase_units', form.data.purchase_units.map((p, k) => (k === n ? { ...p, ...patch } : p)));
    const err = form.errors as Record<string, string>;

    return (
        <Sheet open onOpenChange={(o) => !o && onClose()}>
            <SheetContent>
                <SheetHeader>
                    <SheetTitle>{ingredient ? 'Edit ingredient' : 'Add ingredient'}</SheetTitle>
                    <SheetDescription>{ingredient ? [ingredient.name, ingredient.category].filter(Boolean).join(' · ') : 'Raw material used in recipes'}</SheetDescription>
                </SheetHeader>
                <form
                    className="flex flex-1 flex-col gap-4 overflow-y-auto px-4 pb-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        const options = { preserveScroll: true, onSuccess: onClose };
                        if (ingredient) form.put(`/ingredients/${ingredient.id}`, options);
                        else form.post('/ingredients', options);
                    }}
                >
                    <div className="grid grid-cols-2 gap-3">
                        <Input label="Name" value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} error={form.errors.name} />
                        <Input
                            label="Category"
                            list="ingredient-categories"
                            value={form.data.category}
                            onChange={(e) => form.setData('category', e.target.value)}
                            error={form.errors.category}
                        />
                        <datalist id="ingredient-categories">
                            {categories.map((c) => (
                                <option key={c} value={c} />
                            ))}
                        </datalist>
                    </div>
                    <div className="grid grid-cols-3 gap-3">
                        <div className="flex flex-col gap-1.5">
                            <span className="text-body font-medium">Base unit</span>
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
                            {ingredient && ingredient.stock_qty !== 0 && (
                                <span className="text-caption text-muted-foreground">Locked while there is stock.</span>
                            )}
                            {form.errors.base_unit_id && <span className="text-caption text-destructive">{form.errors.base_unit_id}</span>}
                        </div>
                        <Input
                            label={`Min stock (${base?.symbol ?? ''})`}
                            type="number"
                            min={0}
                            step="any"
                            value={form.data.min_stock}
                            onChange={(e) => form.setData('min_stock', e.target.value as unknown as number)}
                            error={form.errors.min_stock}
                        />
                        <Input
                            label="Yield (%)"
                            type="number"
                            min={1}
                            max={100}
                            value={form.data.yield_pct}
                            onChange={(e) => form.setData('yield_pct', e.target.value as unknown as number)}
                            error={form.errors.yield_pct}
                        />
                    </div>
                    <p className="text-caption text-muted-foreground">
                        Base unit: recipes, stock and costs use it. Yield: usable part after trimming; 1 kg bought gives {(10 * Number(form.data.yield_pct || 0)).toLocaleString('id-ID')} g for recipes.
                    </p>

                    {ingredient && (
                        <div className="grid grid-cols-3 gap-3 rounded-lg border border-border px-4 py-3">
                            <div>
                                <div className="text-caption text-muted-foreground">Current stock</div>
                                <div className="font-medium tabular-nums">
                                    {num(ingredient.stock_qty)} {ingredient.unit}
                                </div>
                            </div>
                            <div>
                                <div className="text-caption text-muted-foreground">Average cost</div>
                                <div className="font-medium tabular-nums">
                                    Rp {cost(ingredient.avg_cost)} / {ingredient.unit}
                                </div>
                            </div>
                            <div>
                                <div className="text-caption text-muted-foreground">Cost in recipes</div>
                                <div className="font-medium tabular-nums">
                                    Rp {cost(ingredient.avg_cost / ((form.data.yield_pct || 100) / 100))} / {ingredient.unit}
                                </div>
                            </div>
                            <p className="col-span-3 text-caption text-muted-foreground">Changed by goods receipts and sales. Not edited by hand.</p>
                        </div>
                    )}

                    <div className="flex flex-col gap-2">
                        <div className="flex items-center justify-between">
                            <span className="text-body font-medium">Purchase units</span>
                            <Button
                                type="button"
                                variant="link"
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
                        {form.data.purchase_units.map((p, n) => (
                            <div key={p.id ?? `new-${n}`} className="grid grid-cols-[1fr_6rem_6rem_auto] items-end gap-2">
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
                                    {err[`purchase_units.${n}.unit_id`] && (
                                        <span className="text-caption text-destructive">{err[`purchase_units.${n}.unit_id`]}</span>
                                    )}
                                </div>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon"
                                    aria-label="Remove unit"
                                    onClick={() => form.setData('purchase_units', form.data.purchase_units.filter((_, k) => k !== n))}
                                >
                                    <TrashIcon />
                                </Button>
                            </div>
                        ))}
                        {form.data.purchase_units.length === 0 && (
                            <p className="text-caption text-muted-foreground">Add the way you buy it, e.g. Bag 5 kg.</p>
                        )}
                    </div>

                    <div className="grid grid-cols-3 gap-3">
                        <div className="col-span-2 flex flex-col gap-1.5">
                            <span className="text-body font-medium">Main supplier</span>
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
                        <Input
                            label="Lead time (days)"
                            type="number"
                            min={0}
                            placeholder={supplier ? String(supplier.lead_time_days) : '1'}
                            value={form.data.lead_time_days ?? ''}
                            onChange={(e) => form.setData('lead_time_days', e.target.value === '' ? null : Number(e.target.value))}
                            error={form.errors.lead_time_days}
                        />
                    </div>
                    <p className="text-caption text-muted-foreground">
                        Lead time follows the main supplier (Master Data &gt; Suppliers); change it here only for this ingredient.
                    </p>

                    {ingredient && (
                        <div className="flex items-center gap-3 rounded-lg border border-border px-4 py-3">
                            <div className="flex-1">
                                <div className="font-medium">Active</div>
                                <div className="text-caption text-muted-foreground">Off: hidden from new recipes and receipts; history stays</div>
                            </div>
                            <Switch aria-label="Active" checked={form.data.is_active} onCheckedChange={(v) => form.setData('is_active', v)} />
                        </div>
                    )}
                    <div className="mt-auto flex items-center justify-end gap-3">
                        {ingredient?.is_active && (
                            <Button
                                type="button"
                                variant="ghost"
                                className="mr-auto"
                                onClick={() => router.delete(`/ingredients/${ingredient.id}`, { preserveScroll: true, onSuccess: onClose })}
                            >
                                Deactivate
                            </Button>
                        )}
                        <Button type="button" variant="secondary" onClick={onClose}>
                            Cancel
                        </Button>
                        <Button type="submit" loading={form.processing}>
                            {ingredient ? 'Save changes' : 'Add ingredient'}
                        </Button>
                    </div>
                </form>
            </SheetContent>
        </Sheet>
    );
}
