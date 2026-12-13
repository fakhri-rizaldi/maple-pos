import { Head, Link, router, useForm } from '@inertiajs/react';
import { EditIcon, PlusIcon, PrinterIcon } from '@/components/icons';
import { RefreshCw } from 'lucide-react';
import { useState } from 'react';
import { EmptyState } from '@/components/maple/empty-state';
import { PageHeader } from '@/components/maple/page-header';
import { QrCode } from '@/components/maple/qr-code';
import { StatCard } from '@/components/maple/stat-card';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Switch } from '@/components/ui/switch';
import { Tabs } from '@/components/ui/tabs';
import { cn } from '@/lib/utils';

type Row = { id: number; name: string; area: string; seats: number; is_active: boolean; has_open_bill: boolean; qr_url: string };

export default function Tables({ tables }: { tables: Row[] }) {
    const [area, setArea] = useState('all');
    const [editing, setEditing] = useState<Row | 'new' | null>(null);

    const areas = [...new Set(tables.map((t) => t.area))];
    const active = tables.filter((t) => t.is_active);
    const shown = tables.filter((t) => area === 'all' || t.area === area);

    return (
        <>
            <Head title="Tables" />
            <div className="flex flex-col gap-5 p-4 md:p-6">
                <PageHeader
                    title="Tables"
                    subtitle="Each table has its own QR code: guests scan it to order and the order lands on that table"
                    actions={
                        <>
                            <Button variant="outline" asChild>
                                <Link href="/tables/print">
                                    <PrinterIcon /> Print all QR
                                </Link>
                            </Button>
                            <Button onClick={() => setEditing('new')}>
                                <PlusIcon /> Add table
                            </Button>
                        </>
                    }
                />
                <div className="grid grid-cols-2 gap-3 xl:grid-cols-4">
                    <StatCard label="Tables" value={tables.length} helper={`${active.length} active · ${areas.length} areas`} />
                    <StatCard label="Seats" value={active.reduce((n, t) => n + t.seats, 0)} helper="in active tables" />
                    <StatCard label="Open bills now" value={tables.filter((t) => t.has_open_bill).length} helper="tables in use" />
                </div>

                <div className="flex flex-col gap-4 rounded-xl bg-card p-5 shadow-e1">
                    <Tabs
                        label="Area"
                        value={area}
                        onValueChange={setArea}
                        items={[
                            { value: 'all', label: `All ${tables.length}` },
                            ...areas.map((a) => ({ value: a, label: `${a} ${tables.filter((t) => t.area === a).length}` })),
                        ]}
                    />
                    {shown.length === 0 ? (
                        <EmptyState kind="no-data" title="No tables yet" description="Add your tables to print their QR codes." />
                    ) : (
                        <div className="grid grid-cols-2 gap-4 md:grid-cols-3 xl:grid-cols-6">
                            {shown.map((t) => (
                                <div key={t.id} className={cn('flex flex-col gap-3 rounded-2xl border border-border bg-card p-4', !t.is_active && 'opacity-55')}>
                                    <div className="flex items-center gap-2">
                                        <h3 className="flex-1 text-h3 font-semibold">{t.name}</h3>
                                        <Badge tone={!t.is_active ? 'neutral' : t.has_open_bill ? 'warning' : 'success'}>
                                            {!t.is_active ? 'Inactive' : t.has_open_bill ? 'Open bill' : 'Free'}
                                        </Badge>
                                    </div>
                                    <QrCode value={t.qr_url} size={96} className="self-center" />
                                    <div className="text-body">
                                        {t.seats} seats · {t.area}
                                    </div>
                                    <div className="flex items-center">
                                        <Button variant="ghost" size="sm" asChild>
                                            <Link href={`/tables/print?table=${t.id}`}>
                                                <PrinterIcon /> Print QR
                                            </Link>
                                        </Button>
                                        <Button variant="ghost" size="icon" className="ml-auto" aria-label={`Edit ${t.name}`} onClick={() => setEditing(t)}>
                                            <EditIcon />
                                        </Button>
                                    </div>
                                </div>
                            ))}
                        </div>
                    )}
                </div>
            </div>

            {editing && <TableSheet key={editing === 'new' ? 'new' : editing.id} table={editing === 'new' ? null : editing} areas={areas} onClose={() => setEditing(null)} />}
        </>
    );
}

function TableSheet({ table, areas, onClose }: { table: Row | null; areas: string[]; onClose: () => void }) {
    const form = useForm({ name: table?.name ?? '', area: table?.area ?? areas[0] ?? '', seats: table?.seats ?? 4, is_active: table?.is_active ?? true });
    const [error, setError] = useState('');
    // The server refuses (422) while a bill is open; show its message in the sheet.
    const onError = (e: Record<string, string>) => setError(e.table ?? '');

    return (
        <Sheet open onOpenChange={(o) => !o && onClose()}>
            <SheetContent>
                <SheetHeader>
                    <SheetTitle>{table ? `Edit ${table.name}` : 'Add table'}</SheetTitle>
                    <SheetDescription>{table ? 'Name, area, seats and QR code' : 'A QR code is generated automatically'}</SheetDescription>
                </SheetHeader>
                <form
                    className="flex flex-1 flex-col gap-4 overflow-y-auto px-4 pb-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        setError('');
                        const options = { preserveScroll: true, onSuccess: onClose, onError };
                        if (table) form.put(`/tables/${table.id}`, options);
                        else form.post('/tables', options);
                    }}
                >
                    <Input label="Table name" value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} error={form.errors.name} />
                    <datalist id="table-areas">
                        {areas.map((a) => (
                            <option key={a} value={a} />
                        ))}
                    </datalist>
                    <Input label="Area" list="table-areas" value={form.data.area} onChange={(e) => form.setData('area', e.target.value)} error={form.errors.area} />
                    <Input
                        label="Seats"
                        type="number"
                        min={1}
                        value={form.data.seats}
                        onChange={(e) => form.setData('seats', e.target.value as unknown as number)}
                        error={form.errors.seats}
                    />
                    {table && (
                        <>
                            <div className="flex items-center gap-3 rounded-lg border border-border px-4 py-3">
                                <div className="flex-1 font-medium">Active</div>
                                <Switch aria-label="Active" checked={form.data.is_active} onCheckedChange={(v) => form.setData('is_active', v)} />
                            </div>
                            <div className="flex items-center gap-4 rounded-lg border border-border p-4">
                                <QrCode value={table.qr_url} size={88} />
                                <div className="flex flex-1 flex-col items-start gap-2">
                                    <p className="text-body-sm text-muted-foreground">Regenerate if a printed QR leaked. The old QR stops working at once.</p>
                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        onClick={() => confirm(`Replace the QR for ${table.name}? Printed copies stop working.`) && router.post(`/tables/${table.id}/regenerate`, {}, { preserveScroll: true, onSuccess: onClose })}
                                    >
                                        <RefreshCw /> Regenerate QR
                                    </Button>
                                </div>
                            </div>
                        </>
                    )}
                    {error && <p role="alert" className="text-body-sm text-destructive">{error}</p>}
                    <div className="mt-auto flex items-center justify-end gap-3">
                        {table && (
                            <Button
                                type="button"
                                variant="ghost"
                                className="mr-auto text-destructive"
                                onClick={() => confirm(`Delete ${table.name}?`) && router.delete(`/tables/${table.id}`, { preserveScroll: true, onSuccess: onClose, onError })}
                            >
                                Delete
                            </Button>
                        )}
                        <Button type="button" variant="secondary" onClick={onClose}>
                            Cancel
                        </Button>
                        <Button type="submit" loading={form.processing}>
                            {table ? 'Save changes' : 'Add table'}
                        </Button>
                    </div>
                </form>
            </SheetContent>
        </Sheet>
    );
}
