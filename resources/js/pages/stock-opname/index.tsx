import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { PlusIcon } from '@/components/icons';
import { EmptyState } from '@/components/maple/empty-state';
import { SummaryCard } from '@/components/maple/summary-card';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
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

const cell = 'px-0! first:pl-4! last:pr-4!';
const RANGES = { '90': 'Last 3 months', '30': 'Last 30 days', all: 'All time' };

export default function StockOpname({ opnames, stats, can_start, open_id }: { opnames: Row[]; stats: Stats; can_start: boolean; open_id: number | null }) {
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
                        <Button
                            loading={starting}
                            onClick={() => (open_id ? router.visit(`/stock-opname/${open_id}`) : router.post('/stock-opname', { scope: 'all' }, { onStart: () => setStarting(true), onFinish: () => setStarting(false) }))}
                        >
                            <PlusIcon /> {open_id ? 'Continue count' : 'Start count'}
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
                                        <TableRow key={o.id} className="h-[60px] border-t-0 hover:bg-secondary [&>td]:border-b [&>td]:border-border" onOpen={() => router.visit(`/stock-opname/${o.id}`)}>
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
        </>
    );
}
