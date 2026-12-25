import { Head, router, useForm } from '@inertiajs/react';
import { RefreshCw } from 'lucide-react';
import { useRef, useState } from 'react';
import { CheckIcon, PrinterIcon, UploadIcon } from '@/components/icons';
import { Logo } from '@/components/maple/logo';
import { ReceiptPaper, type ReceiptData, type ReceiptOptions, type ReceiptOutlet } from '@/components/maple/receipt-paper';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Switch } from '@/components/ui/switch';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { blankZero, orDefault } from '@/lib/numeric';
import { formatRupiah, quote, quoteTaxRows } from '@/lib/money';
import { SegmentedToggle } from '@/components/ui/segmented-toggle';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Tabs } from '@/components/ui/tabs';
import { useAppearance, type Appearance } from '@/hooks/use-appearance';
import { cn } from '@/lib/utils';
import { BannerSection } from '@/components/settings/banner-section';
import type { BannerData } from '@/components/settings/banner-slide-sheet';
import { InsightsSection, type InsightsSettings } from '@/components/settings/insights-section';
import { PrinterOptions, testPrint } from '@/components/settings/printer-options';
import { NotificationsPanel, type NotificationSettings } from '@/components/notifications/settings-panel';

type S = {
    app_name?: string;
    short_name?: string;
    outlet_whatsapp?: string;
    outlet_name?: string;
    outlet_address?: string;
    outlet_phone?: string;
    outlet_instagram?: string;
    logo_url?: string | null;
    mark_url?: string | null;
    qris_url?: string | null;
    tax_rate?: number;
    rounding?: number;
    service_rate?: number;
    service_on_takeaway?: boolean;
    service_on_takeaway_orders?: boolean;
    tax_included?: boolean;
    service_taxed?: boolean;
    business_day_start?: string;
    opens?: string;
    closes?: string;
    timezone?: string;
    open_days?: number[];
    kitchen_late_minutes?: number;
    queue_display_token?: string;
    queue_display_scope?: 'takeaway' | 'all';
    paper_width?: number;
    receipt_footer?: string;
} & Partial<Record<`receipt_${(typeof CHECKS)[number][0]}`, boolean>>;
type Key = Exclude<keyof S, 'service_on_takeaway' | 'service_on_takeaway_orders' | 'tax_included' | 'service_taxed' | 'logo_url' | 'mark_url' | 'qris_url' | 'queue_display_token' | 'queue_display_scope' | 'open_days' | `receipt_${(typeof CHECKS)[number][0]}`>;

/** Saved 0 shows empty with a 0 placeholder; empty is sent as 0. */
const RATES = ['service_rate'] as string[];
/** The receipt content checks, in the design's two columns (top to bottom, left then right). */
const CHECKS = [['logo', 'Logo'], ['address', 'Address'], ['contact', 'Phone and Instagram'], ['cashier', 'Cashier name'], ['table', 'Table and guest name'], ['tax', 'Tax breakdown'], ['wifi', 'Wi-Fi name and password'], ['qr', 'QR for feedback']] as const;

const DAYS = ['Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa', 'Su'];

const SECTIONS = [
    { id: 'general', title: 'General', hint: 'Name, logo, address, hours', sub: 'How the outlet appears in the app, on receipts and on the table QR tents.', outlet: true },
    { id: 'banner', title: 'Menu banner', hint: 'Carousel slides', sub: '', outlet: 'banner' },
    { id: 'printer', title: 'Printer & receipt', hint: 'Thermal printer, receipt layout', sub: 'Thermal printer at the cashier and what the receipt shows. The preview updates as you change options.', outlet: false },
    { id: 'payment', title: 'Payment', hint: 'QRIS', sub: 'How guests can pay besides cash.', outlet: true },
    { id: 'tax', title: 'Tax & service', hint: 'Tax, service charge, rounding', sub: 'Tax, service charge and how the bill is rounded.', outlet: true },
    { id: 'kitchen', title: 'Kitchen', hint: 'Late order alert', sub: 'When an order counts as late on the Kitchen Display.', outlet: true },
    { id: 'queue', title: 'Queue display', hint: 'TV link', sub: 'The link the pickup TV opens.', outlet: true },
    { id: 'insights', title: 'Insights', hint: 'Forecast and alert parameters', sub: '', outlet: true },
    { id: 'notifications', title: 'Notifications', hint: 'Bell alerts per role', sub: '', outlet: 'notifications' },
    { id: 'appearance', title: 'Appearance', hint: 'Light or dark', sub: 'Stored on this device only.', outlet: null },
];

// The design's sample bill; the preview shows how the saved outlet details and footer print.
const SAMPLE: ReceiptData = {
    bill_number: '#MK10265', orders: [], date: '10 Dec 2026 · 13:05', cashier: 'Nadia', table: 'T4', guest_name: 'Tazrin N.', pickup_number: null,
    lines: [
        { name: 'Margherita Pizza', qty: 1, unit_price: 55000, options: [], discount: 0, total: 55000 },
        { name: 'Iced Orange', qty: 2, unit_price: 25000, options: [], discount: 0, total: 50000 },
        { name: 'Chicken Biryani', qty: 1, unit_price: 45000, options: [], discount: 0, total: 45000 },
    ],
    subtotal: 150000, bill_discount: 0, service: 0, tax: 15000, rounding: 0, total: 165000, received: 165000, change: 0, refunded: false,
};

/** SAMPLE priced with the tax inside its prices (Settings > Tax & service charge: Include tax). */
function sampleIncluded(rate: number): ReceiptData {
    const q = quote([{ amount: SAMPLE.subtotal, discount: 0 }], null, { tax: rate, service: 0, rounding: 1, tax_included: true });
    return { ...SAMPLE, tax: q.tax, total: q.total, received: q.total, tax_included: true, tax_rate: rate, service_tax: 0 };
}

/** One logo slot of Settings > General: preview, words and a Replace button that picks a file (sent with Save changes). */
function LogoCard({ field, title, hint, src, fallback, tile, error, onPick, onRemove }: { onRemove?: () => void; field: string; title: string; hint: string; src?: string | null; fallback: React.ReactNode; tile?: boolean; error?: string; onPick: (f: File, url: string) => void }) {
    const input = useRef<HTMLInputElement>(null);

    return (
        <div className="flex items-center gap-4 rounded-lg border border-border p-4">
            <div className="flex h-[88px] w-[120px] shrink-0 items-center justify-center rounded-md bg-secondary">
                {src ? <img src={src} alt={`Current ${title}`} className={cn('object-contain', tile ? 'size-16 rounded-md' : 'max-h-[60px] max-w-[100px]')} /> : fallback}
            </div>
            <div className="flex min-w-0 flex-1 flex-col items-start gap-1.5">
                <span className="text-body-strong">{title}</span>
                <span className="text-caption text-muted-foreground">{hint}</span>
                <input
                    ref={input}
                    type="file"
                    accept="image/png,image/jpeg"
                    className="sr-only"
                    aria-label={`Upload ${title}`}
                    data-field={field}
                    onChange={(e) => {
                        const f = e.target.files?.[0];
                        f && onPick(f, URL.createObjectURL(f));
                    }}
                />
                <Button type="button" variant="outline" size="sm" onClick={() => input.current?.click()}>
                    <UploadIcon /> Replace
                </Button>
                {onRemove && src && (
                    <Button type="button" variant="ghost" size="sm" onClick={onRemove}>
                        Remove
                    </Button>
                )}
                {error && (
                    <span role="alert" className="text-caption text-destructive">
                        {error}
                    </span>
                )}
            </div>
        </div>
    );
}

/** Settings > Tax & service charge: whether menu prices hold the tax and whether the service charge is taxed, with a Rp 100.000 bill worked out live. */
function TaxModes({ form }: { form: { data: Record<string, unknown>; errors: Record<string, string | undefined>; setData: (key: string, value: boolean) => void } }) {
    const rates = { tax: Number(form.data.tax_rate) || 0, service: Number(form.data.service_rate) || 0, rounding: 1, tax_included: !!form.data.tax_included, service_taxed: !!form.data.service_taxed };
    const q = quote([{ amount: 100000, discount: 0 }], null, rates);

    return (
        <Group title="Tax & service charge">
            <div className="flex max-w-xl flex-col gap-4">
                <Field id="tax_included" error={form.errors.tax_included}>
                    <span className="text-body-strong text-foreground">Menu prices</span>
                    <SegmentedToggle aria-label="Menu prices" className="max-w-[320px]" value={rates.tax_included ? 'include' : 'before'} onValueChange={(v) => form.setData('tax_included', v === 'include')} options={[{ value: 'before', label: 'Before tax' }, { value: 'include', label: 'Include tax' }]} />
                </Field>
                <Field id="service_taxed" error={form.errors.service_taxed}>
                    <span className="text-body-strong text-foreground">Service charge</span>
                    <SegmentedToggle aria-label="Service charge" className="max-w-[320px]" value={rates.service_taxed ? 'taxed' : 'untaxed'} onValueChange={(v) => form.setData('service_taxed', v === 'taxed')} options={[{ value: 'taxed', label: 'Taxed' }, { value: 'untaxed', label: 'Not taxed' }]} />
                </Field>
                <div aria-live="polite" className="flex flex-col gap-1 rounded-lg bg-secondary p-4 text-body">
                    <span className="text-caption text-muted-foreground">Example: a Rp 100.000 bill, before rounding</span>
                    {q.service > 0 && <span>{`Service ${rates.service}%: ${formatRupiah(q.service)}`}</span>}
                    {quoteTaxRows(q, rates).map((t) => <span key={t.label}>{`${t.label}: ${formatRupiah(t.amount)}`}</span>)}
                    <span className="text-body-strong">{`Total ${formatRupiah(q.total)}`}</span>
                </div>
                <p className="text-caption text-muted-foreground">Applies to payments made after saving. Paid bills and their receipts keep the figures they were paid with.</p>
            </div>
        </Group>
    );
}

function Group({ title, children }: { title: string; children: React.ReactNode }) {
    return (
        <section className="flex flex-col gap-3 border-t border-border pt-4">
            <h3 className="text-body-strong">{title}</h3>
            {children}
        </section>
    );
}

export default function Settings({ settings, can, outlet, wifi, notifications, banner, insights }: { settings: S; wifi: { name: string; password: string } | null; can: { outlet: boolean; printer: boolean; notifications: boolean; banner: boolean }; outlet: ReceiptOutlet; notifications: NotificationSettings | null; insights: InsightsSettings | null; banner: BannerData | null }) {
    const { appearance, updateAppearance } = useAppearance();
    const sections = SECTIONS.filter((s) => s.outlet === null || (s.outlet === 'notifications' ? can.notifications : s.outlet === 'banner' ? can.banner : s.outlet ? can.outlet : can.printer));
    // ?section=notifications deep-links a section (the bell's "Notification settings").
    const [active, setActive] = useState(() => sections.find((s) => s.id === new URLSearchParams(window.location.search).get('section'))?.id ?? sections[0].id);
    const { logo_url, mark_url, qris_url, queue_display_token, ...values } = settings;
    // Only the fields this user may edit come from the server, so only those are sent back.
    const form = useForm<Record<string, string | number | boolean | number[] | File | null>>({ ...values, ...(Object.fromEntries(RATES.filter((k) => k in values).map((k) => [k, blankZero(values[k as 'tax_rate'])]))), logo: null, mark_logo: null, ...(qris_url !== undefined && { qris_image: null, remove_qris: false }), _method: 'put' } as Record<string, string | number | boolean | number[] | File | null>);
    const [previews, setPreviews] = useState<{ logo?: string; mark_logo?: string; qris_image?: string }>({});
    const section = sections.find((s) => s.id === active);
    const text = (key: Key, label: string, props: React.ComponentProps<typeof Input> = {}) => (
        <Input label={label} value={String(form.data[key] ?? '')} onChange={(e) => form.setData(key, e.target.value)} error={form.errors[key]} {...props} />
    );
    const number = (key: Key, label: string, props: React.ComponentProps<typeof Input> = {}) =>
        text(key, label, { type: 'number', inputMode: 'decimal', ...(RATES.includes(key) && { placeholder: '0' }), onChange: (e) => { form.clearErrors(key); form.setData(key, e.target.value === '' ? '' : Number(e.target.value)); }, ...props });
    const choice = (key: Key, label: string, options: number[], unit: string) => (
        <Field id={key} label={label} error={form.errors[key]}>
            <Select value={String(form.data[key])} onValueChange={(v) => form.setData(key, Number(v))}>
                <SelectTrigger id={key}>
                    <SelectValue />
                </SelectTrigger>
                <SelectContent>
                    {options.map((o) => (
                        <SelectItem key={o} value={String(o)}>
                            {o}
                            {unit}
                        </SelectItem>
                    ))}
                </SelectContent>
            </Select>
        </Field>
    );
    const queueUrl = `${window.location.origin}/queue?token=${queue_display_token}`;

    const paperWidth = Number(form.data.paper_width ?? 80);
    const [testing, setTesting] = useState(false);
    // The saved Wi-Fi comes only while its check is saved on; until then the preview and the test print show a sample.
    const options: ReceiptOptions = {
        logo: !!form.data.receipt_logo, address: !!form.data.receipt_address, contact: !!form.data.receipt_contact, cashier: !!form.data.receipt_cashier, table: !!form.data.receipt_table, tax: !!form.data.receipt_tax,
        wifi: form.data.receipt_wifi ? (wifi ?? { name: 'Maple Guest', password: 'welcome123' }) : null,
        feedback_url: form.data.receipt_qr ? `${window.location.origin}/f/sample` : null,
    };
    const sample = {
        outlet,
        paperWidth,
        footer: String(form.data.receipt_footer ?? ''),
        // With Include tax on, the sample's prices hold the tax as they would at the till.
        receipt: form.data.tax_included ? sampleIncluded(Number(form.data.tax_rate) || 0) : SAMPLE,
        options,
        taxLabel: settings.tax_rate === undefined ? 'Tax' : `Tax ${settings.tax_rate}%`,
        method: 'QRIS',
    };

    return (
        <>
            <Head title="Settings" />
            <div className="pos-touch flex flex-1 flex-col gap-5 px-4 pb-4 md:px-0 md:pb-px">
                <div className="-mb-px flex flex-col gap-[5px]">
                    <h1 className="text-h1 text-foreground">Settings</h1>
                    <p className="text-body text-muted-foreground">Outlet settings · changes apply to every device after saving</p>
                </div>
                <div className="flex flex-1 flex-col gap-4 xl:flex-row">
                    <nav aria-label="Settings sections" className="flex shrink-0 flex-row gap-1 overflow-x-auto rounded-xl bg-card p-3 shadow-e1 max-xl:scroll-cue max-xl:[scrollbar-width:none] xl:w-[260px] xl:flex-col">
                        {sections.map((s) => (
                            <button
                                key={s.id}
                                type="button"
                                onClick={() => setActive(s.id)}
                                aria-current={active === s.id ? 'page' : undefined}
                                className={cn('flex flex-col rounded-md px-3 py-2.5 text-left', active === s.id ? 'bg-accent text-link' : 'hover:bg-secondary')}
                            >
                                <span className="text-body-strong">{s.title}</span>
                                <span className="text-caption text-muted-foreground">{s.hint}</span>
                            </button>
                        ))}
                    </nav>
                    {active === 'notifications' && notifications ? <NotificationsPanel data={notifications} /> : active === 'banner' && banner ? <BannerSection data={banner} /> : active === 'insights' && insights ? <InsightsSection data={insights} /> : <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            if ('tax_rate' in form.data && form.data.tax_rate === '') return form.setError('tax_rate', 'Enter the tax rate, or 0');
                            form.transform((d) => ({ ...d, ...Object.fromEntries(RATES.filter((k) => k in d).map((k) => [k, orDefault(d[k] as number | string, 0)])) }));
                            form.post('/settings', {
                                forceFormData: true,
                                preserveScroll: true,
                                onSuccess: () => {
                                    form.setData((d) => ({ ...d, logo: null, mark_logo: null, ...('qris_image' in d && { qris_image: null, remove_qris: false }) }));
                                    setPreviews({});
                                },
                            });
                        }}
                        className="flex min-w-0 flex-1 flex-col gap-5 rounded-xl bg-card p-6 shadow-e1"
                    >
                        <div className="flex items-center gap-3 max-sm:flex-wrap">
                            <div className="flex min-w-0 flex-1 flex-col gap-0.5 max-sm:basis-full">
                                <h2 className="text-h3">{section?.title}</h2>
                                {/* 31rem: the design's text column beside its Test print + Save buttons. */}
                                <p className="max-w-[31rem] text-caption text-muted-foreground">{section?.sub}</p>
                            </div>
                            {active === 'printer' && (
                                <Button
                                    type="button"
                                    variant="outline"
                                    loading={testing}
                                    onClick={() => {
                                        setTesting(true);
                                        void testPrint(sample).finally(() => setTesting(false));
                                    }}
                                >
                                    <PrinterIcon /> Test print
                                </Button>
                            )}
                            {active !== 'appearance' && (
                                <Button type="submit" disabled={form.processing}>
                                    <CheckIcon /> Save changes
                                </Button>
                            )}
                        </div>

                        {active === 'general' && (
                            <>
                                <Group title="App identity">
                                    <div className="grid gap-3 md:grid-cols-[1fr_1fr_180px]">
                                        {text('app_name', 'App name', { maxLength: 40 })}
                                        {text('outlet_name', 'Restaurant name')}
                                        {text('short_name', 'Short name', { maxLength: 30 })}
                                    </div>
                                </Group>
                                <Group title="Logo">
                                    <div className="grid gap-4 md:grid-cols-2">
                                        <LogoCard
                                            field="logo"
                                            title="Full logo · transparent"
                                            hint="Sidebar, login, receipts. PNG or JPG, at least 512 px wide, up to 2 MB."
                                            src={previews.logo ?? logo_url}
                                            fallback={<Logo variant="full" className="[&_img]:h-[30px]" />}
                                            error={form.errors.logo}
                                            onPick={(f, url) => {
                                                form.setData('logo', f);
                                                setPreviews((p) => ({ ...p, logo: url }));
                                            }}
                                        />
                                        <LogoCard
                                            field="mark_logo"
                                            title="Mark · on tile"
                                            hint="App icon, favicon, Kitchen Display. Square, at least 512 × 512 px."
                                            src={previews.mark_logo ?? mark_url}
                                            tile
                                            fallback={<Logo variant="mark" background="tile" className="size-16 [&_img]:drop-shadow-none" />}
                                            error={form.errors.mark_logo}
                                            onPick={(f, url) => {
                                                form.setData('mark_logo', f);
                                                setPreviews((p) => ({ ...p, mark_logo: url }));
                                            }}
                                        />
                                    </div>
                                </Group>
                                <Group title="Address and contact">
                                    {text('outlet_address', 'Address')}
                                    <div className="grid gap-3 md:grid-cols-3">
                                        {text('outlet_phone', 'Phone', { type: 'tel' })}
                                        {text('outlet_whatsapp', 'WhatsApp', { type: 'tel', placeholder: '0812 7180 2233' })}
                                        {text('outlet_instagram', 'Instagram', { placeholder: '@themaple.bgc' })}
                                    </div>
                                </Group>
                                <Group title="Opening hours">
                                    <div className="flex flex-wrap items-end gap-3">
                                        <div className="w-[120px]">{text('opens', 'Opens', { type: 'time' })}</div>
                                        <div className="w-[120px]">{text('closes', 'Closes', { type: 'time' })}</div>
                                        <Field id="timezone" label="Time zone" className="w-[220px]">
                                            <Select value={String(form.data.timezone)} onValueChange={(v) => form.setData('timezone', v)}>
                                                <SelectTrigger id="timezone">
                                                    <SelectValue />
                                                </SelectTrigger>
                                                <SelectContent>
                                                    <SelectItem value="Asia/Jakarta">Asia/Jakarta (WIB)</SelectItem>
                                                </SelectContent>
                                            </Select>
                                        </Field>
                                        <div role="group" aria-labelledby="open-days" className="flex min-w-fit flex-1 flex-col gap-1.5">
                                            <span id="open-days" className="text-body-strong text-foreground">
                                                Open days
                                            </span>
                                            <div className="flex flex-wrap gap-1">
                                                {DAYS.map((d, i) => {
                                                    const days = (form.data.open_days as number[]) ?? [];
                                                    const on = days.includes(i + 1);
                                                    return (
                                                        <button
                                                            key={d}
                                                            type="button"
                                                            aria-pressed={on}
                                                            onClick={() => form.setData('open_days', on ? days.filter((x) => x !== i + 1) : [...days, i + 1])}
                                                            className={cn('h-11 w-9 rounded-xl text-body-strong', on ? 'bg-primary text-primary-foreground' : 'border border-input bg-card text-subtle-foreground')}
                                                        >
                                                            {d}
                                                        </button>
                                                    );
                                                })}
                                            </div>
                                        </div>
                                    </div>
                                    {form.errors.open_days && <span role="alert" className="text-caption text-destructive">{form.errors.open_days}</span>}
                                    <p className="text-caption text-muted-foreground">Opening hours set the columns of the busy-hours charts and when the table QR menu accepts orders.</p>
                                </Group>
                            </>
                        )}
                        {active === 'payment' && (
                            <Group title="QRIS">
                                <LogoCard
                                    field="qris_image"
                                    title="QRIS image"
                                    hint="The shop's QRIS code. Cashiers show it to the guest. PNG or JPG, up to 2 MB."
                                    src={previews.qris_image ?? (form.data.remove_qris ? null : qris_url)}
                                    fallback={<span className="text-caption text-muted-foreground">No image</span>}
                                    error={form.errors.qris_image}
                                    onPick={(f, url) => {
                                        form.setData((d) => ({ ...d, qris_image: f, remove_qris: false }));
                                        setPreviews((p) => ({ ...p, qris_image: url }));
                                    }}
                                    onRemove={() => {
                                        form.setData((d) => ({ ...d, qris_image: null, remove_qris: true }));
                                        setPreviews(({ qris_image: _, ...p }) => p);
                                    }}
                                />
                                <p className="text-caption text-muted-foreground">Saving an image turns QRIS on at the till; removing it turns QRIS off.</p>
                            </Group>
                        )}

                        {active === 'tax' && (
                            <Group title="Tax and service">
                                <div className="flex max-w-xl flex-col gap-4">
                                    {number('tax_rate', 'Tax rate (%)', { min: 0, max: 100, step: 1, helper: 'Applied on the discounted amount' })}
                                    {number('service_rate', 'Service charge (%)', { min: 0, max: 100, step: 1 })}
                                    <Switch label={<span className="text-body-strong">Charge service on takeaway orders</span>} description="On: takeaway orders pay the service charge. Off: no service charge on takeaway orders." checked={!!form.data.service_on_takeaway_orders} onCheckedChange={(v) => form.setData('service_on_takeaway_orders', v)} />
                                    <Switch label={<span className="text-body-strong">Charge service on takeaway items</span>} description="Off: takeaway items in a dine-in bill have no service charge." checked={!!form.data.service_on_takeaway} onCheckedChange={(v) => form.setData('service_on_takeaway', v)} />
                                    {choice('rounding', 'Round bill to nearest (Rp)', [1, 100, 500, 1000], '')}
                                    {text('business_day_start', 'Business day starts at', { type: 'time', helper: 'Orders before this time belong to the previous day' })}
                                </div>
                            </Group>
                        )}
                        {active === 'tax' && <TaxModes form={form} />}
                        {active === 'printer' && (
                            <div className="flex flex-1 flex-col gap-6 md:flex-row">
                                <div className="flex min-w-0 flex-1 flex-col gap-5">
                                    <PrinterOptions>
                                        <div className="flex w-[155px] flex-col gap-1.5">
                                            <span className="text-body-strong">Paper width</span>
                                            <Tabs label="Paper width" value={String(paperWidth)} onValueChange={(v) => form.setData('paper_width', Number(v))} items={[{ value: '58', label: '58 mm' }, { value: '80', label: '80 mm' }]} />
                                        </div>
                                    </PrinterOptions>
                                    <Group title="Receipt content">
                                        <div className="grid grid-flow-col grid-cols-2 grid-rows-4 gap-x-6 gap-y-2.5 max-sm:grid-flow-row max-sm:grid-cols-1 max-sm:grid-rows-none">
                                            {CHECKS.map(([key, label]) => (
                                                <Checkbox key={key} label={label} checked={!!form.data[`receipt_${key}`]} onCheckedChange={(v) => form.setData(`receipt_${key}`, v === true)} />
                                            ))}
                                        </div>
                                        {text('receipt_footer', 'Footer text')}
                                    </Group>
                                </div>
                                <div className="flex w-full flex-col items-center gap-2.5 rounded-lg bg-secondary p-5 md:w-[360px] md:shrink-0">
                                    <span className="text-caption text-muted-foreground">Preview · {paperWidth} mm</span>
                                    <div data-print-area>
                                        <ReceiptPaper {...sample} />
                                    </div>
                                    <span className="text-caption text-muted-foreground">Printed in black on thermal paper.</span>
                                </div>
                            </div>
                        )}
                        {active === 'appearance' && (
                            <Tabs
                                label="Appearance"
                                value={appearance}
                                onValueChange={(v) => updateAppearance(v as Appearance)}
                                items={[
                                    { value: 'light', label: 'Light' },
                                    { value: 'dark', label: 'Dark' },
                                ]}
                            />
                        )}
                        {active === 'kitchen' && <div className="max-w-xl">{number('kitchen_late_minutes', 'Mark an order late after (minutes)', { min: 1, max: 240 })}</div>}
                        {active === 'queue' && (
                            <div className="flex max-w-xl flex-col gap-4">
                                <Field id="queue_display_scope" error={form.errors.queue_display_scope}>
                                    <span className="text-body-strong text-foreground">Show on the TV</span>
                                    <SegmentedToggle
                                        aria-label="Show on the TV"
                                        value={(form.data.queue_display_scope as 'takeaway' | 'all') ?? 'takeaway'}
                                        onValueChange={(v) => form.setData('queue_display_scope', v)}
                                        options={[{ value: 'takeaway', label: 'Takeaway only' }, { value: 'all', label: 'All orders' }]}
                                    />
                                </Field>
                                <Input label="TV display link" readOnly value={queueUrl} helper="Open on the TV. Anyone with the link can see pickup numbers and, in All orders mode, table names." />
                                <p className="text-body text-muted-foreground">The TV shows new orders during opening hours only (Settings → Opening hours); orders still Ready stay up until collected. Outside opening hours it shows that you're closed and when you open. The link stays the same; Regenerate it if it was shared by mistake.</p>
                                <Button
                                    type="button"
                                    variant="secondary"
                                    className="self-start"
                                    onClick={() => confirm('Renew the link? The TV must be reopened with the new link.') && router.post('/settings/queue-token', {}, { preserveScroll: true })}
                                >
                                    <RefreshCw /> Regenerate link
                                </Button>
                            </div>
                        )}
                    </form>}
                </div>
            </div>
        </>
    );
}
