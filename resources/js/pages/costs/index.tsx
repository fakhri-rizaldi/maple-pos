import { Head, Link, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { CheckIcon, EditIcon, PlusIcon, TrashIcon } from '@/components/icons';
import { DeleteOrArchiveDialog } from '@/components/maple/delete-or-archive-dialog';
import { EmptyState } from '@/components/maple/empty-state';
import { IconButton } from '@/components/maple/icon-button';
import { SummaryCard } from '@/components/maple/summary-card';
import { PosSheet } from '@/components/pos/pos-panel';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { formatRupiah } from '@/lib/money';

type Cost = { id: number; name: string; category: string; monthly_amount: number; active_from: string; active_until: string | null };

const cell = 'px-0! first:pl-4! last:pr-4!';

export default function Costs({ costs, categories }: { costs: Cost[]; categories: Record<string, string> }) {
    const [editing, setEditing] = useState<Cost | 'new' | null>(null);
    const [deleting, setDeleting] = useState<Cost | null>(null);
    const today = new Date().toLocaleDateString('en-CA');
    const running = costs.filter((c) => c.active_from <= today && (!c.active_until || c.active_until >= today));

    return (
        <>
            <Head title="Operating costs" />
            <div className="pos-touch flex flex-1 flex-col gap-5 px-4 pb-4 md:px-0 md:pb-px">
                <div className="flex items-center gap-3">
                    <div className="flex min-w-0 flex-1 flex-col gap-1">
                        <h1 className="text-h1 text-foreground">Operating costs</h1>
                        <p className="text-body text-muted-foreground">Monthly costs outside recipes · rent, wages, electricity, gas</p>
                    </div>
                    <Button variant="outline" asChild><Link href="/reports/costs/shared">Shared ingredients</Link></Button>
                    <Button onClick={() => setEditing('new')}>
                        <PlusIcon /> Add cost
                    </Button>
                </div>
                <div className="grid grid-cols-2 gap-4 xl:grid-cols-4">
                    <SummaryCard label="Per month" value={formatRupiah(running.reduce((n, c) => n + c.monthly_amount, 0))} caption={`${running.length} running now`} />
                </div>
                <div className="flex flex-1 flex-col gap-4 rounded-xl bg-card p-5 shadow-e1">
                    {costs.length === 0 ? (
                        <EmptyState kind="no-data" title="No operating costs yet" description="Add rent, wages and other monthly costs." />
                    ) : (
                        <div className="overflow-hidden rounded-md border border-border">
                            <Table className="border-separate border-spacing-0">
                                <TableHeader>
                                    <TableRow>
                                        {['Cost', 'Category', 'Per month', 'From', 'Until'].map((h) => (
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
                                    {costs.map((c) => (
                                        <TableRow key={c.id} onOpen={() => setEditing(c)} className="h-14 border-t-0 hover:bg-secondary [&>td]:border-b [&>td]:border-border">
                                            <TableCell className={`${cell} text-body-strong`}>{c.name}</TableCell>
                                            <TableCell className={cell}>{categories[c.category] ?? c.category}</TableCell>
                                            <TableCell className={`${cell} tabular-nums`}>{formatRupiah(c.monthly_amount)}</TableCell>
                                            <TableCell className={`${cell} tabular-nums`}>{c.active_from}</TableCell>
                                            <TableCell className={`${cell} tabular-nums text-subtle-foreground`}>{c.active_until ?? 'Ongoing'}</TableCell>
                                            <TableCell className={`${cell} text-right`}>
                                                <IconButton variant="ghost" size="sm" className="text-muted-foreground" aria-label={`Edit ${c.name}`} icon={<EditIcon />} onClick={() => setEditing(c)} />
                                            </TableCell>
                                        </TableRow>
                                    ))}
                                </TableBody>
                            </Table>
                        </div>
                    )}
                </div>
            </div>
            {deleting && <DeleteOrArchiveDialog name={deleting.name} kind="operating cost" referenced={false} url={`/reports/costs/${deleting.id}`} onClose={() => setDeleting(null)} />}
            {editing && (
                <CostSheet
                    key={editing === 'new' ? 'new' : editing.id}
                    cost={editing === 'new' ? null : editing}
                    categories={categories}
                    onDelete={(c) => (setEditing(null), setDeleting(c))}
                    onClose={() => setEditing(null)}
                />
            )}
        </>
    );
}

function CostSheet({ cost, categories, onDelete, onClose }: { cost: Cost | null; categories: Record<string, string>; onDelete: (c: Cost) => void; onClose: () => void }) {
    const form = useForm({
        name: cost?.name ?? '',
        category: cost?.category ?? Object.keys(categories)[0],
        monthly_amount: cost?.monthly_amount ?? 0,
        active_from: cost?.active_from ?? new Date().toLocaleDateString('en-CA'),
        active_until: cost?.active_until ?? '',
    });

    return (
        <PosSheet open onOpenChange={(o) => !o && onClose()} width={480} title={cost ? 'Edit operating cost' : 'Add operating cost'} subtitle="Spread over the month in the cost breakdown">
            <form
                className="flex flex-1 flex-col gap-5"
                onSubmit={(e) => {
                    e.preventDefault();
                    const options = { preserveScroll: true, onSuccess: onClose };
                    form.transform((d) => ({ ...d, active_until: d.active_until || null }));
                    if (cost) form.put(`/reports/costs/${cost.id}`, options);
                    else form.post('/reports/costs', options);
                }}
            >
                <div className="flex flex-col gap-4">
                    <Input label="Name" value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} error={form.errors.name} />
                    <div className="flex flex-col gap-1.5">
                        <span className="text-body-strong">Category</span>
                        <Select value={form.data.category} onValueChange={(v) => form.setData('category', v)}>
                            <SelectTrigger aria-label="Category">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                {Object.entries(categories).map(([k, label]) => (
                                    <SelectItem key={k} value={k}>
                                        {label}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        {form.errors.category && <span className="text-caption text-destructive">{form.errors.category}</span>}
                    </div>
                    <Input
                        label="Amount per month"
                        inputMode="numeric"
                        placeholder="Rp 0"
                        value={form.data.monthly_amount ? formatRupiah(form.data.monthly_amount) : ''}
                        onChange={(e) => form.setData('monthly_amount', Number(e.target.value.replace(/\D/g, '')))}
                        error={form.errors.monthly_amount}
                    />
                    <div className="flex gap-3">
                        <div className="flex-1">
                            <Input label="Active from" type="date" value={form.data.active_from} onChange={(e) => form.setData('active_from', e.target.value)} error={form.errors.active_from} />
                        </div>
                        <div className="flex-1">
                            <Input label="Active until (optional)" type="date" min={form.data.active_from || undefined} value={form.data.active_until} onChange={(e) => form.setData('active_until', e.target.value)} error={form.errors.active_until} />
                        </div>
                    </div>
                </div>
                <div className="mt-auto flex items-center justify-end gap-2.5">
                    {cost && (
                        <Button type="button" variant="ghost" className="mr-auto" onClick={() => onDelete(cost)}>
                            <TrashIcon /> Delete
                        </Button>
                    )}
                    <Button type="button" variant="secondary" onClick={onClose}>
                        Cancel
                    </Button>
                    <Button type="submit" loading={form.processing}>
                        <CheckIcon /> {cost ? 'Save changes' : 'Add cost'}
                    </Button>
                </div>
            </form>
        </PosSheet>
    );
}
