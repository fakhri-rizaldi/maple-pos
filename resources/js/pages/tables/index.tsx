import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { CheckIcon, DownloadIcon, EditIcon, LoaderIcon, PlusIcon, PrinterIcon, TrashIcon } from '@/components/icons';
import { useState } from 'react';
import { toast } from 'sonner';
import { EmptyState } from '@/components/maple/empty-state';
import { IconButton } from '@/components/maple/icon-button';
import { ParameterSelect } from '@/components/maple/parameter-select';
import { Logo } from '@/components/maple/logo';
import { QrCode } from '@/components/maple/qr-code';
import { SummaryCard } from '@/components/maple/summary-card';
import { PosDialog, PosSheet } from '@/components/pos/pos-panel';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Switch } from '@/components/ui/switch';
import { Tabs } from '@/components/ui/tabs';
import { formatRupiah } from '@/lib/money';
import { downloadTent } from '@/lib/tent';
import { cn } from '@/lib/utils';

type Wifi = { name: string; has_password: boolean; can_edit: boolean; password?: string };
type Row = { id: number; name: string; area: string; seats: number; is_active: boolean; has_open_bill: boolean; in_use: boolean; open_total: number; qr_url: string };

export default function Tables({ tables, area_options, qr_orders_today, qr_share, wifi }: { tables: Row[]; area_options: string[]; qr_orders_today: number; qr_share: number; wifi: Wifi }) {
    const canAreas = usePage().props.auth.user.permissions.includes('master.parameters');
    const [area, setArea] = useState('all');
    const [editing, setEditing] = useState<Row | 'new' | null>(null);
    // 'all' prints every table; a Row prints just that table.
    const [printing, setPrinting] = useState<Row | 'all' | null>(null);

    const areas = [...new Set(tables.map((t) => t.area))];
    const active = tables.filter((t) => t.is_active);
    const open = tables.filter((t) => t.has_open_bill);
    const shown = tables.filter((t) => area === 'all' || t.area === area);

    return (
        <>
            <Head title="Tables" />
            <div className="pos-touch flex flex-1 flex-col gap-5 px-4 pb-4 md:px-0 md:pb-px">
                <div className="flex items-center gap-3">
                    <div className="flex min-w-0 flex-1 flex-col gap-1">
                        <h1 className="text-h1 text-foreground">Tables</h1>
                        <p className="text-body text-muted-foreground">Each table has its own QR code: guests scan it to order and the order lands on that table</p>
                    </div>
                    <Button variant="outline" onClick={() => setPrinting('all')}>
                        <PrinterIcon /> Print all QR
                    </Button>
                    <Button onClick={() => setEditing('new')}>
                        <PlusIcon /> Add table
                    </Button>
                </div>
                <div className="grid grid-cols-2 gap-4 xl:grid-cols-4">
                    <SummaryCard label="Tables" value={tables.length} caption={`${active.length} active · ${areas.length} areas`} />
                    <SummaryCard label="Seats" value={tables.reduce((n, t) => n + t.seats, 0)} caption={`in active tables: ${active.reduce((n, t) => n + t.seats, 0)}`} />
                    <SummaryCard
                        label="Open bills now"
                        value={open.length}
                        caption={open.length ? `${open.map((t) => t.name).join(', ')} · ${formatRupiah(open.reduce((n, t) => n + t.open_total, 0))}` : 'tables in use'}
                        tone="warning"
                    />
                    <SummaryCard label="QR orders today" value={qr_orders_today} caption={`${qr_share}% of dine-in orders`} />
                </div>

                <div className="flex flex-1 flex-col gap-4 rounded-xl bg-card p-5 shadow-e1">
                    <div className="flex items-center gap-3">
                        <Tabs
                            label="Area"
                            value={area}
                            onValueChange={setArea}
                            items={[
                                { value: 'all', label: `All ${tables.length}` },
                                ...areas.map((a) => ({ value: a, label: `${a} ${tables.filter((t) => t.area === a).length}` })),
                            ]}
                        />
                        {canAreas && (
                            <Button variant="ghost" size="sm" className="ml-auto" asChild>
                                <Link href="/parameters?group=table_area">
                                    <EditIcon /> Manage areas
                                </Link>
                            </Button>
                        )}
                    </div>
                    {shown.length === 0 ? (
                        <EmptyState kind="no-data" title="No tables yet" description="Add your tables to print their QR codes." />
                    ) : (
                        <div className="grid grid-cols-2 items-start gap-4 md:grid-cols-3 xl:grid-cols-6">
                            {shown.map((t) => (
                                <div
                                    key={t.id}
                                    className={cn(
                                        'flex flex-col gap-3 rounded-2xl border border-border bg-card p-4 hover:border-2 hover:border-primary hover:bg-accent',
                                        [editing, printing].some((x) => x && x !== 'new' && x !== 'all' && x.id === t.id) && 'border-2 border-primary bg-accent',
                                        !t.is_active && 'opacity-55',
                                    )}
                                >
                                    <div className="flex items-center gap-2">
                                        <h3 className="flex-1 text-h3">{t.name}</h3>
                                        <Badge size="sm" tone={!t.is_active ? 'neutral' : t.has_open_bill || t.in_use ? 'warning' : 'success'}>
                                            {!t.is_active ? 'Inactive' : t.has_open_bill ? 'Open bill' : t.in_use ? 'In use' : 'Free'}
                                        </Badge>
                                    </div>
                                    <QrCode value={t.qr_url} size={64} />
                                    <div className="flex flex-col">
                                        <span className="text-body">
                                            {t.seats} seats · {t.area}
                                        </span>
                                        <span className="text-caption text-muted-foreground">{!t.is_active ? 'Under repair' : t.has_open_bill ? formatRupiah(t.open_total) : t.in_use ? 'Paid, not served yet' : 'No open bill'}</span>
                                    </div>
                                    <div className="flex items-center gap-1">
                                        <Button variant="ghost" size="sm" onClick={() => setPrinting(t)}>
                                            <PrinterIcon /> Print QR
                                        </Button>
                                        <IconButton variant="ghost" size="sm" className="ml-auto text-muted-foreground" aria-label={`Edit ${t.name}`} icon={<EditIcon />} onClick={() => setEditing(t)} />
                                    </div>
                                </div>
                            ))}
                        </div>
                    )}
                </div>
            </div>

            {editing && <TableSheet key={editing === 'new' ? 'new' : editing.id} table={editing === 'new' ? null : editing} areas={area_options} onClose={() => setEditing(null)} />}
            {printing && <PrintDialog tables={tables} wifi={wifi} only={printing === 'all' ? null : printing} onClose={() => setPrinting(null)} />}
        </>
    );
}

function TableSheet({ table, areas, onClose }: { table: Row | null; areas: string[]; onClose: () => void }) {
    const form = useForm({ name: table?.name ?? '', area: table?.area ?? areas[0] ?? '', seats: table?.seats ?? 4, is_active: table?.is_active ?? true });
    const [error, setError] = useState('');
    // The server refuses (422) while a bill is open; show its message in the sheet.
    const onError = (e: Record<string, string>) => setError(e.table ?? '');
    const subtitle = table ? [table.name, table.area, table.has_open_bill && `open bill ${formatRupiah(table.open_total)}`].filter(Boolean).join(' · ') : 'A QR code is generated automatically';

    return (
        <PosSheet open onOpenChange={(o) => !o && onClose()} width={540} title={table ? 'Edit table' : 'Add table'} subtitle={subtitle}>
            <form
                className="flex flex-1 flex-col gap-5"
                onSubmit={(e) => {
                    e.preventDefault();
                    setError('');
                    const options = { preserveScroll: true, onSuccess: onClose, onError };
                    if (table) form.put(`/tables/${table.id}`, options);
                    else form.post('/tables', options);
                }}
            >
                <div className="flex flex-col gap-4">
                    <div className="flex gap-3">
                        <div className="w-[140px] shrink-0">
                            <Input label="Table name" value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} error={form.errors.name} />
                        </div>
                        <div className="min-w-0 flex-1">
                            <ParameterSelect id="table-area" label="Area" value={form.data.area} options={areas} onChange={(v) => form.setData('area', v)} error={form.errors.area} />
                        </div>
                        <div className="w-[100px] shrink-0">
                            <Input
                                label="Seats"
                                type="number"
                                min={1}
                                value={form.data.seats}
                                onChange={(e) => form.setData('seats', e.target.value as unknown as number)}
                                error={form.errors.seats}
                            />
                        </div>
                    </div>
                    {table && (
                        <>
                            <div className="flex items-center gap-4 rounded-2xl border border-border p-4">
                                <QrCode value={table.qr_url} size={140} />
                                <div className="flex min-w-0 flex-1 flex-col items-start gap-2">
                                    <span className="text-body-strong">Table QR code</span>
                                    <p className="text-caption text-muted-foreground">Opens the menu for {table.name}. Orders placed with it go to {table.name} and wait for the cashier to accept.</p>
                                    <span className="max-w-full truncate rounded-sm bg-secondary px-2.5 py-1.5 text-caption">{table.qr_url.replace(/^https?:\/\//, '')}</span>
                                    <div className="flex gap-2">
                                        <Button variant="outline" size="sm" asChild>
                                            <Link href={`/tables/print?table=${table.id}`}>
                                                <PrinterIcon /> Print
                                            </Link>
                                        </Button>
                                        <Button type="button" variant="outline" size="sm" onClick={() => downloadTent(table.name, table.qr_url).catch(() => toast.error('The PNG could not be made'))}>
                                            <DownloadIcon /> Download PNG
                                        </Button>
                                    </div>
                                </div>
                            </div>
                            <div className="flex items-center gap-3 rounded-xl bg-secondary px-4 py-3">
                                <div className="flex flex-1 flex-col">
                                    <span className="text-body-strong">New QR code</span>
                                    <span className="text-caption text-muted-foreground">If a printed code was copied or taken home. The old code stops working; print the new one.</span>
                                </div>
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    onClick={() => confirm(`Replace the QR for ${table.name}? Printed copies stop working.`) && router.post(`/tables/${table.id}/regenerate`, {}, { preserveScroll: true, onSuccess: onClose })}
                                >
                                    <LoaderIcon /> Regenerate
                                </Button>
                            </div>
                            <div className="flex items-center gap-3 rounded-xl border border-border px-4 py-3">
                                <div className="flex flex-1 flex-col">
                                    <span className="text-body-strong">Active</span>
                                    <span className="text-caption text-muted-foreground">Off: the QR shows &quot;This table is not available&quot; and the table is hidden in POS. Needs no open bill.</span>
                                </div>
                                <Switch aria-label="Active" checked={form.data.is_active} onCheckedChange={(v) => form.setData('is_active', v)} />
                            </div>
                        </>
                    )}
                    {error && (
                        <p role="alert" className="text-body-sm text-destructive">
                            {error}
                        </p>
                    )}
                </div>
                <div className="mt-auto flex items-center justify-end gap-2.5">
                    {table && (
                        <Button
                            type="button"
                            variant="ghost"
                            className="mr-auto"
                            onClick={() => confirm(`Delete ${table.name}?`) && router.delete(`/tables/${table.id}`, { preserveScroll: true, onSuccess: onClose, onError })}
                        >
                            <TrashIcon /> Delete table
                        </Button>
                    )}
                    <Button type="button" variant="secondary" onClick={onClose}>
                        Cancel
                    </Button>
                    <Button type="submit" loading={form.processing}>
                        <CheckIcon /> {table ? 'Save changes' : 'Add table'}
                    </Button>
                </div>
            </form>
        </PosSheet>
    );
}

/** Choose what to print, preview the first tent, then open the A4 sheet (/tables/print) that the browser prints. */
function PrintDialog({ tables, wifi, only, onClose }: { tables: Row[]; wifi: Wifi; only: Row | null; onClose: () => void }) {
    const [pick, setPick] = useState(only ? String(only.id) : 'all');
    const [inactive, setInactive] = useState(false);
    const [large, setLarge] = useState(true);
    // Ticked from the start when a network is saved; the fields are only for people who may change it (settings.outlet).
    const [withWifi, setWithWifi] = useState(wifi.name !== '');
    const [net, setNet] = useState({ name: wifi.name, password: wifi.password ?? '' });
    const saveWifi = () => router.put('/settings', { wifi_name: net.name, wifi_password: net.password }, { preserveScroll: true, preserveState: true, only: ['wifi', 'flash', 'errors'] });
    const wifiErrors = usePage().props.errors as Record<string, string>;
    const printWifi = withWifi && wifi.name !== '';

    const pool = tables.filter((t) => t.is_active || inactive);
    const chosen = pick === 'all' ? pool : pool.filter((t) => String(t.id) === pick);
    const preview = chosen[0];
    const query = new URLSearchParams({ ...(pick === 'all' ? {} : { table: pick }), ...(inactive ? { inactive: '1' } : {}), ...(large ? {} : { large: '0' }), ...(printWifi ? { wifi: '1' } : {}) }).toString();

    return (
        <PosDialog onOpenChange={(o) => !o && onClose()} title="Print QR codes" subtitle="Table tents for the guests to scan" width={760}>
            <div className="flex gap-6">
                <div className="flex w-[320px] shrink-0 items-center justify-center rounded-2xl bg-secondary p-6">
                    {preview && (
                        <div className="flex w-[240px] flex-col items-center gap-3.5 rounded-xl bg-white px-5 pt-6 pb-5 text-black shadow-e1">
                            <Logo variant="mark" className="size-10" />
                            <span className={large ? 'text-h2' : 'text-body-strong'}>Table {preview.name}</span>
                            <QrCode value={preview.qr_url} size={150} />
                            <span className="text-body-strong whitespace-nowrap">Scan to see the menu and order</span>
                            <p className="w-[200px] text-center text-caption text-muted-foreground">Your order goes to the kitchen after the cashier accepts it. Pay at the cashier when you are done.</p>
                            {printWifi && (
                                <p className="w-[200px] rounded-md border border-neutral-300 px-2 py-1 text-center text-caption [overflow-wrap:anywhere]">
                                    <b>Wi-Fi</b> {wifi.name}
                                    {wifi.has_password && (
                                        <>
                                            <br />
                                            <b>Password</b> {wifi.password ?? '••••••••'}
                                        </>
                                    )}
                                </p>
                            )}
                        </div>
                    )}
                </div>
                <div className="flex min-w-0 flex-1 flex-col gap-4">
                    <Field id="print-tables" label="Tables">
                        <Select value={pick} onValueChange={setPick}>
                            <SelectTrigger id="print-tables">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="all">
                                    {inactive ? 'All tables' : 'All active tables'} ({pool.length})
                                </SelectItem>
                                {pool.map((t) => (
                                    <SelectItem key={t.id} value={String(t.id)}>
                                        {t.name} · {t.area}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </Field>
                    <Field id="print-format" label="Format">
                        <Select value="a6" disabled>
                            <SelectTrigger id="print-format">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="a6">Table tent A6 · 4 per A4 page</SelectItem>
                            </SelectContent>
                        </Select>
                    </Field>
                    <div className="flex flex-col gap-3">
                        <Checkbox label="Show the table name large" checked={large} onCheckedChange={(v) => setLarge(v === true)} />
                        <Checkbox label="Add Wi-Fi name and password" checked={withWifi} disabled={!wifi.can_edit && wifi.name === ''} onCheckedChange={(v) => setWithWifi(v === true)} />
                        {withWifi && wifi.can_edit && (
                            <div className="flex flex-col gap-3 rounded-xl bg-secondary p-3">
                                <Input label="Wi-Fi name" value={net.name} maxLength={32} onChange={(e) => setNet({ ...net, name: e.target.value })} error={wifiErrors.wifi_name} />
                                <Input label="Wi-Fi password" value={net.password} maxLength={63} autoComplete="off" helper="Leave empty for an open network" onChange={(e) => setNet({ ...net, password: e.target.value })} error={wifiErrors.wifi_password} />
                                <Button type="button" variant="outline" size="sm" className="self-start" onClick={saveWifi}>
                                    <CheckIcon /> Save Wi-Fi
                                </Button>
                            </div>
                        )}
                        <Checkbox
                            label="Include inactive tables"
                            checked={inactive}
                            onCheckedChange={(v) => {
                                setInactive(v === true);
                                setPick('all');
                            }}
                        />
                    </div>
                    <p className="text-caption text-muted-foreground">
                        {chosen.length} {chosen.length === 1 ? 'tent' : 'tents'} · {Math.ceil(chosen.length / 4)} A4 {Math.ceil(chosen.length / 4) === 1 ? 'page' : 'pages'}. Print on thick paper and fold in the middle.
                    </p>
                </div>
            </div>
            <div className="flex items-center justify-end gap-2.5">
                <Button variant="secondary" onClick={onClose}>
                    Cancel
                </Button>
                <Button asChild disabled={chosen.length === 0}>
                    <Link href={`/tables/print${query ? `?${query}` : ''}`}>
                        <PrinterIcon /> Print
                    </Link>
                </Button>
            </div>
        </PosDialog>
    );
}
