import { Head, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { CheckIcon, LoaderIcon } from '@/components/icons';
import { SummaryCard } from '@/components/maple/summary-card';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { minTableWidth, Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Tabs } from '@/components/ui/tabs';
import { formatRupiah } from '@/lib/money';
import { qty, signed, STATUS, type OpnameHead } from '@/lib/opname';

type Line = { id: number; ingredient: string; unit: string; system: number; counted: number | null; difference: number; value: number; left_empty: boolean; reason: string | null; note: string | null };
type Stats = { items: number; left_empty: number; differences: number; net: number; stock_value: number; accuracy: number };

const cell = 'px-0! first:pl-4! last:pr-4!';
const ZONE = 'Asia/Jakarta';
const stamp = (iso: string) => new Date(iso).toLocaleString('en-GB', { timeZone: ZONE, weekday: 'short', day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }).replace(/^(\w+) /, '$1, ').replace(/(\d{4}),? /, '$1, ');
const tone = (n: number) => (n < 0 ? 'text-destructive' : 'text-success');

const COLS = [undefined, 120, 120, 120, 120, 276];

export default function Review({ opname, lines, stats, reasons }: { opname: OpnameHead; lines: Line[]; stats: Stats; reasons: string[] }) {
    const pending = opname.status === 'submitted';
    const [tab, setTab] = useState('diff');
    const form = useForm({ reasons: Object.fromEntries(lines.filter((l) => l.reason).map((l) => [l.id, l.reason as string])) as Record<number, string> });
    const errors = form.errors as Record<string, string>;
    const shown = lines.filter((l) => tab === 'all' || l.difference !== 0);
    const [label, badge] = STATUS[opname.status];
    const when = opname.posted_at ?? opname.submitted_at;
    // One select for the table row and the phone card, so both write the same form state.
    const reasonSelect = (l: Line, className: string, size?: 'sm') => (
        <Select value={form.data.reasons[l.id] ?? ''} onValueChange={(v) => form.setData('reasons', { ...form.data.reasons, [l.id]: v })}>
            <SelectTrigger size={size} className={className} aria-label={`Reason for ${l.ingredient}`} aria-invalid={errors[`reasons.${l.id}`] ? true : undefined}>
                <SelectValue placeholder="Pick a reason" />
            </SelectTrigger>
            <SelectContent>
                {(l.reason && !reasons.includes(l.reason) ? [...reasons, l.reason] : reasons).map((r) => (
                    <SelectItem key={r} value={r}>
                        {r}
                    </SelectItem>
                ))}
            </SelectContent>
        </Select>
    );

    return (
        <>
            <Head title={`${opname.number} · ${opname.title}`} />
            <div className={`flex flex-1 flex-col gap-5 px-4 pb-4 md:px-0 md:pb-px ${pending ? 'max-md:pb-28' : ''}`}>
                <div className="flex items-center gap-3">
                    <div className="flex min-w-0 flex-1 flex-col gap-1">
                        <h1 className="text-h1 text-foreground">
                            {opname.number} · {opname.title}
                        </h1>
                        <p className="text-body text-muted-foreground">
                            Counted by {opname.by}
                            {when && ` · ${stamp(when)}`} · {pending ? 'waiting for approval' : label.toLowerCase()}
                        </p>
                    </div>
                    {pending ? (
                        // Below md the actions are a fixed bottom bar; from md they flow into the header row as before.
                        <div className="flex gap-3 max-md:gap-2 max-md:fixed max-md:inset-x-0 max-md:bottom-0 max-md:z-20 max-md:bg-card max-md:p-3 max-md:pb-[max(0.75rem,env(safe-area-inset-bottom))] max-md:border-t max-md:border-border md:contents">
                            <Button className="max-md:min-w-0 max-md:flex-1 max-md:px-3" variant="outline" onClick={() => confirm(`Send ${opname.number} back to the counter for a recount?`) && router.post(`/stock-opname/${opname.id}/reject`)}>
                                <LoaderIcon className="max-md:hidden" /> Recount items
                            </Button>
                            <Button className="max-md:min-w-0 max-md:flex-1 max-md:px-3" loading={form.processing} onClick={() => form.post(`/stock-opname/${opname.id}/approve`, { preserveScroll: true })}>
                                <CheckIcon className="max-md:hidden" /> Approve and post
                            </Button>
                        </div>
                    ) : (
                        <Badge tone={badge} size="md">
                            {label}
                        </Badge>
                    )}
                </div>
                <div className="grid grid-cols-2 gap-4 xl:grid-cols-4">
                    <SummaryCard label="Items counted" value={stats.items} caption="all ingredients" />
                    <SummaryCard label="With difference" value={stats.differences} caption={`${stats.items - stats.differences} match the system`} tone="warning" />
                    <SummaryCard label="Net difference" value={signed(stats.net, formatRupiah)} caption="at average cost" tone={stats.net < 0 ? 'destructive' : stats.net > 0 ? 'success' : undefined} />
                    <SummaryCard label="Accuracy" value={`${stats.accuracy.toLocaleString('id-ID', { maximumFractionDigits: 2 })}%`} caption={`of stock value ${formatRupiah(stats.stock_value)}`} tone="success" />
                </div>

                <div className="flex flex-1 flex-col gap-4 rounded-xl bg-card p-5 shadow-e1">
                    <div className="flex flex-wrap items-center gap-3">
                        <Tabs
                            label="Filter"
                            value={tab}
                            onValueChange={setTab}
                            items={[
                                { value: 'diff', label: `With difference ${stats.differences}` },
                                { value: 'all', label: `All ${stats.items}` },
                            ]}
                        />
                        <p className="ml-auto text-body-sm text-muted-foreground">
                            {stats.items - stats.left_empty} counted, {stats.left_empty} confirmed as system
                        </p>
                    </div>
                    {Object.values(errors).length > 0 && <p className="text-body-sm text-destructive">{errors.opname ?? 'Pick a reason for every difference.'}</p>}
                    <ul className="flex flex-col gap-3 md:hidden" aria-label="Count lines">
                        {shown.map((l) => (
                            <li key={l.id} className="flex flex-col gap-2 rounded-md border border-border p-3">
                                <div className="flex items-baseline justify-between gap-2">
                                    <span className="text-body-strong">{l.ingredient}</span>
                                    {l.left_empty && <Badge tone="neutral">As system</Badge>}
                                </div>
                                <p className="text-body-sm text-subtle-foreground">
                                    System {qty(l.system)} {l.unit} → Counted {l.counted === null ? '—' : `${qty(l.counted)} ${l.unit}`}
                                </p>
                                <p className={`text-body-strong ${l.difference === 0 ? 'text-subtle-foreground' : tone(l.difference)}`}>
                                    Difference {l.difference === 0 ? '—' : `${signed(l.difference, qty)} ${l.unit} · ${signed(l.value, formatRupiah)}`}
                                </p>
                                {l.difference !== 0 && (pending ? reasonSelect(l, 'w-full') : <p className="text-body-sm">{l.reason ?? '—'}</p>)}
                                {l.note && <p className="text-body-sm text-muted-foreground">{l.note}</p>}
                            </li>
                        ))}
                    </ul>
                    <div className="overflow-hidden rounded-md border border-border max-md:hidden">
                        <Table style={minTableWidth(COLS, 160)} className="table-fixed border-separate border-spacing-0">
                            <colgroup>
                                {COLS.map((w, k) => (
                                    <col key={k} style={w ? { width: w } : undefined} />
                                ))}
                            </colgroup>
                            <TableHeader>
                                <TableRow>
                                    {['Ingredient', 'System', 'Counted', 'Difference', 'Value', 'Reason'].map((h) => (
                                        <TableHead key={h} className={cell}>
                                            {h}
                                        </TableHead>
                                    ))}
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {shown.map((l) => (
                                    <TableRow key={l.id} className="h-[60px] border-t-0 [&>td]:border-b [&>td]:border-border">
                                        <TableCell className={`${cell} text-body-strong`}>{l.ingredient}</TableCell>
                                        <TableCell className={`${cell} text-subtle-foreground`}>
                                            {qty(l.system)} {l.unit}
                                        </TableCell>
                                        <TableCell className={`${cell} text-body-strong`}>
                                            {l.counted === null ? '—' : `${qty(l.counted)} ${l.unit}`}
                                            {l.left_empty && (
                                                <Badge tone="neutral" className="ml-2 align-middle">
                                                    As system
                                                </Badge>
                                            )}
                                        </TableCell>
                                        <TableCell className={`${cell} text-body-strong ${l.difference === 0 ? 'text-subtle-foreground' : tone(l.difference)}`}>
                                            {l.difference === 0 ? '—' : `${signed(l.difference, qty)} ${l.unit}`}
                                        </TableCell>
                                        <TableCell className={`${cell} ${l.value === 0 ? 'text-subtle-foreground' : tone(l.value)}`}>{l.value === 0 ? '—' : signed(l.value, formatRupiah)}</TableCell>
                                        <TableCell className={cell}>
                                            {l.difference === 0 ? (
                                                <span className="text-subtle-foreground">—</span>
                                            ) : pending ? (
                                                reasonSelect(l, 'w-auto max-w-[240px]', 'sm')
                                            ) : (
                                                <span>{l.reason ?? '—'}</span>
                                            )}
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    </div>
                    <p className="text-caption text-muted-foreground">
                        Approve and post writes one Opname adjustment per item to Stock History and sets stock to the counted quantity. Average cost does not change. Every difference needs a reason.
                    </p>
                </div>
            </div>
        </>
    );
}
