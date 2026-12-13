import { Head, useForm } from '@inertiajs/react';
import { CheckIcon, EditIcon, PlusIcon, TrashIcon } from '@/components/icons';
import { useMemo, useState } from 'react';
import { EmptyState } from '@/components/maple/empty-state';
import { ImageUpload } from '@/components/maple/image-upload';
import { PageHeader } from '@/components/maple/page-header';
import { SearchBar } from '@/components/maple/search-bar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Switch } from '@/components/ui/switch';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Tabs } from '@/components/ui/tabs';
import { Textarea } from '@/components/ui/textarea';
import { formatRupiah } from '@/lib/money';

type Line = { ingredient_id: number | null; qty: number | string; unit_id: number | null };
type Choice = { id?: number; name: string; price_delta: number | string; is_active: boolean; recipe: Line[] };
type Group = { id?: number; name: string; min_select: number | string; max_select: number | string; choices: Choice[] };
type Item = {
    id: number;
    menu_category_id: number;
    category: string;
    name: string;
    description: string | null;
    price: number;
    photo_url: string | null;
    is_available: boolean;
    show_in_qr: boolean;
    allow_notes: boolean;
    cost: number;
    margin: number | null;
    recipe: Line[];
    option_groups: Group[];
};
type Category = { id: number; name: string };
type Ingredient = { id: number; name: string; base_unit_id: number; unit: string; stock_qty: number; low_stock: boolean; recipe_cost: number };
type UnitRow = { id: number; symbol: string; type: string; factor: number };
type Catalog = { ingredients: Ingredient[]; units: UnitRow[] };

const num = (n: number) => n.toLocaleString('id-ID', { maximumFractionDigits: 3 });
const tone = ['primary', 'info', 'warning', 'success'] as const;

export default function Menu({ items, categories, ingredients, units }: { items: Item[]; categories: Category[]; ingredients: Ingredient[]; units: UnitRow[] }) {
    const [tab, setTab] = useState('all');
    const [status, setStatus] = useState('all');
    const [query, setQuery] = useState('');
    const [editing, setEditing] = useState<Item | 'new' | null>(null);

    const count = (id?: number) => items.filter((i) => id === undefined || i.menu_category_id === id).length;
    const shown = items.filter(
        (i) =>
            (tab === 'all' || String(i.menu_category_id) === tab) &&
            (status === 'all' || i.is_available === (status === 'available')) &&
            i.name.toLowerCase().includes(query.toLowerCase()),
    );
    const unavailable = items.filter((i) => !i.is_available).length;

    return (
        <>
            <Head title="Menu List" />
            <div className="flex flex-col gap-5 p-4 md:p-6">
                <PageHeader
                    title="Menu List"
                    subtitle={`${items.length} items in ${categories.length} categories · ${unavailable} unavailable`}
                    actions={
                        <Button onClick={() => setEditing('new')}>
                            <PlusIcon /> Add item
                        </Button>
                    }
                />
                <div className="flex flex-col gap-4 rounded-xl bg-card p-5 shadow-e1">
                    <div className="flex flex-wrap items-center gap-3">
                        <Tabs
                            label="Category"
                            value={tab}
                            onValueChange={setTab}
                            items={[{ value: 'all', label: `All ${count()}` }, ...categories.map((c) => ({ value: String(c.id), label: `${c.name} ${count(c.id)}` }))]}
                        />
                        <div className="ml-auto flex items-center gap-3">
                            <SearchBar value={query} onValueChange={setQuery} placeholder="Search menu items..." className="w-60" />
                            <Select value={status} onValueChange={setStatus}>
                                <SelectTrigger className="w-36" aria-label="Filter by status">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="all">All status</SelectItem>
                                    <SelectItem value="available">Available</SelectItem>
                                    <SelectItem value="unavailable">Unavailable</SelectItem>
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
                        <div className="overflow-x-auto rounded-lg border border-border">
                            <Table>
                                <TableHeader>
                                    <TableRow className="h-10 hover:bg-transparent">
                                        <TableHead>Item</TableHead>
                                        <TableHead>Category</TableHead>
                                        <TableHead>Price</TableHead>
                                        <TableHead>Cost</TableHead>
                                        <TableHead>Margin</TableHead>
                                        <TableHead>Status</TableHead>
                                        <TableHead />
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {shown.map((i) => (
                                        <TableRow key={i.id}>
                                            <TableCell>
                                                <div className="flex items-center gap-3">
                                                    {i.photo_url ? (
                                                        <img src={i.photo_url} alt="" className="size-10 rounded-lg object-cover" />
                                                    ) : (
                                                        <div className="size-10 rounded-lg bg-secondary" />
                                                    )}
                                                    <div className="leading-tight">
                                                        <div className="font-medium">{i.name}</div>
                                                        <div className="text-caption text-muted-foreground">{i.description}</div>
                                                    </div>
                                                </div>
                                            </TableCell>
                                            <TableCell>
                                                <Badge tone={tone[categories.findIndex((c) => c.id === i.menu_category_id) % tone.length]}>{i.category}</Badge>
                                            </TableCell>
                                            <TableCell className="tabular-nums">{formatRupiah(i.price)}</TableCell>
                                            <TableCell className="tabular-nums">{i.margin === null ? '—' : formatRupiah(i.cost)}</TableCell>
                                            <TableCell>
                                                {i.margin === null ? '—' : <Badge tone={i.margin >= 50 ? 'success' : i.margin >= 30 ? 'warning' : 'danger'}>{i.margin}%</Badge>}
                                            </TableCell>
                                            <TableCell>{i.is_available ? <Badge tone="success">Available</Badge> : <Badge tone="danger">Unavailable</Badge>}</TableCell>
                                            <TableCell className="text-right">
                                                <Button variant="ghost" size="icon" aria-label={`Edit ${i.name}`} onClick={() => setEditing(i)}>
                                                    <EditIcon />
                                                </Button>
                                            </TableCell>
                                        </TableRow>
                                    ))}
                                </TableBody>
                            </Table>
                        </div>
                    )}
                    <p className="text-caption text-muted-foreground">
                        Showing {shown.length} of {items.length} items
                    </p>
                </div>
            </div>

            {editing && (
                <ItemSheet
                    key={editing === 'new' ? 'new' : editing.id}
                    item={editing === 'new' ? null : editing}
                    categories={categories}
                    catalog={{ ingredients, units }}
                    onClose={() => setEditing(null)}
                />
            )}
        </>
    );
}

function ItemSheet({ item, categories, catalog, onClose }: { item: Item | null; categories: Category[]; catalog: Catalog; onClose: () => void }) {
    const [tab, setTab] = useState('details');
    const form = useForm({
        menu_category_id: item?.menu_category_id ?? categories[0]?.id,
        name: item?.name ?? '',
        description: item?.description ?? '',
        price: item?.price ?? ('' as number | string),
        is_available: item?.is_available ?? true,
        show_in_qr: item?.show_in_qr ?? true,
        allow_notes: item?.allow_notes ?? true,
        photo: null as File | null,
        remove_photo: false,
        recipe: item?.recipe ?? ([] as Line[]),
        option_groups: item?.option_groups ?? ([] as Group[]),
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
                ? d.option_groups.map((g) => ({ ...g, choices: g.choices.map((c) => ({ ...c, recipe: c.recipe.length ? c.recipe : '' })) }))
                : '',
        }));
        form.post(item ? `/menu/${item.id}` : '/menu', { ...options, forceFormData: !!form.data.photo });
    };

    return (
        <Sheet open onOpenChange={(o) => !o && onClose()}>
            <SheetContent className="sm:max-w-xl">
                <SheetHeader>
                    <SheetTitle>{item ? 'Edit item' : 'Add item'}</SheetTitle>
                    <SheetDescription>{item ? [item.name, category?.name].join(' · ') : 'Dish or drink on the menu'}</SheetDescription>
                </SheetHeader>
                <form className="flex flex-1 flex-col gap-4 overflow-y-auto px-4 pb-4" onSubmit={submit}>
                    <Tabs
                        variant="underline"
                        label="Item sections"
                        value={tab}
                        onValueChange={setTab}
                        items={[
                            {
                                value: 'details',
                                label: 'Details',
                                content: (
                                    <div className="flex flex-col gap-4">
                                        <div className="flex flex-col gap-1.5">
                                            <span className="text-body font-medium">Photo</span>
                                            <ImageUpload
                                                value={preview}
                                                error={err.photo}
                                                onFile={(f) => form.setData((d) => ({ ...d, photo: f, remove_photo: false }))}
                                                onRemove={() => form.setData((d) => ({ ...d, photo: null, remove_photo: true }))}
                                            />
                                        </div>
                                        <Input label="Name" value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} error={form.errors.name} />
                                        <div className="grid grid-cols-2 gap-3">
                                            <div className="flex flex-col gap-1.5">
                                                <span className="text-body font-medium">Category</span>
                                                <Select value={String(form.data.menu_category_id)} onValueChange={(v) => form.setData('menu_category_id', Number(v))}>
                                                    <SelectTrigger aria-label="Category">
                                                        <SelectValue />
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
                                                label="Price (Rp)"
                                                type="number"
                                                min={0}
                                                step={500}
                                                value={form.data.price}
                                                onChange={(e) => form.setData('price', e.target.value)}
                                                error={form.errors.price}
                                            />
                                        </div>
                                        <Textarea label="Description" value={form.data.description} onChange={(e) => form.setData('description', e.target.value)} error={form.errors.description} />
                                        <div className="flex flex-col rounded-lg border border-border">
                                            {(
                                                [
                                                    ['is_available', 'Available', 'Guests and the cashier can order it'],
                                                    ['show_in_qr', 'Show in QR menu', 'Visible on the table QR menu'],
                                                    ['allow_notes', 'Allow kitchen notes', 'Guests can add a note like "no onion"'],
                                                ] as const
                                            ).map(([key, title, help]) => (
                                                <div key={key} className="flex items-center gap-3 border-b border-border px-4 py-3 last:border-b-0">
                                                    <div className="flex-1">
                                                        <div className="font-medium">{title}</div>
                                                        <div className="text-caption text-muted-foreground">{help}</div>
                                                    </div>
                                                    <Switch aria-label={title} checked={form.data[key]} onCheckedChange={(v) => form.setData(key, v)} />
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
                                        <p className="rounded-lg bg-info-soft p-3 text-body-sm text-info">
                                            Ingredients used for one portion. Each sale deducts them from stock; Stock Opname compares this with the physical count.
                                        </p>
                                        <LineRows lines={form.data.recipe} onChange={(l) => form.setData('recipe', l)} catalog={catalog} errors={err} prefix="recipe" showCost />
                                        <div className="grid grid-cols-3 gap-3 rounded-xl bg-secondary p-4">
                                            <Summary label="Cost per portion" value={formatRupiah(cost)} />
                                            <Summary label="Selling price" value={formatRupiah(price)} />
                                            <Summary
                                                label="Margin"
                                                value={form.data.recipe.length && price > 0 ? `${Math.round(((price - cost) / price) * 100)}%` : '—'}
                                                className="text-success"
                                            />
                                        </div>
                                    </div>
                                ),
                            },
                            {
                                value: 'options',
                                label: <TabLabel text="Options" bad={hasErrors('option_groups')} />,
                                content: (
                                    <div className="flex flex-col gap-4">
                                        <p className="rounded-lg bg-info-soft p-3 text-body-sm text-info">
                                            Choices guests pick for this item, like temperature or extras. A choice can change the price and add or remove recipe ingredients (use a negative quantity to remove).
                                        </p>
                                        {form.data.option_groups.map((g, gi) => (
                                            <div key={g.id ?? `new-${gi}`} className="flex flex-col gap-3 rounded-xl border border-border p-3">
                                                <div className="grid grid-cols-[1fr_5rem_5rem_auto] items-end gap-2">
                                                    <Input label="Group name" placeholder="e.g. Extras" value={g.name} onChange={(e) => setGroup(gi, { name: e.target.value })} error={err[`option_groups.${gi}.name`]} />
                                                    <Input label="Min" type="number" min={0} value={g.min_select} onChange={(e) => setGroup(gi, { min_select: e.target.value })} error={err[`option_groups.${gi}.min_select`]} />
                                                    <Input label="Max" type="number" min={1} value={g.max_select} onChange={(e) => setGroup(gi, { max_select: e.target.value })} error={err[`option_groups.${gi}.max_select`]} />
                                                    <Button type="button" variant="ghost" size="icon" aria-label="Remove group" onClick={() => form.setData('option_groups', form.data.option_groups.filter((_, k) => k !== gi))}>
                                                        <TrashIcon />
                                                    </Button>
                                                </div>
                                                <div className="flex items-center gap-2 text-caption text-muted-foreground">
                                                    <Badge tone={Number(g.min_select) >= 1 ? 'primary' : 'neutral'}>{Number(g.min_select) >= 1 ? 'Required' : 'Optional'}</Badge>
                                                    Guests pick {g.min_select}–{g.max_select} of {g.choices.length}
                                                </div>
                                                {err[`option_groups.${gi}.choices`] && <span className="text-caption text-destructive">{err[`option_groups.${gi}.choices`]}</span>}
                                                {g.choices.map((c, ci) => (
                                                    <div key={c.id ?? `new-${ci}`} className="flex flex-col gap-2 rounded-lg bg-secondary/60 p-3">
                                                        <div className="grid grid-cols-[1fr_7rem_auto] items-end gap-2">
                                                            <Input aria-label="Choice name" placeholder="Choice, e.g. Extra cheese" value={c.name} onChange={(e) => setChoice(gi, ci, { name: e.target.value })} error={err[`option_groups.${gi}.choices.${ci}.name`]} />
                                                            <Input aria-label="Price change" type="number" step={500} placeholder="+ Rp" value={c.price_delta} onChange={(e) => setChoice(gi, ci, { price_delta: e.target.value })} error={err[`option_groups.${gi}.choices.${ci}.price_delta`]} />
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
                                                        />
                                                    </div>
                                                ))}
                                                <Button
                                                    type="button"
                                                    variant="outline"
                                                    size="sm"
                                                    className="self-start"
                                                    onClick={() => setGroup(gi, { choices: [...g.choices, { name: '', price_delta: 0, is_active: true, recipe: [] }] })}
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
                                                    { name: '', min_select: 0, max_select: 1, choices: [{ name: '', price_delta: 0, is_active: true, recipe: [] }] },
                                                ])
                                            }
                                        >
                                            <PlusIcon /> Add option group
                                        </Button>
                                    </div>
                                ),
                            },
                        ]}
                    />
                    <div className="mt-auto flex items-center justify-end gap-3">
                        <Button type="button" variant="secondary" onClick={onClose}>
                            Cancel
                        </Button>
                        <Button type="submit" loading={form.processing}>
                            <CheckIcon /> {item ? 'Save changes' : 'Add item'}
                        </Button>
                    </div>
                </form>
            </SheetContent>
        </Sheet>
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

function Summary({ label, value, className }: { label: string; value: string; className?: string }) {
    return (
        <div>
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
    const cols = showCost ? 'grid-cols-[1fr_4.5rem_4.5rem_5rem_auto]' : 'grid-cols-[1fr_4.5rem_4.5rem_auto]';

    return (
        <div className="flex flex-col gap-2">
            {lines.map((l, n) => {
                const ing = catalog.ingredients.find((i) => i.id === l.ingredient_id);
                const unitsOfType = catalog.units.filter((u) => u.type === catalog.units.find((b) => b.id === ing?.base_unit_id)?.type);
                const e = (f: string) => errors[`${prefix}.${n}.${f}`];
                return (
                    <div key={n} className={`grid ${cols} items-start gap-2`}>
                        <div>
                            <Select
                                value={l.ingredient_id ? String(l.ingredient_id) : ''}
                                onValueChange={(v) => {
                                    const next = catalog.ingredients.find((i) => i.id === Number(v))!;
                                    set(n, { ingredient_id: next.id, unit_id: next.base_unit_id });
                                }}
                            >
                                <SelectTrigger aria-label="Ingredient">
                                    <SelectValue placeholder="Ingredient" />
                                </SelectTrigger>
                                <SelectContent>
                                    {catalog.ingredients.map((i) => (
                                        <SelectItem key={i.id} value={String(i.id)}>
                                            {i.name}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            {ing && <div className={`mt-1 text-caption ${ing.low_stock ? 'text-warning' : 'text-muted-foreground'}`}>{ing.low_stock ? 'Low stock' : 'In stock'} · {num(ing.stock_qty)} {ing.unit}</div>}
                            {e('ingredient_id') && <span className="text-caption text-destructive">{e('ingredient_id')}</span>}
                        </div>
                        <Input aria-label="Quantity" type="number" step="any" min={allowNegative ? undefined : 0} value={l.qty} onChange={(ev) => set(n, { qty: ev.target.value })} error={e('qty')} />
                        <div>
                            <Select value={l.unit_id ? String(l.unit_id) : ''} onValueChange={(v) => set(n, { unit_id: Number(v) })}>
                                <SelectTrigger aria-label="Unit">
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
                            {e('unit_id') && <span className="text-caption text-destructive">{e('unit_id')}</span>}
                        </div>
                        {showCost && <div className="pt-2 text-right text-body tabular-nums">{formatRupiah(lineCost(l, catalog))}</div>}
                        <Button type="button" variant="ghost" size="icon" aria-label="Remove ingredient" onClick={() => onChange(lines.filter((_, k) => k !== n))}>
                            <TrashIcon />
                        </Button>
                    </div>
                );
            })}
            {errors[prefix] && <span className="text-caption text-destructive">{errors[prefix]}</span>}
            <Button type="button" variant="outline" size="sm" className="self-start" onClick={() => onChange([...lines, { ingredient_id: null, qty: '', unit_id: null }])}>
                <PlusIcon /> {addLabel}
            </Button>
        </div>
    );
}
