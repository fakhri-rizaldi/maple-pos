import { Head, router, useForm } from '@inertiajs/react';
import { RefreshCw } from 'lucide-react';
import { useState } from 'react';
import { ImageUpload } from '@/components/maple/image-upload';
import { PageHeader } from '@/components/maple/page-header';
import { Button } from '@/components/ui/button';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Tabs } from '@/components/ui/tabs';
import { useAppearance, type Appearance } from '@/hooks/use-appearance';
import { cn } from '@/lib/utils';

type S = {
    outlet_name?: string;
    outlet_address?: string;
    outlet_phone?: string;
    outlet_instagram?: string;
    logo_url?: string | null;
    tax_rate?: number;
    rounding?: number;
    service_rate?: number;
    business_day_start?: string;
    kitchen_late_minutes?: number;
    queue_display_token?: string;
    paper_width?: number;
    receipt_footer?: string;
};
type Key = Exclude<keyof S, 'logo_url' | 'queue_display_token'>;

const SECTIONS = [
    { id: 'general', title: 'General', hint: 'Name, logo, address', outlet: true },
    { id: 'tax', title: 'Tax & rounding', hint: 'Tax, service charge, rounding', outlet: true },
    { id: 'printer', title: 'Printer & receipt', hint: 'Paper width, footer', outlet: false },
    { id: 'kitchen', title: 'Kitchen', hint: 'Late order alert', outlet: true },
    { id: 'queue', title: 'Queue display', hint: 'TV link', outlet: true },
    { id: 'appearance', title: 'Appearance', hint: 'Light or dark', outlet: null },
];

export default function Settings({ settings, can }: { settings: S; can: { outlet: boolean; printer: boolean } }) {
    const { appearance, updateAppearance } = useAppearance();
    const sections = SECTIONS.filter((s) => (s.outlet === null || (s.outlet ? can.outlet : can.printer)));
    const [active, setActive] = useState(sections[0].id);
    const { logo_url, queue_display_token, ...values } = settings;
    // Only the fields this user may edit come from the server, so only those are sent back.
    const form = useForm<Record<string, string | number | File | null>>({ ...values, logo: null, _method: 'put' } as Record<string, string | number | File | null>);
    const [logoPreview, setLogoPreview] = useState<string>();
    const text = (key: Key, label: string, props: React.ComponentProps<typeof Input> = {}) => (
        <Input label={label} value={String(form.data[key] ?? '')} onChange={(e) => form.setData(key, e.target.value)} error={form.errors[key]} {...props} />
    );
    const number = (key: Key, label: string, props: React.ComponentProps<typeof Input> = {}) =>
        text(key, label, { type: 'number', inputMode: 'decimal', onChange: (e) => form.setData(key, e.target.value === '' ? '' : Number(e.target.value)), ...props });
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

    return (
        <>
            <Head title="Settings" />
            <div className="flex flex-col gap-5 p-4 md:p-6">
                <PageHeader title="Settings" subtitle="Outlet settings · changes apply to every device after saving" />
                <div className="flex flex-col gap-4 md:flex-row">
                    <nav aria-label="Settings sections" className="flex shrink-0 flex-row gap-1 overflow-x-auto md:w-60 md:flex-col">
                        {sections.map((s) => (
                            <button
                                key={s.id}
                                type="button"
                                onClick={() => setActive(s.id)}
                                aria-current={active === s.id ? 'page' : undefined}
                                className={cn('flex flex-col rounded-lg px-3.5 py-2.5 text-left', active === s.id ? 'bg-accent text-link' : 'hover:bg-secondary')}
                            >
                                <span className="text-body-strong">{s.title}</span>
                                <span className="text-caption text-muted-foreground">{s.hint}</span>
                            </button>
                        ))}
                    </nav>
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            form.post('/settings', {
                                forceFormData: true,
                                preserveScroll: true,
                                onSuccess: () => {
                                    form.setData('logo', null);
                                    setLogoPreview(undefined);
                                },
                            });
                        }}
                        className="flex min-w-0 flex-1 flex-col gap-5 rounded-xl bg-card p-5 shadow-e1"
                    >
                        <div className="flex items-start justify-between gap-4">
                            <h3 className="text-h4">{sections.find((s) => s.id === active)?.title}</h3>
                            {active !== 'appearance' && (
                                <Button type="submit" disabled={form.processing || !form.isDirty}>
                                    Save changes
                                </Button>
                            )}
                        </div>

                        <div className="flex max-w-xl flex-col gap-4">
                            {active === 'general' && (
                                <>
                                    {text('outlet_name', 'Outlet name')}
                                    <ImageUpload
                                        value={logoPreview ?? logo_url ?? undefined}
                                        error={form.errors.logo}
                                        onFile={(f) => {
                                            form.setData('logo', f);
                                            setLogoPreview(URL.createObjectURL(f));
                                        }}
                                    />
                                    {text('outlet_address', 'Address')}
                                    {text('outlet_phone', 'Phone', { type: 'tel' })}
                                    {text('outlet_instagram', 'Instagram', { placeholder: '@themaple.bgc' })}
                                </>
                            )}
                            {active === 'tax' && (
                                <>
                                    {number('tax_rate', 'Tax rate (%)', { min: 0, max: 100, step: 1, helper: 'Applied on the discounted amount; prices exclude tax' })}
                                    {number('service_rate', 'Service charge (%)', { min: 0, max: 100, step: 1 })}
                                    {choice('rounding', 'Round bill to nearest (Rp)', [1, 100, 500, 1000], '')}
                                    {text('business_day_start', 'Business day starts at', { type: 'time', helper: 'Orders before this time belong to the previous day' })}
                                </>
                            )}
                            {active === 'printer' && (
                                <>
                                    {choice('paper_width', 'Paper width', [58, 80], ' mm')}
                                    {text('receipt_footer', 'Receipt footer')}
                                </>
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
                            {active === 'kitchen' && number('kitchen_late_minutes', 'Mark an order late after (minutes)', { min: 1, max: 240 })}
                            {active === 'queue' && (
                                <>
                                    <Input label="TV display link" readOnly value={queueUrl} helper="Open on the TV. Anyone with the link can see pickup numbers." />
                                    <Button
                                        type="button"
                                        variant="secondary"
                                        className="self-start"
                                        onClick={() => confirm('Renew the link? The TV must be reopened with the new link.') && router.post('/settings/queue-token', {}, { preserveScroll: true })}
                                    >
                                        <RefreshCw /> Regenerate link
                                    </Button>
                                </>
                            )}
                        </div>
                    </form>
                </div>
            </div>
        </>
    );
}
