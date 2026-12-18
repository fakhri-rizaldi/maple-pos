import { blankZero, orDefault } from '@/lib/numeric';
import { useForm } from '@inertiajs/react';
import { CheckIcon } from '@/components/icons';
import { FormattedInput } from '@/components/maple/formatted-input';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';

export type NotificationSettings = {
    roles: string[];
    matrix: Record<string, string[]>;
    events: { key: string; group: string; label: string; hint: string; how: string }[];
    limits: { kitchen_late_minutes: number; notify_cash_difference: number; notify_price_increase: number; notify_voids_per_shift: number };
};

const HOW_TONE = { 'Sound + popup': 'danger', Sound: 'warning', Popup: 'warning', Bell: 'neutral' } as const;
const LIMITS = [
    ['kitchen_late_minutes', 'Order late after', (n: number) => `${n} min`],
    ['notify_cash_difference', 'Cash difference', (n: number) => `Rp ${n.toLocaleString('id-ID')}`],
    ['notify_price_increase', 'Price increase', (n: number) => `${n}%`],
    ['notify_voids_per_shift', 'Voids per shift', (n: number) => String(n)],
] as const;

/** Settings › Notifications (design p.32): who gets what, the fixed How, and the limits. One Save sends the whole matrix. */
export function NotificationsPanel({ data }: { data: NotificationSettings }) {
    const form = useForm<{ matrix: typeof data.matrix } & { [K in keyof typeof data.limits]: number | string }>({
        matrix: data.matrix,
        ...(Object.fromEntries(Object.entries(data.limits).map(([k, v]) => [k, blankZero(v)])) as { [K in keyof typeof data.limits]: string }),
    });
    const groups = [...new Set(data.events.map((e) => e.group))];
    const toggle = (event: string, role: string, on: boolean) =>
        form.setData('matrix', { ...form.data.matrix, [event]: on ? [...form.data.matrix[event], role] : form.data.matrix[event].filter((r) => r !== role) });
    const errors = form.errors as Record<string, string | undefined>;

    return (
        <form
            onSubmit={(e) => {
                e.preventDefault();
                form.transform((d) => ({ ...d, ...Object.fromEntries(LIMITS.map(([k]) => [k, orDefault(d[k], 0)])) }));
                form.put('/settings/notifications', { preserveScroll: true });
            }}
            className="flex min-w-0 flex-1 flex-col gap-5 rounded-xl bg-card p-6 shadow-e1"
        >
            <div className="flex items-center gap-3">
                <div className="flex min-w-0 flex-1 flex-col gap-0.5">
                    <h2 className="text-h3">Notifications</h2>
                    <p className="max-w-[40rem] text-caption text-muted-foreground">Who gets told about what. Sound + popup is for things someone must act on now; everything else waits in the bell.</p>
                </div>
                <Button type="submit" disabled={form.processing}>
                    <CheckIcon /> Save changes
                </Button>
            </div>

            <div className="overflow-hidden rounded-xl border border-border">
                <Table className="min-w-[560px]">
                    <TableHeader>
                        <TableRow className="[&>*]:p-0 [&>*:first-child]:pl-4">
                            <TableHead>Event</TableHead>
                            {data.roles.map((r) => <TableHead key={r} className="w-[90px] text-center">{r}</TableHead>)}
                            <TableHead className="w-[156px]">How</TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {groups.map((g) => (
                            <GroupRows key={g} name={g} span={data.roles.length + 2}>
                                {data.events.filter((e) => e.group === g).map((e) => (
                                    <TableRow key={e.key} className="h-12 [&>*]:p-0 [&>*:first-child]:pl-4">
                                        <TableCell className="whitespace-normal">
                                            <div className="flex flex-col"><span className="text-body-strong">{e.label}</span><span className="text-caption text-muted-foreground">{e.hint}</span></div>
                                        </TableCell>
                                        {data.roles.map((r) => {
                                            // The Owner always gets Bell events, whatever the tick (spec): shown ticked and fixed.
                                            const fixed = r === 'Owner' && e.how === 'Bell';
                                            return (
                                                <TableCell key={r} className="text-center">
                                                    <Checkbox
                                                        className="align-middle disabled:opacity-100"
                                                        aria-label={`${e.label}: ${r}`}
                                                        disabled={fixed}
                                                        checked={fixed || form.data.matrix[e.key].includes(r)}
                                                        onCheckedChange={(v) => toggle(e.key, r, v === true)}
                                                    />
                                                </TableCell>
                                            );
                                        })}
                                        <TableCell><Badge tone={HOW_TONE[e.how as keyof typeof HOW_TONE]} size="sm">{e.how}</Badge></TableCell>
                                    </TableRow>
                                ))}
                            </GroupRows>
                        ))}
                    </TableBody>
                </Table>
            </div>
            {errors.matrix && <span role="alert" className="text-caption text-destructive">{errors.matrix}</span>}

            <section className="flex flex-col gap-3 border-t border-border pt-4">
                <h3 className="text-body-strong">Limits</h3>
                <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    {LIMITS.map(([key, label, format]) => (
                        <FormattedInput key={key} label={label} value={form.data[key]} format={format} placeholder="0" error={errors[key]} onValue={(raw) => form.setData(key, raw === '' ? ('' as unknown as number) : Number(raw.replace(/\D/g, '')))} />
                    ))}
                </div>
            </section>
            <p className="text-caption text-muted-foreground">Bell items stay 30 days. Sound plays only on devices where that role is signed in. Users with a permission (for example Approve stock opname) get its events even without the role.</p>
        </form>
    );
}

function GroupRows({ name, span, children }: { name: string; span: number; children: React.ReactNode }) {
    return (
        <>
            <TableRow className="h-8 bg-secondary hover:bg-secondary [&>*]:p-0 [&>*:first-child]:pl-4">
                <TableCell colSpan={span} className="text-overline text-subtle-foreground normal-case">{name}</TableCell>
            </TableRow>
            {children}
        </>
    );
}
