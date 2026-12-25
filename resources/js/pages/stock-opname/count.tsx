import { Head, router, useForm } from '@inertiajs/react';
import { useRef, useState } from 'react';
import { CheckIcon } from '@/components/icons';
import { FormattedInput } from '@/components/maple/formatted-input';
import { SearchBar } from '@/components/maple/search-bar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Combobox } from '@/components/ui/combobox';
import { minTableWidth, Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Tabs } from '@/components/ui/tabs';
import { useCompact } from '@/hooks/use-compact';
import { clock, qty, signed, STATUS, type OpnameHead } from '@/lib/opname';
import { cn } from '@/lib/utils';

type Line = { id: number; ingredient: string; unit: string; hint: string | null; system: number; counted: number | null; note: string | null; reason: string | null };

const cell = 'px-0! first:pl-4! last:pr-4!';

const COLS = [undefined, 80, 130, 170, 140, 240];

export default function Count({ opname, lines, reasons, editable }: { opname: OpnameHead; lines: Line[]; reasons: string[]; editable: boolean }) {
    const form = useForm({ lines: lines.map((l) => ({ id: l.id, counted_qty: l.counted === null ? String(l.system) : String(l.counted), touched: l.counted !== null, note: l.note ?? '', reason: l.reason ?? '' })) });
    // untouched rows go as null (= system at submit), never the prefilled number, so stock moving meanwhile makes no false difference
    form.transform((d) => ({
        lines: d.lines.map(({ id, counted_qty, touched, note }) => ({ id, counted_qty: touched && counted_qty !== '' ? counted_qty : null, note })),
        reasons: Object.fromEntries(d.lines.map((l) => [l.id, l.reason || null])), // the server drops it where the count matches
    }));
    const fresh = useRef(false); // an iPad tap collapses the selection after focus: select again on the pointer-up that follows
    const selectProps = (id: number) => ({
        onFocus: (e: React.FocusEvent<HTMLInputElement>) => {
            setActive(id);
            fresh.current = true;
            const el = e.currentTarget;
            requestAnimationFrame(() => document.activeElement === el && el.select()); // FormattedInput swaps to the raw value on focus; select() would steal focus back if it moved on
        },
        onBlur: () => {
            setActive(null);
            fresh.current = false;
            const row = state(id);
            const system = lines.find((l) => l.id === id)!.system;
            if (!row.touched) set(id, { counted_qty: String(system), reason: '' }); // emptied field: show the system quantity again
            else if (Number(row.counted_qty) === system) set(id, { reason: '' }); // cleared on leaving the field, not while typing through the system number
        },
        onPointerUp: (e: React.PointerEvent<HTMLInputElement>) => {
            if (fresh.current) {
                fresh.current = false;
                e.preventDefault();
                e.currentTarget.select();
            }
        },
    });
    const [tab, setTab] = useState('all');
    const [query, setQuery] = useState('');
    const compact = useCompact();
    const [active, setActive] = useState<number | null>(null);

    const state = (id: number) => form.data.lines.find((l) => l.id === id)!;
    const set = (id: number, patch: Partial<ReturnType<typeof state>>) => form.setData('lines', form.data.lines.map((l) => (l.id === id ? { ...l, ...patch } : l)));
    const done = (id: number) => state(id).touched;
    const counted = lines.filter((l) => done(l.id)).length;
    const shown = lines.filter((l) => (tab === 'all' || (tab === 'counted') === done(l.id)) && l.ingredient.toLowerCase().includes(query.toLowerCase()));
    const diff = (l: Line) => {
        const c = editable ? (state(l.id).touched ? state(l.id).counted_qty : '') : l.counted === null ? '' : String(l.counted);
        return c === '' || !Number.isFinite(Number(c)) ? 0 : Math.round((Number(c) - l.system) * 1000) / 1000;
    };
    const [label, tone] = STATUS[opname.status];
    const errors = form.errors as Record<string, string>;
    // One box for the table row and the card. A saved reason switched off since then stays listed.
    const reasonBox = (l: Line, className?: string) =>
        editable &&
        diff(l) !== 0 && (
            <>
                <Combobox
                    data-fidelity-hide // R14: the FigCraft count sheet has no reason box
                    aria-label={`Reason for ${l.ingredient}`}
                    aria-invalid={errors[`reasons.${l.id}`] ? true : undefined}
                    className={className}
                    placeholder="Why is it different?"
                    searchPlaceholder="Search reasons"
                    value={state(l.id).reason}
                    onValueChange={(v) => {
                        set(l.id, { reason: v });
                        form.clearErrors(`reasons.${l.id}` as never);
                    }}
                    options={(l.reason && !reasons.includes(l.reason) ? [...reasons, l.reason] : reasons).map((r) => ({ value: r, label: r }))}
                />
                {errors[`reasons.${l.id}`] && <p className="text-caption text-destructive">{errors[`reasons.${l.id}`]}</p>}
            </>
        );

    return (
        <>
            <Head title={`${opname.number} · ${opname.title}`} />
            <div className="pos-touch flex flex-1 flex-col gap-5 px-4 pb-4 md:px-0 md:pb-px">
                <div className="flex items-center gap-3">
                    <div className="flex min-w-0 flex-1 flex-col gap-1">
                        <h1 className="text-h1 text-foreground">
                            {opname.number} · {opname.title}
                        </h1>
                        <p className="text-body text-muted-foreground">
                            {editable ? 'Starts at the system quantity; change only what differs. · ' : ''}started {clock(opname.started_at)} by {opname.by}
                        </p>
                    </div>
                    {editable && (
                        <>
                            <Button variant="outline" loading={form.processing} onClick={() => form.put(`/stock-opname/${opname.id}`, { preserveScroll: true })}>
                                Save draft
                            </Button>
                            <Button loading={form.processing} onClick={() => form.post(`/stock-opname/${opname.id}/submit`, { preserveScroll: true })}>
                                <CheckIcon /> Submit count
                            </Button>
                        </>
                    )}
                </div>
                <div className="flex items-center gap-4 rounded-2xl bg-card px-5 py-4 shadow-e1">
                    <div className="flex w-[200px] shrink-0 flex-col">
                        <span className="text-h4 text-foreground">
                            {counted} of {lines.length} counted
                        </span>
                        <span className="text-caption text-muted-foreground">
                            {opname.scope} · {lines.length - counted} left
                        </span>
                    </div>
                    <div className="h-2 flex-1 rounded-full bg-secondary" role="progressbar" aria-label="Counted" aria-valuemin={0} aria-valuemax={lines.length} aria-valuenow={counted}>
                        <div className="h-2 rounded-full bg-primary" style={{ width: `${lines.length ? (counted / lines.length) * 100 : 0}%` }} />
                    </div>
                    <Badge tone={tone} size="md">
                        {label}
                    </Badge>
                </div>

                <div className="flex flex-1 flex-col gap-4 rounded-xl bg-card p-5 shadow-e1">
                    <div className="flex flex-wrap items-center gap-3">
                        <Tabs
                            label="Filter"
                            value={tab}
                            onValueChange={setTab}
                            items={[
                                { value: 'all', label: `All ${lines.length}` },
                                { value: 'open', label: `Not counted ${lines.length - counted}` },
                                { value: 'counted', label: `Counted ${counted}` },
                            ]}
                        />
                        <SearchBar value={query} onValueChange={setQuery} placeholder="Find ingredient..." className="ml-auto w-60 shadow-none" />
                    </div>
                    {errors.lines && <p className="text-body-sm text-destructive">{errors.lines}</p>}
                    {errors.opname && <p className="text-body-sm text-destructive">{errors.opname}</p>}
                    {compact && (
                        <ul className="flex flex-col gap-3" aria-label="Count lines">
                            {shown.map((l) => (
                                <li key={l.id} className={cn('flex flex-col gap-3 rounded-md border border-border p-3', active === l.id && 'bg-accent')}>
                                    <div className="flex items-baseline justify-between gap-2">
                                        <span className="flex flex-col">
                                            <span className="text-body-strong">{l.ingredient}</span>
                                            {l.hint && <span className="text-caption text-muted-foreground">{l.hint}</span>}
                                        </span>
                                        <span className="text-body-sm text-subtle-foreground">System {qty(l.system)} {l.unit}</span>
                                    </div>
                                    <div className="grid grid-cols-[1fr_auto] items-center gap-3">
                                        {editable ? (
                                            <FormattedInput
                                                aria-label={`Counted ${l.ingredient}`}
                                                className="text-body-strong placeholder:font-normal"
                                                value={state(l.id).counted_qty}
                                                format={qty}
                                                onValue={(v) => set(l.id, { counted_qty: v, touched: v !== '' })}
                                                {...selectProps(l.id)}
                                                error={errors[`lines.${form.data.lines.findIndex((x) => x.id === l.id)}.counted_qty`] ?? false}
                                            />
                                        ) : (
                                            <span className="text-body-strong">{l.counted === null ? '—' : qty(l.counted)}</span>
                                        )}
                                        <span className={`text-body-strong ${diff(l) > 0 ? 'text-success' : diff(l) < 0 ? 'text-destructive' : 'text-subtle-foreground'}`}>
                                            Difference {diff(l) === 0 ? '0' : signed(diff(l), qty)}
                                        </span>
                                    </div>
                                    {reasonBox(l)}
                                    {editable ? (
                                        <input
                                            aria-label={`Note for ${l.ingredient}`}
                                            maxLength={255}
                                            placeholder="Note"
                                            value={state(l.id).note}
                                            onChange={(e) => set(l.id, { note: e.target.value })}
                                            onFocus={() => setActive(l.id)}
                                            onBlur={() => setActive(null)}
                                            className="h-10 w-full rounded-md border border-border bg-card px-3 text-body outline-none focus-visible:border-ring"
                                        />
                                    ) : (
                                        l.note && <span className="text-caption text-muted-foreground">{l.note}</span>
                                    )}
                                </li>
                            ))}
                        </ul>
                    )}
                    {!compact && <div className="overflow-hidden rounded-md border border-border">
                        <Table style={minTableWidth(COLS, 160)} className="table-fixed border-separate border-spacing-0">
                            <colgroup>
                                {COLS.map((w, k) => (
                                    <col key={k} style={w ? { width: w } : undefined} />
                                ))}
                            </colgroup>
                            <TableHeader>
                                <TableRow>
                                    {['Ingredient', 'Unit', 'System', 'Counted', 'Difference', 'Note'].map((h) => (
                                        <TableHead key={h} className={cell}>
                                            {h}
                                        </TableHead>
                                    ))}
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {shown.map((l) => (
                                    <TableRow key={l.id} className={cn('h-14 border-t-0 [&>td]:border-b [&>td]:border-border', active === l.id ? 'bg-accent' : 'hover:bg-secondary')}>
                                        <TableCell className={cell}>
                                            <div className="flex flex-col">
                                                <span className="text-body-strong">{l.ingredient}</span>
                                                {l.hint && <span className="text-caption text-muted-foreground">{l.hint}</span>}
                                            </div>
                                        </TableCell>
                                        <TableCell className={`${cell} text-subtle-foreground`}>{l.unit}</TableCell>
                                        <TableCell className={`${cell} text-subtle-foreground`}>{qty(l.system)}</TableCell>
                                        <TableCell className={cell}>
                                            {editable ? (
                                                <FormattedInput
                                                    aria-label={`Counted ${l.ingredient}`}
                                                    className="h-9 w-[150px] text-body-strong placeholder:font-normal"
                                                    value={state(l.id).counted_qty}
                                                    format={qty}
                                                    onValue={(v) => set(l.id, { counted_qty: v, touched: v !== '' })}
                                                    {...selectProps(l.id)}
                                                    error={errors[`lines.${form.data.lines.findIndex((x) => x.id === l.id)}.counted_qty`] ?? false}
                                                />
                                            ) : (
                                                <span className="text-body-strong">{l.counted === null ? '—' : qty(l.counted)}</span>
                                            )}
                                        </TableCell>
                                        <TableCell className={`${cell} text-body-strong ${diff(l) > 0 ? 'text-success' : diff(l) < 0 ? 'text-destructive' : 'text-subtle-foreground'}`}>
                                            {diff(l) === 0 ? '0' : signed(diff(l), qty)}
                                        </TableCell>
                                        <TableCell className={cell}>
                                            {reasonBox(l, 'h-8 max-w-[224px]')}
                                            {editable ? (
                                                <input
                                                    aria-label={`Note for ${l.ingredient}`}
                                                    maxLength={255}
                                                    placeholder="—"
                                                    value={state(l.id).note}
                                                    onChange={(e) => set(l.id, { note: e.target.value })}
                                                    onFocus={() => setActive(l.id)}
                                                    onBlur={() => setActive(null)}
                                                    className="w-full bg-transparent text-caption text-muted-foreground outline-none placeholder:text-subtle-foreground focus-visible:text-foreground"
                                                />
                                            ) : (
                                                <span className="text-caption text-muted-foreground">{l.note || '—'}</span>
                                            )}
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    </div>}
                    <div className="flex items-center gap-3">
                        <p className="flex-1 text-caption text-muted-foreground">Count what is on the shelf in the base unit. Opened packs count too. Leave a note for anything unusual.</p>
                        {editable && (
                            <Button variant="ghost" size="sm" onClick={() => confirm(`Cancel ${opname.number}? Counted values are discarded.`) && router.post(`/stock-opname/${opname.id}/cancel`)}>
                                Cancel count
                            </Button>
                        )}
                    </div>
                </div>
            </div>
        </>
    );
}
