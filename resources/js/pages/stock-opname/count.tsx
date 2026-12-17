import { Head, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { CheckIcon } from '@/components/icons';
import { FormattedInput } from '@/components/maple/formatted-input';
import { SearchBar } from '@/components/maple/search-bar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { minTableWidth, Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Tabs } from '@/components/ui/tabs';
import { clock, qty, STATUS, type OpnameHead } from '@/lib/opname';
import { cn } from '@/lib/utils';

type Line = { id: number; ingredient: string; unit: string; hint: string | null; counted: number | null; note: string | null };

const cell = 'px-0! first:pl-4! last:pr-4!';

const COLS = [undefined, 170, 80, 190, 240, 56];

/** Blind count: the server sends no system quantity, so nothing here can show one. */
export default function Count({ opname, lines, editable }: { opname: OpnameHead; lines: Line[]; editable: boolean }) {
    const form = useForm({ lines: lines.map((l) => ({ id: l.id, counted_qty: l.counted === null ? '' : String(l.counted), note: l.note ?? '' })) });
    const [tab, setTab] = useState('all');
    const [query, setQuery] = useState('');
    const [active, setActive] = useState<number | null>(null);

    const state = (id: number) => form.data.lines.find((l) => l.id === id)!;
    const set = (id: number, patch: Partial<ReturnType<typeof state>>) => form.setData('lines', form.data.lines.map((l) => (l.id === id ? { ...l, ...patch } : l)));
    const done = (id: number) => state(id).counted_qty !== '';
    const counted = lines.filter((l) => done(l.id)).length;
    const shown = lines.filter((l) => (tab === 'all' || (tab === 'counted') === done(l.id)) && l.ingredient.toLowerCase().includes(query.toLowerCase()));
    const [label, tone] = STATUS[opname.status];
    const errors = form.errors as Record<string, string>;

    return (
        <>
            <Head title={`${opname.number} · ${opname.title}`} />
            <div className="flex flex-1 flex-col gap-5 px-4 pb-4 md:px-0 md:pb-px">
                <div className="flex items-center gap-3">
                    <div className="flex min-w-0 flex-1 flex-col gap-1">
                        <h1 className="text-h1 text-foreground">
                            {opname.number} · {opname.title}
                        </h1>
                        <p className="text-body text-muted-foreground">
                            {editable ? 'Blind count: system quantities stay hidden until you submit' : 'Counted values only: system quantities are for the approver'} · started {clock(opname.started_at)} by {opname.by}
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
                    <div className="overflow-hidden rounded-md border border-border">
                        <Table style={minTableWidth(COLS, 160)} className="table-fixed border-separate border-spacing-0">
                            <colgroup>
                                {COLS.map((w, k) => (
                                    <col key={k} style={w ? { width: w } : undefined} />
                                ))}
                            </colgroup>
                            <TableHeader>
                                <TableRow>
                                    {['Ingredient', 'Counted', 'Unit', 'Purchase unit', 'Note'].map((h) => (
                                        <TableHead key={h} className={cell}>
                                            {h}
                                        </TableHead>
                                    ))}
                                    <TableHead className={cell}>
                                        <span className="sr-only">Done</span>
                                    </TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {shown.map((l) => (
                                    <TableRow key={l.id} className={cn('h-14 border-t-0 [&>td]:border-b [&>td]:border-border', active === l.id ? 'bg-accent' : 'hover:bg-secondary')}>
                                        <TableCell className={`${cell} text-body-strong`}>{l.ingredient}</TableCell>
                                        <TableCell className={cell}>
                                            {editable ? (
                                                <FormattedInput
                                                    aria-label={`Counted ${l.ingredient}`}
                                                    className="h-9 w-[150px] text-body-strong placeholder:font-normal"
                                                    placeholder="Count"
                                                    value={state(l.id).counted_qty}
                                                    format={qty}
                                                    onValue={(v) => set(l.id, { counted_qty: v })}
                                                    onFocus={() => setActive(l.id)}
                                                    onBlur={() => setActive(null)}
                                                    error={errors[`lines.${form.data.lines.findIndex((x) => x.id === l.id)}.counted_qty`] ?? false}
                                                />
                                            ) : (
                                                <span className="text-body-strong">{l.counted === null ? '—' : qty(l.counted)}</span>
                                            )}
                                        </TableCell>
                                        <TableCell className={`${cell} text-subtle-foreground`}>{l.unit}</TableCell>
                                        <TableCell className={`${cell} text-caption text-muted-foreground`}>{l.hint ?? ''}</TableCell>
                                        <TableCell className={cell}>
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
                                        <TableCell className={`${cell} text-right`}>{done(l.id) && <CheckIcon size={16} className="ml-auto text-success" aria-label="Counted" />}</TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    </div>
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
