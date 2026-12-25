import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { TrashIcon } from '@/components/icons';
import { EmptyState } from '@/components/maple/empty-state';
import { IconButton } from '@/components/maple/icon-button';
import { PosDialog } from '@/components/pos/pos-panel';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { formatRupiah } from '@/lib/money';

type Cycle = { id: number; from: string; to: string; cost: number; portions: number; per_portion: number | null; by: string; early: boolean };
type Current = { id: number; from: string; cost: number; by: string };
type Shared = { id: number; name: string; unit: string; batch_qty: number; per_portion: { amount: number; cycles: number }; current: Current | null; cycles: Cycle[] };
type Row = { id: number; from: string; to: string | null; cost: number; portions: number | null; per_portion: number | null; by: string; early: boolean };

const cell = 'px-0! first:pl-4! last:pr-4!';
const day = (iso: string) => new Date(iso).toLocaleString('en-GB', { timeZone: 'Asia/Jakarta', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });

export default function CostsShared({ ingredients }: { ingredients: Shared[] }) {
    const [deleting, setDeleting] = useState<{ row: Row; i: Shared } | null>(null);
    const [busy, setBusy] = useState(false);

    return (
        <>
            <Head title="Shared ingredients" />
            <div className="pos-touch flex flex-1 flex-col gap-5 px-4 pb-4 md:px-0 md:pb-px">
                <div className="flex flex-col gap-1">
                    <h1 className="text-h1 text-foreground">Shared ingredients</h1>
                    <p className="text-body text-muted-foreground">
                        Cost per replacement cycle · <Link href="/operating-costs" className="text-primary hover:underline">Operating costs</Link>
                    </p>
                </div>
                {ingredients.length === 0 && (
                    <div className="rounded-xl bg-card p-5 shadow-e1">
                        <EmptyState kind="no-data" title="No shared ingredients" description="Mark an ingredient as shared in its settings, e.g. frying oil." />
                    </div>
                )}
                {ingredients.map((i) => (
                    <div key={i.id} className="flex flex-col gap-4 rounded-xl bg-card p-5 shadow-e1">
                        <div className="flex items-baseline gap-3">
                            <h2 className="text-h3">{i.name}</h2>
                            <p className="text-body text-muted-foreground">{i.per_portion.cycles ? `${formatRupiah(i.per_portion.amount)} per portion · last ${i.per_portion.cycles} cycles` : 'No completed cycle yet'}</p>
                        </div>
                        {(i.current || i.cycles.length > 0) && (
                            <div className="overflow-hidden rounded-md border border-border">
                                <Table className="border-separate border-spacing-0">
                                    <TableHeader>
                                        <TableRow>
                                            {['Cycle', 'By', 'Cost', 'Portions', 'Per portion'].map((h) => <TableHead key={h} className={cell}>{h}</TableHead>)}
                                            <TableHead className={cell}><span className="sr-only">Actions</span></TableHead>
                                        </TableRow>
                                    </TableHeader>
                                    <TableBody>
                                        {(i.current ? [{ ...i.current, to: null, portions: null, per_portion: null, early: false } as Row, ...i.cycles] : (i.cycles as Row[])).map((c) => (
                                            <TableRow key={c.id}>
                                                <TableCell className={cell}>
                                                    {day(c.from)} → {c.to ? day(c.to) : 'now'} {c.early && <Badge tone="warning">Early</Badge>}
                                                </TableCell>
                                                <TableCell className={cell}>{c.by}</TableCell>
                                                <TableCell className={cell}>{formatRupiah(c.cost)}</TableCell>
                                                <TableCell className={cell}>{c.portions ?? '—'}</TableCell>
                                                <TableCell className={cell}>{c.per_portion === null ? '—' : formatRupiah(c.per_portion)}</TableCell>
                                                <TableCell className={`${cell} text-right`}>
                                                    <IconButton variant="ghost" size="sm" aria-label={`Delete cycle ${day(c.from)}`} icon={<TrashIcon />} onClick={() => setDeleting({ row: c, i })} />
                                                </TableCell>
                                            </TableRow>
                                        ))}
                                    </TableBody>
                                </Table>
                            </div>
                        )}
                    </div>
                ))}
            </div>
            {deleting && (
                <PosDialog onOpenChange={(o) => !o && setDeleting(null)} width={440} title={`Remove the replacement of ${day(deleting.row.from)}?`} subtitle={`Adds ${deleting.i.batch_qty.toLocaleString('id-ID')} ${deleting.i.unit} back to stock and merges this cycle into the previous one.`}>
                    <div className="flex justify-end gap-2">
                        <Button variant="outline" onClick={() => setDeleting(null)}>Cancel</Button>
                        <Button variant="destructive" loading={busy} onClick={() => router.delete(`/shared-replacements/${deleting.row.id}`, { preserveScroll: true, onStart: () => setBusy(true), onFinish: () => { setBusy(false); setDeleting(null); } })}>Remove replacement</Button>
                    </div>
                </PosDialog>
            )}
        </>
    );
}
