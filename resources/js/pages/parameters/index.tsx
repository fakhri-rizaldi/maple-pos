import { blankZero, orDefault } from '@/lib/numeric';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { useMemo, useState } from 'react';
import { CheckIcon, EditIcon, InfoIcon, PlusIcon, TrashIcon } from '@/components/icons';
import { EmptyState } from '@/components/maple/empty-state';
import { IconButton } from '@/components/maple/icon-button';
import { ImageUpload } from '@/components/maple/image-upload';
import { PosDialog } from '@/components/pos/pos-panel';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Switch } from '@/components/ui/switch';
import { minTableWidth, Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { cn } from '@/lib/utils';

type Used = { used: number; used_label?: string };
type UnitRow = Used & { id: number; name: string; symbol: string; type: 'weight' | 'volume' | 'count'; factor: number; is_base: boolean; is_active: boolean };
type CategoryRow = Used & { id: number; name: string; sort: number; is_active: boolean; photo_url: string | null };
type ValueRow = Used & { id: number; name: string; is_active: boolean };
type Row = UnitRow | CategoryRow | ValueRow;
type Props = { sections: { title: string; groups: { key: string; title: string; count: number }[] }[]; group: string; title: string; rows: Row[] };

const BASE = { weight: 'g', volume: 'ml', count: 'pcs' } as const;
const TYPE = { weight: 'Weight', volume: 'Volume', count: 'Count' } as const;
const cell = 'px-0! first:pl-4! last:pr-4!';
// Seven columns beside the group list: below the design's 1440 px they tighten, so the name keeps its room.
const UNIT_COLS = ['', 'w-20 max-[1439px]:w-[60px]', 'w-[100px] max-[1439px]:w-[75px]', 'w-[170px] max-[1439px]:w-[130px]', 'w-[150px] max-[1439px]:w-[110px]', 'w-[90px] max-[1439px]:w-20', 'w-14'];
const dec = new Intl.NumberFormat('id-ID', { maximumFractionDigits: 2 });
const decimal = (n: number) => new Intl.NumberFormat('id-ID', { maximumFractionDigits: 6 }).format(n);
const SUBTITLE: Record<string, string> = {
    units: 'Base units (g, ml, pcs) are what stock and recipes are kept in. Other units convert to a base unit of the same type; weight never converts to volume.',
    menu_categories: 'Tabs on POS Menu, the table QR menu and Menu List, in this order. A lower order number comes first.',
    packaging: 'How ingredients come in when you buy them.',
    ingredient_category: 'Groups on Master Ingredients. Pick one when you add an ingredient.',
    waste_reason: 'Why stock was thrown away.',
    opname_reason: 'Why a stock count differs from the system.',
    table_area: 'Where tables are: the area picker on Tables.',
    void_reason: 'Reasons offered when an item is voided or a payment is refunded.',
    reject_reason: 'Reasons offered when the cashier rejects a table QR order.',
    shift_template: 'Start–end times offered as a default shift on Users, like 08:00–16:00. A schedule keeps the times it was saved with.',
    payment_term: 'How you pay a supplier. Pick one on each supplier.',
};
const ADD: Record<string, string> = { units: 'Add unit', menu_categories: 'Add category', shift_template: 'Add shift' };

export default function Parameters({ sections, group, title, rows }: Props) {
    const [editing, setEditing] = useState<Row | 'new' | null>(null);
    const add = ADD[group] ?? 'Add value';

    return (
        <>
            <Head title="Parameters" />
            <div className="pos-touch flex flex-1 flex-col gap-5 px-4 pb-4 md:px-0 md:pb-px">
                <div className="flex flex-col gap-1">
                    <h1 className="text-h1 text-foreground">Parameters</h1>
                    <p className="text-body text-muted-foreground">Lists used across Maple · add new values here instead of changing code</p>
                </div>
                <div className="flex flex-1 flex-col gap-4 lg:flex-row">
                    <nav aria-label="Parameter groups" className="flex shrink-0 flex-col gap-1 rounded-xl bg-card p-4 shadow-e1 lg:w-[290px]">
                        {sections.map((s) => (
                            <div key={s.title} className="flex flex-col gap-1">
                                <span className="px-2 pt-2 pb-1 text-caption text-subtle-foreground">{s.title}</span>
                                {s.groups.map((g) => {
                                    const on = g.key === group;
                                    return (
                                        <Link
                                            key={g.key}
                                            href={`/parameters?group=${g.key}`}
                                            aria-current={on ? 'page' : undefined}
                                            className={cn('flex items-center gap-2 rounded-[10px] px-2.5 py-2 outline-none focus-visible:ring-3 focus-visible:ring-ring/30', on ? 'bg-accent text-body-strong text-link' : 'text-body hover:bg-secondary')}
                                        >
                                            <span className="flex-1">{g.title}</span>
                                            <span className="text-caption text-muted-foreground">{g.count}</span>
                                        </Link>
                                    );
                                })}
                            </div>
                        ))}
                    </nav>
                    <section className="flex min-w-0 flex-1 flex-col gap-4 rounded-xl bg-card p-5 shadow-e1">
                        <div className="flex items-center gap-3">
                            <div className="flex min-w-0 flex-1 flex-col gap-0.5">
                                <h2 className="text-h3 text-foreground">{title}</h2>
                                <p className="text-caption text-muted-foreground">{SUBTITLE[group]}</p>
                            </div>
                            <Button size="sm" onClick={() => setEditing('new')}>
                                <PlusIcon /> {add}
                            </Button>
                        </div>
                        {rows.length === 0 ? (
                            <EmptyState kind="no-data" title="Nothing here yet" description="Add the first value." />
                        ) : (
                            <ValueTable group={group} rows={rows} onEdit={setEditing} />
                        )}
                        {group === 'units' ? (
                            <div className="flex items-start gap-2.5 rounded-xl bg-info-soft p-3 text-body-sm text-info">
                                <InfoIcon size={16} className="shrink-0" />
                                <p>Base units are locked. A unit in use cannot be deleted or change type, only deactivated. Packs like &quot;Pack · 10 pcs&quot; are in Packaging; their size is set per ingredient.</p>
                            </div>
                        ) : (
                            <p className="text-caption text-muted-foreground">A value in use cannot be deleted, only deactivated. Inactive values stay on old records but are not offered for new ones.</p>
                        )}
                    </section>
                </div>
            </div>
            {editing && <ValueDialog key={editing === 'new' ? 'new' : editing.id} group={group} title={title} add={add} row={editing === 'new' ? null : editing} onClose={() => setEditing(null)} />}
        </>
    );
}

function ValueTable({ group, rows, onEdit }: { group: string; rows: Row[]; onEdit: (r: Row) => void }) {
    const units = group === 'units';
    const widths = units ? [] : group === 'menu_categories' ? [60, null, 100, 90, 56] : [null, 100, 90, 56];
    const heads = units ? ['Unit', 'Symbol', 'Type', 'Conversion', 'Used in', 'Status', ''] : group === 'menu_categories' ? ['Order', 'Category', 'Items', 'Status', ''] : ['Value', 'Used in', 'Status', ''];

    return (
        <div className="overflow-hidden rounded-md border border-border">
            <Table style={units ? undefined : minTableWidth(widths, 135)} className={cn('table-fixed border-separate border-spacing-0', units && 'min-w-[781px] max-[1439px]:min-w-[646px]')}>
                <colgroup>
                    {units
                        ? UNIT_COLS.map((c, i) => <col key={i} className={c} />)
                        : widths.map((w, i) => <col key={i} style={w ? { width: w } : undefined} />)}
                </colgroup>
                <TableHeader>
                    <TableRow>
                        {heads.map((h, i) => (
                            <TableHead key={i} className={cell}>
                                {h || <span className="sr-only">Actions</span>}
                            </TableHead>
                        ))}
                    </TableRow>
                </TableHeader>
                <TableBody>
                    {rows.map((r) => {
                        const unit = units ? (r as UnitRow) : null;
                        const locked = !!unit?.is_base;
                        const status = (
                            <TableCell className={cell}>
                                <Badge tone={r.is_active ? 'success' : 'neutral'}>{r.is_active ? 'Active' : 'Inactive'}</Badge>
                            </TableCell>
                        );
                        const action = (
                            <TableCell className={`${cell} text-right`}>
                                {locked ? (
                                    <span role="img" aria-label="Base unit, locked" className="ml-auto flex w-fit text-subtle-foreground">
                                        <InfoIcon size={16} />
                                    </span>
                                ) : (
                                    <IconButton variant="ghost" size="sm" className="text-muted-foreground" aria-label={`Edit ${r.name}`} icon={<EditIcon />} onClick={() => onEdit(r)} />
                                )}
                            </TableCell>
                        );
                        return (
                            <TableRow key={r.id} onOpen={() => onEdit(r)} className={cn('h-[52px] border-t-0 hover:bg-secondary [&>td]:border-b [&>td]:border-border', !r.is_active && 'opacity-60')}>
                                {unit ? (
                                    <>
                                        <TableCell className={cell}>
                                            <div className="flex items-center gap-2">
                                                <span className="text-body-strong">{unit.name}</span>
                                                {unit.is_base && <Badge tone="primary">Base</Badge>}
                                            </div>
                                        </TableCell>
                                        <TableCell className={cell}>{unit.symbol}</TableCell>
                                        <TableCell className={`${cell} text-subtle-foreground`}>{TYPE[unit.type]}</TableCell>
                                        <TableCell className={cn(cell, unit.is_base && 'text-subtle-foreground')}>{unit.is_base ? 'Base unit' : `1 ${unit.symbol} = ${decimal(unit.factor)} ${BASE[unit.type]}`}</TableCell>
                                        <TableCell className={`${cell} text-subtle-foreground`}>{unit.used ? unit.used_label : 'Not used'}</TableCell>
                                    </>
                                ) : group === 'menu_categories' ? (
                                    <>
                                        <TableCell className={`${cell} text-caption text-muted-foreground`}>{(r as CategoryRow).sort}</TableCell>
                                        <TableCell className={cell}>
                                            <span className="text-body-strong">{r.name}</span>
                                        </TableCell>
                                        <TableCell className={`${cell} text-subtle-foreground`}>{r.used_label}</TableCell>
                                    </>
                                ) : (
                                    <>
                                        <TableCell className={cell}>
                                            <span className="text-body-strong">{r.name}</span>
                                        </TableCell>
                                        <TableCell className={`${cell} text-subtle-foreground`}>{r.used ? `${r.used} records` : 'Not used'}</TableCell>
                                    </>
                                )}
                                {status}
                                {action}
                            </TableRow>
                        );
                    })}
                </TableBody>
            </Table>
        </div>
    );
}

function ValueDialog({ group, title, add, row, onClose }: { group: string; title: string; add: string; row: Row | null; onClose: () => void }) {
    const units = group === 'units';
    const u = row as UnitRow | null;
    const form = useForm({
        name: row?.name ?? '',
        symbol: u?.symbol ?? '',
        type: u?.type ?? 'weight',
        factor: u ? decimal(u.factor) : '',
        sort: blankZero((row as CategoryRow | null)?.sort) as number | string,
        is_active: row?.is_active ?? true,
        photo: null as File | null,
        remove_photo: false,
    });
    const preview = useMemo(() => (form.data.photo ? URL.createObjectURL(form.data.photo) : form.data.remove_photo ? undefined : (row as CategoryRow | null)?.photo_url ?? undefined), [form.data.photo, form.data.remove_photo, row]);
    const err = form.errors as Record<string, string>;
    const factor = Number(form.data.factor.replace(/\./g, '').replace(',', '.'));
    const base = BASE[form.data.type];
    const sym = form.data.symbol || 'unit';
    const valid = factor > 0;
    const locked = !!u && u.used > 0;
    // The server wants plain numbers; the field shows the Indonesian comma.
    const body = (d: typeof form.data) => (units ? { name: d.name, symbol: d.symbol, type: d.type, factor, is_active: d.is_active } : group === 'menu_categories' ? { name: d.name, sort: orDefault(d.sort, 0), is_active: d.is_active, photo: d.photo, remove_photo: d.remove_photo, ...(row && { _method: 'put' }) } : { name: d.name, is_active: d.is_active });

    const save = (e: React.FormEvent) => {
        e.preventDefault();
        const options = { preserveScroll: true, onSuccess: onClose };
        form.transform(body);
        // A file needs multipart, and PHP only reads multipart on POST; _method turns it into the PUT route.
        if (group === 'menu_categories') form.post(row ? `/parameters/${group}/${row.id}` : `/parameters/${group}`, { ...options, forceFormData: true });
        else if (row) form.put(`/parameters/${group}/${row.id}`, options);
        else form.post(`/parameters/${group}`, options);
    };

    return (
        <PosDialog onOpenChange={(o) => !o && onClose()} title={row ? `Edit ${row.name}` : add} subtitle={title} width={520}>
            <form className="flex flex-col gap-5" onSubmit={save}>
                {group === 'menu_categories' && (
                    <ImageUpload
                        zoneClassName="h-32"
                        value={preview}
                        error={err.photo}
                        onFile={(f) => form.setData((d) => ({ ...d, photo: f, remove_photo: false }))}
                        onRemove={() => form.setData((d) => ({ ...d, photo: null, remove_photo: true }))}
                    />
                )}
                <div className="flex gap-3">
                    <div className="flex-1">
                        <Input label="Name" autoFocus value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} error={err.name} />
                    </div>
                    {units && (
                        <div className="w-[110px] shrink-0">
                            <Input label="Symbol" value={form.data.symbol} onChange={(e) => form.setData('symbol', e.target.value)} error={err.symbol} />
                        </div>
                    )}
                    {group === 'menu_categories' && (
                        <div className="w-[110px] shrink-0">
                            <Input label="Order" type="number" min={0} placeholder="0" value={form.data.sort} onChange={(e) => form.setData('sort', e.target.value as unknown as number)} error={err.sort} />
                        </div>
                    )}
                </div>
                {units && (
                    <>
                        <Field id="unit-type" label="Type" error={err.type}>
                            <Select value={form.data.type} onValueChange={(v) => form.setData('type', v as UnitRow['type'])} disabled={locked}>
                                <SelectTrigger id="unit-type">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    {(Object.keys(TYPE) as (keyof typeof TYPE)[]).map((t) => (
                                        <SelectItem key={t} value={t}>
                                            {TYPE[t]} · converts to {BASE[t]}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </Field>
                        <div className="flex flex-col gap-1.5">
                            <label htmlFor="unit-factor" className="text-body-strong">
                                Conversion
                            </label>
                            <div className="flex items-center gap-2.5">
                                <span className="text-body-strong">1 {sym} =</span>
                                <Input id="unit-factor" aria-label="Conversion" inputMode="decimal" className="h-[34px] w-[120px]" value={form.data.factor} onChange={(e) => form.setData('factor', e.target.value)} error={!!err.factor} />
                                <span className="text-body-strong">{base}</span>
                            </div>
                            {err.factor && <span className="text-caption text-destructive">{err.factor}</span>}
                        </div>
                        {valid && (
                            <div className="flex items-center gap-2.5 rounded-xl bg-secondary p-3 text-body">
                                <CheckIcon size={16} className="text-success" />
                                <span>
                                    Check: 250 {base} = {dec.format(250 / factor)} {sym} · 2 {sym} = {dec.format(2 * factor)} {base}
                                </span>
                            </div>
                        )}
                    </>
                )}
                <div className="flex items-center gap-3 rounded-xl border border-border px-4 py-3">
                    <div className="flex flex-1 flex-col">
                        <span className="text-body-strong">Active</span>
                        <span className="text-caption text-muted-foreground">{units ? 'Can be picked as a purchase or recipe unit' : 'Offered when picking a value for new records'}</span>
                    </div>
                    <Switch className="mr-[11px]" aria-label="Active" checked={form.data.is_active} onCheckedChange={(v) => form.setData('is_active', v)} />
                </div>
                {units && <p className="text-caption text-muted-foreground">Type cannot change once the unit is used. Stock is always kept in the base unit, so adding a unit never changes existing stock.</p>}
                <div className="flex items-center justify-end gap-2.5">
                    {row && (
                        <Button
                            type="button"
                            variant="ghost"
                            className="mr-auto"
                            onClick={() => confirm(`Delete ${row.name}?`) && router.delete(`/parameters/${group}/${row.id}`, { preserveScroll: true, onSuccess: onClose })}
                        >
                            <TrashIcon /> Delete
                        </Button>
                    )}
                    <Button type="button" variant="secondary" onClick={onClose}>
                        Cancel
                    </Button>
                    <Button type="submit" loading={form.processing}>
                        <CheckIcon /> {row ? 'Save changes' : add}
                    </Button>
                </div>
            </form>
        </PosDialog>
    );
}
