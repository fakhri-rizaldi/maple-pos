import { Head, Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { PlusIcon } from '@/components/icons';
import { EmptyState } from '@/components/maple/empty-state';
import { SummaryCard } from '@/components/maple/summary-card';
import { PosDialog } from '@/components/pos/pos-panel';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Tabs } from '@/components/ui/tabs';
import { formatRupiah } from '@/lib/money';
import { dayName, qty, signed, STATUS, when, type OpnameStatus } from '@/lib/opname';

type Row = { id: number; number: string; title: string; scope: string; at: string; by: string; status: OpnameStatus; lines: number; counted: number; differences: number | null; net: number | null };
type Stats = {
    last: { number: string; at: string; status: OpnameStatus } | null;
    net: number;
    counts: number;
    accuracy: number | null;
    missed: { name: string; qty: number; unit: string; reason: string | null } | null;
};
type Ingredient = { id: number; name: string; category: string | null };

const cell = 'px-0! first:pl-4! last:pr-4!';
const RANGES = { '90': 'Last 3 months', '30': 'Last 30 days', all: 'All time' };

export default function StockOpname({ opnames, stats, can_start, ingredients, categories }: { opnames: Row[]; stats: Stats; can_start: boolean; ingredients: Ingredient[]; categories: string[] }) {
    const [tab, setTab] = useState('all');
    const [range, setRange] = useState('90');
    const [starting, setStarting] = useState(false);

    const inRange = opnames.filter((o) => range === 'all' || Date.now() - new Date(o.at).getTime() < Number(range) * 86_400_000);
    const n = (s: OpnameStatus) => inRange.filter((o) => o.status === s).length;
    const shown = inRange.filter((o) => tab === 'all' || o.status === tab);

    return (
        <>
            <Head title="Stock Opname" />
            <div className="flex flex-1 flex-col gap-5 px-4 pb-4 md:px-0 md:pb-px">
                <div className="flex items-center gap-3">
                    <div className="flex min-w-0 flex-1 flex-col gap-1">
                        <h1 className="text-h1 text-foreground">Stock Opname</h1>
                        <p className="text-body text-muted-foreground">Count physical stock and correct the system · posted counts go to Stock History</p>
                    </div>
                    {can_start && (
                        <Button onClick={() => setStarting(true)}>
                            <PlusIcon /> Start count
                        </Button>
                    )}
                </div>
                <div className="grid grid-cols-2 gap-4 xl:grid-cols-4">
                    <SummaryCard
                        label="Last count"
                        value={stats.last ? dayName(stats.last.at) : '—'}
                        caption={stats.last ? `${stats.last.number} · ${STATUS[stats.last.status][0].toLowerCase()}` : 'No counts yet'}
                    />
                    <SummaryCard
                        label="Net difference this month"
                        value={signed(stats.net, formatRupiah)}
                        caption={`across ${stats.counts} posted ${stats.counts === 1 ? 'count' : 'counts'}`}
                        tone={stats.net < 0 ? 'destructive' : stats.net > 0 ? 'success' : undefined}
                    />
                    <SummaryCard label="Accuracy" value={stats.accuracy === null ? '—' : `${stats.accuracy.toLocaleString('id-ID', { maximumFractionDigits: 2 })}%`} caption="counted vs system value" tone="success" />
                    <SummaryCard
                        label="Most missed"
                        value={stats.missed?.name ?? '—'}
                        caption={stats.missed ? `${signed(stats.missed.qty, qty)} ${stats.missed.unit} this month${stats.missed.reason ? ` · ${stats.missed.reason.toLowerCase()}` : ''}` : 'Nothing missing this month'}
                    />
                </div>

                <div className="flex flex-1 flex-col gap-4 rounded-xl bg-card p-5 shadow-e1">
                    <div className="flex flex-wrap items-center gap-3">
                        <Tabs
                            label="Status"
                            value={tab}
                            onValueChange={setTab}
                            items={[
                                { value: 'all', label: `All ${inRange.length}` },
                                { value: 'counting', label: `In progress ${n('counting')}` },
                                { value: 'submitted', label: `Waiting approval ${n('submitted')}` },
                                { value: 'posted', label: `Posted ${n('posted')}` },
                            ]}
                        />
                        <div className="ml-auto">
                            <Select value={range} onValueChange={setRange}>
                                <SelectTrigger className="w-auto" aria-label="Period">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    {Object.entries(RANGES).map(([v, l]) => (
                                        <SelectItem key={v} value={v}>
                                            {l}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </div>
                    </div>
                    {shown.length === 0 ? (
                        <EmptyState
                            kind={opnames.length ? 'no-results' : 'no-data'}
                            title={opnames.length ? 'No counts match' : 'No counts yet'}
                            description={opnames.length ? 'Try another tab or period.' : 'Start the first count to compare the shelf with the system.'}
                        />
                    ) : (
                        <div className="overflow-hidden rounded-md border border-border">
                            <Table className="table-fixed border-separate border-spacing-0">
                                <colgroup>
                                    {[231, 160, 170, 150, 120, 120, 156].map((w, k) => (
                                        <col key={k} style={{ width: w }} />
                                    ))}
                                </colgroup>
                                <TableHeader>
                                    <TableRow>
                                        {['Count', 'Date', 'Scope', 'Counted by', 'Differences', 'Net difference', 'Status'].map((h) => (
                                            <TableHead key={h} className={cell}>
                                                {h}
                                            </TableHead>
                                        ))}
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {shown.map((o) => (
                                        <TableRow key={o.id} className="h-[60px] cursor-pointer border-t-0 hover:bg-secondary [&>td]:border-b [&>td]:border-border" onClick={() => router.visit(`/stock-opname/${o.id}`)}>
                                            <TableCell className={cell}>
                                                <Link href={`/stock-opname/${o.id}`} className="flex flex-col">
                                                    <span className="text-body-strong">{o.number}</span>
                                                    <span className="text-caption text-muted-foreground">{o.title}</span>
                                                </Link>
                                            </TableCell>
                                            <TableCell className={cell}>{when(o.at)}</TableCell>
                                            <TableCell className={`${cell} text-subtle-foreground`}>{o.scope}</TableCell>
                                            <TableCell className={cell}>{o.by}</TableCell>
                                            <TableCell className={`${cell} text-subtle-foreground`}>
                                                {o.differences === null ? `${o.counted} of ${o.lines} counted` : `${o.differences} of ${o.lines}`}
                                            </TableCell>
                                            <TableCell className={`${cell} text-body-strong ${o.net === null || o.net === 0 ? 'text-subtle-foreground' : o.net < 0 ? 'text-destructive' : 'text-success'}`}>
                                                {o.net === null ? '—' : signed(o.net, formatRupiah)}
                                            </TableCell>
                                            <TableCell className={cell}>
                                                <Badge tone={STATUS[o.status][1]}>{STATUS[o.status][0]}</Badge>
                                            </TableCell>
                                        </TableRow>
                                    ))}
                                </TableBody>
                            </Table>
                        </div>
                    )}
                    <p className="text-caption text-muted-foreground">
                        Kitchen staff count (permission Stock Opname); the Owner approves before anything changes. Sales keep running during a count: stock moves after the start are added to the system quantity.
                    </p>
                </div>
            </div>
            {starting && <StartDialog ingredients={ingredients} categories={categories} onClose={() => setStarting(false)} />}
        </>
    );
}

function StartDialog({ ingredients, categories, onClose }: { ingredients: Ingredient[]; categories: string[]; onClose: () => void }) {
    const form = useForm({ title: '', scope: 'all', category: '', ingredient_ids: [] as number[] });
    const toggle = (id: number, on: boolean) => form.setData('ingredient_ids', on ? [...form.data.ingredient_ids, id] : form.data.ingredient_ids.filter((x) => x !== id));
    const err = form.errors as Record<string, string>;

    return (
        <PosDialog onOpenChange={(o) => !o && onClose()} title="Start count" subtitle="Everything in the count is counted blind: the system quantity stays hidden" width={520}>
            <form
                className="flex flex-col gap-5"
                onSubmit={(e) => {
                    e.preventDefault();
                    form.post('/stock-opname');
                }}
            >
                <Input label="Name (optional)" placeholder="Weekly kitchen count" value={form.data.title} onChange={(e) => form.setData('title', e.target.value)} error={err.title} />
                <Field id="opname-scope" label="What to count" error={err.category || err.ingredient_ids}>
                    <Select value={form.data.scope} onValueChange={(v) => form.setData('scope', v)}>
                        <SelectTrigger id="opname-scope">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="all">All ingredients</SelectItem>
                            <SelectItem value="category">One category</SelectItem>
                            <SelectItem value="items">Chosen items</SelectItem>
                        </SelectContent>
                    </Select>
                </Field>
                {form.data.scope === 'category' && (
                    <Field id="opname-category" label="Category">
                        <Select value={form.data.category} onValueChange={(v) => form.setData('category', v)}>
                            <SelectTrigger id="opname-category">
                                <SelectValue placeholder="Select…" />
                            </SelectTrigger>
                            <SelectContent>
                                {categories.map((c) => (
                                    <SelectItem key={c} value={c}>
                                        {c}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </Field>
                )}
                {form.data.scope === 'items' && (
                    <div role="group" aria-label="Ingredients" className="flex max-h-60 flex-col gap-2 overflow-y-auto rounded-xl border border-border p-3">
                        {ingredients.map((i) => (
                            <Checkbox key={i.id} label={i.name} checked={form.data.ingredient_ids.includes(i.id)} onCheckedChange={(v) => toggle(i.id, v === true)} />
                        ))}
                    </div>
                )}
                <div className="flex items-center justify-end gap-2.5">
                    <Button type="button" variant="secondary" onClick={onClose}>
                        Cancel
                    </Button>
                    <Button type="submit" loading={form.processing}>
                        Start count
                    </Button>
                </div>
            </form>
        </PosDialog>
    );
}
