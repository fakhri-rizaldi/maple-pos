import { Head, router, useForm } from '@inertiajs/react';
import { ChatIcon, EditIcon, PlusIcon } from '@/components/icons';
import { useState } from 'react';
import { EmptyState } from '@/components/maple/empty-state';
import { PageHeader } from '@/components/maple/page-header';
import { SearchBar } from '@/components/maple/search-bar';
import { StatCard } from '@/components/maple/stat-card';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Switch } from '@/components/ui/switch';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Tabs } from '@/components/ui/tabs';
import { Textarea } from '@/components/ui/textarea';
import { cn } from '@/lib/utils';

type Row = {
    id: number;
    name: string;
    contact_name: string | null;
    phone: string | null;
    payment_terms: string | null;
    lead_time_days: number;
    delivery_days: string[];
    note: string | null;
    is_active: boolean;
    ingredients_count: number;
};

const DAYS = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];
const label = (d: string) => d[0].toUpperCase() + d.slice(1);
const days = (n: number) => `${n} ${n === 1 ? 'day' : 'days'}`;
// wa.me needs digits with country code; 08xx is the Indonesian local form.
const waLink = (phone: string) => `https://wa.me/${phone.replace(/\D/g, '').replace(/^0/, '62')}`;

export default function Suppliers({ suppliers }: { suppliers: Row[] }) {
    const [tab, setTab] = useState('active');
    const [query, setQuery] = useState('');
    const [editing, setEditing] = useState<Row | 'new' | null>(null);

    const active = suppliers.filter((s) => s.is_active);
    const shown = suppliers.filter(
        (s) =>
            s.is_active === (tab === 'active') &&
            `${s.name} ${s.contact_name ?? ''}`.toLowerCase().includes(query.toLowerCase()),
    );

    return (
        <>
            <Head title="Suppliers" />
            <div className="flex flex-col gap-5 p-4 md:p-6">
                <PageHeader
                    title="Suppliers"
                    subtitle="Who supplies each ingredient · terms and lead time"
                    actions={
                        <Button onClick={() => setEditing('new')}>
                            <PlusIcon /> Add supplier
                        </Button>
                    }
                />
                <div className="grid grid-cols-2 gap-3 xl:grid-cols-4">
                    <StatCard label="Suppliers" value={active.length} helper="all active" />
                    <StatCard label="Ingredients linked" value={active.reduce((n, s) => n + s.ingredients_count, 0)} helper="to an active supplier" />
                </div>

                <div className="flex flex-col gap-4 rounded-xl bg-card p-5 shadow-e1">
                    <div className="flex flex-wrap items-center gap-3">
                        <Tabs
                            label="Status"
                            value={tab}
                            onValueChange={setTab}
                            items={[
                                { value: 'active', label: `Active ${active.length}` },
                                { value: 'inactive', label: `Inactive ${suppliers.length - active.length}` },
                            ]}
                        />
                        <SearchBar value={query} onValueChange={setQuery} placeholder="Supplier or contact..." className="ml-auto w-60" />
                    </div>
                    {shown.length === 0 ? (
                        <EmptyState
                            kind={suppliers.length ? 'no-results' : 'no-data'}
                            title={suppliers.length ? 'No suppliers match' : 'No suppliers yet'}
                            description={suppliers.length ? 'Try another search or tab.' : 'Add who you buy ingredients from.'}
                        />
                    ) : (
                        <div className="overflow-x-auto rounded-lg border border-border">
                            <Table>
                                <TableHeader>
                                    <TableRow className="h-10 hover:bg-transparent">
                                        <TableHead>Supplier</TableHead>
                                        <TableHead>Contact</TableHead>
                                        <TableHead>Payment</TableHead>
                                        <TableHead>Lead time</TableHead>
                                        <TableHead>Delivery</TableHead>
                                        <TableHead>Items</TableHead>
                                        <TableHead />
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {shown.map((s) => (
                                        <TableRow key={s.id}>
                                            <TableCell className="font-medium">{s.name}</TableCell>
                                            <TableCell>
                                                <div className="leading-tight">
                                                    <div>{s.contact_name}</div>
                                                    <div className="text-caption text-muted-foreground">{s.phone}</div>
                                                </div>
                                            </TableCell>
                                            <TableCell>{s.payment_terms ?? '—'}</TableCell>
                                            <TableCell>{days(s.lead_time_days)}</TableCell>
                                            <TableCell>{s.delivery_days.length ? s.delivery_days.map(label).join(', ') : 'On order'}</TableCell>
                                            <TableCell>{s.ingredients_count}</TableCell>
                                            <TableCell className="text-right whitespace-nowrap">
                                                {s.phone && (
                                                    <Button variant="ghost" size="icon" aria-label={`WhatsApp ${s.name}`} asChild>
                                                        <a href={waLink(s.phone)} target="_blank" rel="noreferrer">
                                                            <ChatIcon />
                                                        </a>
                                                    </Button>
                                                )}
                                                <Button variant="ghost" size="icon" aria-label={`Edit ${s.name}`} onClick={() => setEditing(s)}>
                                                    <EditIcon />
                                                </Button>
                                            </TableCell>
                                        </TableRow>
                                    ))}
                                </TableBody>
                            </Table>
                        </div>
                    )}
                </div>
            </div>

            {editing && (
                <SupplierSheet
                    key={editing === 'new' ? 'new' : editing.id}
                    supplier={editing === 'new' ? null : editing}
                    onClose={() => setEditing(null)}
                />
            )}
        </>
    );
}

function SupplierSheet({ supplier, onClose }: { supplier: Row | null; onClose: () => void }) {
    const form = useForm({
        name: supplier?.name ?? '',
        contact_name: supplier?.contact_name ?? '',
        phone: supplier?.phone ?? '',
        payment_terms: supplier?.payment_terms ?? '',
        lead_time_days: supplier?.lead_time_days ?? 1,
        delivery_days: supplier?.delivery_days ?? ([] as string[]),
        note: supplier?.note ?? '',
        is_active: supplier?.is_active ?? true,
    });
    const toggle = (d: string) =>
        form.setData('delivery_days', form.data.delivery_days.includes(d) ? form.data.delivery_days.filter((x) => x !== d) : [...form.data.delivery_days, d]);

    return (
        <Sheet open onOpenChange={(o) => !o && onClose()}>
            <SheetContent>
                <SheetHeader>
                    <SheetTitle>{supplier ? supplier.name : 'Add supplier'}</SheetTitle>
                    <SheetDescription>{supplier ? `${supplier.ingredients_count} ingredients` : 'Terms, contact and delivery days'}</SheetDescription>
                </SheetHeader>
                <form
                    className="flex flex-1 flex-col gap-4 overflow-y-auto px-4 pb-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        const options = { preserveScroll: true, onSuccess: onClose };
                        if (supplier) form.put(`/suppliers/${supplier.id}`, options);
                        else form.post('/suppliers', options);
                    }}
                >
                    <div className="grid grid-cols-2 gap-3">
                        <Input label="Supplier name" value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} error={form.errors.name} />
                        <Input label="Contact person" value={form.data.contact_name} onChange={(e) => form.setData('contact_name', e.target.value)} error={form.errors.contact_name} />
                        <Input label="WhatsApp" value={form.data.phone} onChange={(e) => form.setData('phone', e.target.value)} error={form.errors.phone} />
                        <Input label="Payment" placeholder="e.g. Transfer · 7 days" value={form.data.payment_terms} onChange={(e) => form.setData('payment_terms', e.target.value)} error={form.errors.payment_terms} />
                        <Input
                            label="Lead time (days)"
                            type="number"
                            min={0}
                            value={form.data.lead_time_days}
                            onChange={(e) => form.setData('lead_time_days', e.target.value as unknown as number)}
                            error={form.errors.lead_time_days}
                        />
                    </div>
                    <div className="flex flex-col gap-1.5">
                        <span className="text-body font-medium">Delivery days</span>
                        <div className="flex gap-2">
                            {DAYS.map((d) => (
                                <button
                                    key={d}
                                    type="button"
                                    aria-pressed={form.data.delivery_days.includes(d)}
                                    onClick={() => toggle(d)}
                                    className={cn(
                                        'h-8 rounded-full border px-3 text-body-sm',
                                        form.data.delivery_days.includes(d) ? 'border-primary bg-primary text-primary-foreground' : 'border-border bg-card',
                                    )}
                                >
                                    {label(d).slice(0, 2)}
                                </button>
                            ))}
                        </div>
                        {form.errors.delivery_days && <span className="text-caption text-destructive">{form.errors.delivery_days}</span>}
                    </div>
                    <Textarea label="Note" value={form.data.note} onChange={(e) => form.setData('note', e.target.value)} error={form.errors.note} />
                    {supplier && (
                        <div className="flex items-center gap-3 rounded-lg border border-border px-4 py-3">
                            <div className="flex-1 font-medium">Active</div>
                            <Switch aria-label="Active" checked={form.data.is_active} onCheckedChange={(v) => form.setData('is_active', v)} />
                        </div>
                    )}
                    <div className="mt-auto flex items-center justify-end gap-3">
                        {supplier?.is_active && (
                            <Button
                                type="button"
                                variant="ghost"
                                className="mr-auto"
                                onClick={() => router.delete(`/suppliers/${supplier.id}`, { preserveScroll: true, onSuccess: onClose })}
                            >
                                Deactivate
                            </Button>
                        )}
                        <Button type="button" variant="secondary" onClick={onClose}>
                            Cancel
                        </Button>
                        <Button type="submit" loading={form.processing}>
                            {supplier ? 'Save changes' : 'Add supplier'}
                        </Button>
                    </div>
                </form>
            </SheetContent>
        </Sheet>
    );
}
