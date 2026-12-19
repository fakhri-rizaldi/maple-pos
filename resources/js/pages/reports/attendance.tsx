import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import * as RadioGroupPrimitive from '@radix-ui/react-radio-group';
import { useState } from 'react';
import { ArrowDownIcon, ArrowRightIcon, ArrowUpIcon, CalendarDIcon, CheckIcon, ChevronLeftIcon, ClockIcon, MinusIcon, PlusIcon, ReceiptIcon, XIcon } from '@/components/icons';
import { ExportButton } from '@/components/maple/export-button';
import { IconButton } from '@/components/maple/icon-button';
import { PosDialog } from '@/components/pos/pos-panel';
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Sheet, SheetClose, SheetContent, SheetDescription, SheetTitle } from '@/components/ui/sheet';
import { Tabs } from '@/components/ui/tabs';
import { cn } from '@/lib/utils';

type Status = 'on_time' | 'late' | 'absent' | 'leave' | 'off' | 'extra' | 'upcoming' | 'none';
type Change = 'hours' | 'off' | 'leave' | 'swap' | null;
type Chip = { date: string; status: Status; change: Change; no_clock_out: boolean; late_minutes: number; in: boolean };
type Row = { id: number; name: string; role: string | null; photo_url: string | null; active: boolean; schedule: string | null; days: Chip[]; present: number; scheduled: number; late: number; minutes: number; month_minutes: number };
type Rec = { id: number; in: string; out: string | null; auto_closed: boolean };
type DetailDay = Omit<Chip, 'in'> & { label: string; in: string | null; out: string | null; minutes: number; note: string; editable: boolean; addable: boolean; records: Rec[] };
type Detail = {
    user: { id: number; name: string; role: string | null; photo_url: string | null; active: boolean; schedule: string | null };
    week: number;
    weeks: number;
    title: string;
    summary: { present: number; scheduled: number; late: number; minutes: number; month_minutes: number };
    days: DetailDay[];
};
type ChangeData = {
    user: { id: number; name: string; role: string | null };
    date: string;
    label: string;
    short: string;
    usual: { start: string; end: string } | null;
    usual_off: boolean;
    mine: { start: string; end: string } | null;
    current: { kind: string; start: string | null; end: string | null; reason: string | null; swap_with: number | null } | null;
    candidates: { id: number; name: string; role: string | null; shift: { start: string; end: string } }[];
};
type Props = {
    today: string;
    month: string;
    months: { value: string; label: string }[];
    weeks: { n: number; label: string; upcoming: boolean }[];
    week: number;
    period: { title: string; in_progress: boolean; late_minutes: number };
    columns: { date: string; weekday: string; day: number }[];
    filter: number | null;
    staff_options: { id: number; name: string }[];
    rows: Row[];
    cards: {
        on_shift: { value: number; of: number; delta: number; detail: string };
        late: { value: number; delta: number; detail: string };
        absent: { value: number; delta: number; detail: string };
        hours: { minutes: number; pct: number | null; partial: { days: number; of: number } | null; month_minutes: number };
    };
    can: { shifts: boolean; export: boolean; edit_user: boolean };
    detail: Detail | null;
    change: ChangeData | null;
};

/** Soft tile per status, as the design's legend; Extra is the one status the design does not have (same style, maple tint). */
type Key = Exclude<Status, 'none'> | 'not_in';
const STATUS: Record<Key, { label: string; cls: string; icon?: typeof CheckIcon; text?: string }> = {
    on_time: { label: 'On time', cls: 'bg-success-soft text-success', icon: CheckIcon },
    late: { label: 'Late', cls: 'bg-warning-soft text-warning', icon: ClockIcon },
    // Scheduled, past the threshold, not clocked in yet: counted as Late only once they really arrive late.
    not_in: { label: 'Not in yet', cls: 'bg-warning-soft text-warning', icon: ClockIcon },
    absent: { label: 'Absent', cls: 'bg-error-100 text-error-700', icon: XIcon },
    leave: { label: 'Leave', cls: 'bg-info-soft text-info', text: 'L' },
    off: { label: 'Off', cls: 'bg-secondary text-muted-foreground', icon: MinusIcon },
    extra: { label: 'Extra', cls: 'bg-primary-soft text-link', icon: PlusIcon },
    upcoming: { label: 'Upcoming', cls: 'border border-dashed border-input' },
};

/** The icon (or "L") inside a status tile. */
function Glyph({ s }: { s: (typeof STATUS)[keyof typeof STATUS] }) {
    if (s.icon) return <s.icon size={14} className="[&_path]:[stroke-width:2.4]" />;
    return s.text ? <span aria-hidden="true" className="text-[12px] font-bold">{s.text}</span> : null;
}

const hm = (m: number) => `${Math.floor(m / 60)}h ${String(m % 60).padStart(2, '0')}m`;
const signed = (n: number) => (n > 0 ? `+${n}` : n < 0 ? `−${-n}` : '0');
const initials = (name: string) =>
    name
        .split(/\s+/)
        .map((w) => w[0])
        .join('')
        .slice(0, 2)
        .toUpperCase();
/** A 'late' day with no clock-in is not late yet: it is waiting for them. */
const chipKey = (c: Chip): Key => (c.status === 'late' && !c.in ? 'not_in' : (c.status as Key));
const MARK = { swap: { glyph: '⇄', cls: 'text-info', text: 'Swapped shift' }, no_clock_out: { glyph: '!', cls: 'text-warning', text: 'No clock-out' } };

/** One day tile (28px). Swapped days and forgotten clock-outs carry a corner mark (a glyph, with the same words for screen readers). */
function DayChip({ chip, label, onClick }: { chip: Chip; label: string; onClick?: () => void }) {
    if (chip.status === 'none') {
        return (
            <span className="flex size-7 items-center justify-center text-muted-foreground">
                <span aria-hidden="true">—</span>
                <span className="sr-only">{label}: no schedule</span>
            </span>
        );
    }
    const s = STATUS[chipKey(chip)];
    const marks = [chip.change === 'swap' && MARK.swap, chip.no_clock_out && MARK.no_clock_out].filter(Boolean) as (typeof MARK.swap)[];
    const words = [s.label + (chipKey(chip) === 'late' && chip.late_minutes ? ` ${chip.late_minutes} min` : ''), ...marks.map((m) => m.text), chip.change === 'hours' && 'Different hours'].filter(Boolean).join(', ');
    const body = (
        <>
            <Glyph s={s} />
            {marks.map((m) => (
                <span key={m.text} aria-hidden="true" className={cn('absolute -top-1 -right-1 flex size-3.5 items-center justify-center rounded-full border border-border bg-card text-[9px] leading-none font-bold', m.cls)}>
                    {m.glyph}
                </span>
            ))}
            <span className="sr-only">{`${label}: ${words}`}</span>
        </>
    );
    const cls = cn('relative flex size-7 shrink-0 items-center justify-center rounded-md', s.cls);
    return onClick ? (
        <button type="button" onClick={onClick} title={`Change shift · ${words}`} className={cn(cls, 'cursor-pointer outline-none focus-visible:ring-3 focus-visible:ring-ring/30')}>
            {body}
        </button>
    ) : (
        <span title={words} className={cls}>
            {body}
        </span>
    );
}

function Delta({ children, up, down }: { children: React.ReactNode; up?: boolean; down?: boolean }) {
    return (
        <span className={cn('flex items-center gap-1 text-caption', up ? 'text-success' : down ? 'text-destructive' : 'text-muted-foreground')}>
            {up && <ArrowUpIcon size={12} aria-hidden="true" />}
            {down && <ArrowDownIcon size={12} aria-hidden="true" />}
            <b className="text-body-sm font-semibold">{children}</b>
        </span>
    );
}

function Kpi({ label, value, delta, note, helper }: { label: string; value: React.ReactNode; delta: React.ReactNode; note?: string; helper: string }) {
    return (
        <div className="flex min-w-0 flex-1 flex-col gap-1 rounded-[18px] bg-card p-4 shadow-e1">
            <span className="text-body-sm text-subtle-foreground">{label}</span>
            <span className="text-h2 font-bold text-foreground">{value}</span>
            <span className="flex items-center gap-1 whitespace-nowrap max-md:flex-wrap max-md:whitespace-normal">
                {delta}
                <span className="text-caption text-muted-foreground">vs previous period{note && ` · ${note}`}</span>
            </span>
            <span className="truncate text-caption text-muted-foreground">{helper}</span>
        </div>
    );
}

const here = '/reports/attendance';

export default function Attendance(p: Props) {
    const { auth } = usePage().props;
    const { rows, cards, can, detail, change } = p;
    // The view lives in the query string, so a reload or a shared link keeps it.
    const view = { month: p.month, week: p.week, staff: p.filter, open: detail?.user.id ?? null, dweek: detail?.week ?? null };
    const go = (patch: Partial<typeof view> & { change?: string | null }, only?: string[]) => {
        const q = Object.fromEntries(Object.entries({ ...view, ...patch }).filter(([, v]) => v != null && v !== ''));
        router.get(here, q, { preserveState: true, preserveScroll: true, ...(only && { only }) });
    };
    const [fixing, setFixing] = useState<{ day: DetailDay } | null>(null);
    const weekIndex = p.weeks.findIndex((w) => w.n === p.week);
    const openChange = (id: number, date: string) => go({ change: `${id}_${date}` }, ['change']);
    const legend: Key[] = ['on_time', 'late', ...(rows.some((r) => r.days.some((d) => chipKey(d) === 'not_in')) ? (['not_in'] as const) : []), 'absent', 'leave', 'off', 'upcoming', ...(rows.some((r) => r.days.some((d) => d.status === 'extra')) ? (['extra'] as const) : [])];
    const anySwap = rows.some((r) => r.days.some((d) => d.change === 'swap'));
    const anyOpen = rows.some((r) => r.days.some((d) => d.no_clock_out));
    const dayName = (iso: string) => new Date(`${iso}T00:00:00Z`).toLocaleDateString('en-GB', { weekday: 'short', day: 'numeric', month: 'short', timeZone: 'UTC' }).replace(/^(\w+) /, '$1, ');

    return (
        <>
            <Head title="Attendance" />
            <div className="flex flex-1 flex-col gap-5 px-4 pb-4 md:px-0 md:pb-px">
                <div className="flex flex-wrap items-center gap-3 md:flex-nowrap">
                    <div className="flex min-w-0 flex-1 flex-col gap-1 max-md:contents">
                        <h1 className="text-h1 text-foreground max-md:flex-1">Attendance</h1>
                        <p className="text-body text-muted-foreground max-md:order-last max-md:basis-full">
                            {p.period.title}
                            {p.period.in_progress && ' · in progress'} · late = more than {p.period.late_minutes} minutes after the scheduled start
                        </p>
                    </div>
                    <Select value={p.month} onValueChange={(month) => router.get(here, { month, ...(p.filter && { staff: p.filter }) }, { preserveScroll: true })}>
                        <SelectTrigger className="w-auto" aria-label="Month">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            {[...p.months].reverse().map((m) => (
                                <SelectItem key={m.value} value={m.value}>
                                    {m.label}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                    <ExportButton path={`${here}/export`} query={{ month: p.month, week: p.week, staff: p.filter }} />
                </div>

                <div className="grid grid-cols-2 gap-4 xl:grid-cols-4">
                    <Kpi label="On shift now" value={`${cards.on_shift.value} of ${cards.on_shift.of}`} delta={<Delta>{signed(cards.on_shift.delta)}</Delta>} helper={cards.on_shift.detail} />
                    <Kpi label="Late this week" value={cards.late.value} delta={<Delta>{signed(cards.late.delta)}</Delta>} helper={cards.late.detail} />
                    <Kpi label="Absent this week" value={cards.absent.value} delta={<Delta>{signed(cards.absent.delta)}</Delta>} helper={cards.absent.detail} />
                    <Kpi
                        label="Hours this week"
                        value={hm(cards.hours.minutes)}
                        delta={cards.hours.pct === null ? <Delta>—</Delta> : <Delta up={cards.hours.pct > 0} down={cards.hours.pct < 0}>{Math.abs(cards.hours.pct)}%</Delta>}
                        note={cards.hours.partial ? (cards.hours.partial.days ? `${cards.hours.partial.days} completed ${cards.hours.partial.days === 1 ? 'day' : 'days'}` : 'no completed day yet') : undefined}
                        helper={`Month to date ${hm(cards.hours.month_minutes)}`}
                    />
                </div>

                <div className="flex flex-1 flex-col gap-4 rounded-[20px] bg-card p-5 shadow-e1">
                    <div className="flex items-center gap-3">
                        <IconButton variant="outline" size="md" className="size-6 max-md:size-10 [&_svg]:size-4" aria-label="Previous week" disabled={weekIndex <= 0} icon={<ChevronLeftIcon />} onClick={() => go({ week: p.weeks[weekIndex - 1].n })} />
                        <Tabs label="Weeks" value={String(p.week)} onValueChange={(w) => go({ week: Number(w), open: null, dweek: null })} items={p.weeks.map((w) => ({ value: String(w.n), label: w.label, disabled: w.upcoming }))} />
                        <IconButton variant="outline" size="md" className="size-6 max-md:size-10 [&_svg]:size-4" aria-label="Next week" disabled={weekIndex >= p.weeks.length - 1 || p.weeks[weekIndex + 1].upcoming} icon={<ArrowRightIcon />} onClick={() => go({ week: p.weeks[weekIndex + 1].n })} />
                        <span className="flex-1" />
                        <Select value={p.filter ? String(p.filter) : 'all'} onValueChange={(v) => go({ staff: v === 'all' ? null : Number(v) })}>
                            <SelectTrigger className="w-auto" aria-label="Staff">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="all">All staff</SelectItem>
                                {p.staff_options.map((s) => (
                                    <SelectItem key={s.id} value={String(s.id)}>
                                        {s.name}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </div>

                    <ul aria-label="Legend" className="flex flex-wrap items-center gap-3">
                        {legend.map((k) => (
                            <li key={k} className="flex items-center gap-1.5 text-caption text-subtle-foreground">
                                <span aria-hidden="true" className={cn('flex size-7 items-center justify-center rounded-md', STATUS[k].cls)}>
                                    <Glyph s={STATUS[k]} />
                                </span>
                                {STATUS[k].label}
                            </li>
                        ))}
                        {anySwap && (
                            <li className="flex items-center gap-1.5 text-caption text-subtle-foreground">
                                <span aria-hidden="true" className="flex size-3.5 items-center justify-center rounded-full border border-border bg-card text-[9px] font-bold text-info">⇄</span>Swapped shift
                            </li>
                        )}
                        {anyOpen && (
                            <li className="flex items-center gap-1.5 text-caption text-subtle-foreground">
                                <span aria-hidden="true" className="flex size-3.5 items-center justify-center rounded-full border border-border bg-card text-[9px] font-bold text-warning">!</span>No clock-out
                            </li>
                        )}
                    </ul>

                    <div className="overflow-x-auto rounded-xl border border-border">
                        <table className="w-full table-fixed border-collapse text-body">
                            <caption className="sr-only">Attendance of {p.period.title}</caption>
                            <colgroup>
                                {[256, 280, 100, 70, 120, 130].map((w) => (
                                    <col key={w} style={{ width: w }} />
                                ))}
                                <col />
                            </colgroup>
                            <thead>
                                <tr className="h-12 bg-muted text-left text-overline font-medium text-muted-foreground [&>th]:px-0 [&>th]:font-medium [&>th:first-child]:pl-4">
                                    <th scope="col">Staff</th>
                                    <th scope="col" className="align-top pt-2">
                                        <div className="flex gap-2">
                                            {p.columns.map((c) => (
                                                <span key={c.date} className="flex w-7 flex-col items-center leading-tight">
                                                    <span className="text-caption">{c.weekday.slice(0, 2)}</span>
                                                    <b className={cn('text-[11px] font-semibold', c.date === p.today ? 'text-link' : 'text-foreground')}>{c.day}</b>
                                                </span>
                                            ))}
                                        </div>
                                    </th>
                                    <th scope="col">Present</th>
                                    <th scope="col">Late</th>
                                    <th scope="col">Hours (week)</th>
                                    <th scope="col">Month to date</th>
                                    <th aria-hidden="true" />
                                </tr>
                            </thead>
                            <tbody>
                                {rows.map((r) => (
                                    <tr key={r.id} className={cn('h-[63px] border-t border-border', r.id === auth.user.id ? 'bg-secondary' : 'bg-card', !r.active && 'text-muted-foreground')}>
                                        <td className="pl-4">
                                            <button type="button" onClick={() => go({ open: r.id, dweek: p.week }, ['detail'])} aria-label={`Open ${r.name}`} className="flex w-full items-center gap-2.5 rounded-md text-left outline-none focus-visible:ring-3 focus-visible:ring-ring/30">
                                                <Avatar size="sm">
                                                    {r.photo_url && <AvatarImage src={r.photo_url} alt="" />}
                                                    <AvatarFallback>{initials(r.name)}</AvatarFallback>
                                                </Avatar>
                                                <span className="flex flex-col gap-0">
                                                    <span className="text-body-strong">
                                                        {r.name}
                                                        {!r.active && <span className="ml-1.5 text-caption font-normal text-muted-foreground">Inactive</span>}
                                                    </span>
                                                    <span className="flex items-center gap-1.5">
                                                        <Badge tone={r.role === 'Kasir' ? 'primary' : 'warning'}>{r.role ?? 'No role'}</Badge>
                                                        <span className="text-caption text-muted-foreground">{r.schedule ?? 'No schedule'}</span>
                                                    </span>
                                                </span>
                                            </button>
                                        </td>
                                        <td>
                                            <div className="flex gap-2">
                                                {r.days.map((d) => (
                                                    <DayChip key={d.date} chip={d} label={`${r.name}, ${dayName(d.date)}`} onClick={can.shifts && r.active ? () => openChange(r.id, d.date) : undefined} />
                                                ))}
                                            </div>
                                        </td>
                                        <td>{r.scheduled ? `${r.present} / ${r.scheduled}` : '—'}</td>
                                        <td className={r.late ? 'text-warning' : undefined}>{r.late}</td>
                                        <td className="text-body-strong">{hm(r.minutes)}</td>
                                        <td className="text-subtle-foreground">{hm(r.month_minutes)}</td>
                                        <td aria-hidden="true" />
                                    </tr>
                                ))}
                                {rows.length === 0 && (
                                    <tr>
                                        <td colSpan={7} className="h-24 text-center text-muted-foreground">
                                            No staff to show.
                                        </td>
                                    </tr>
                                )}
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            {detail && <StaffSheet detail={detail} can={can} month={p.month} onWeek={(n) => go({ dweek: n }, ['detail'])} onClose={() => go({ open: null, dweek: null }, ['detail'])} onChange={(date) => openChange(detail.user.id, date)} onFix={(day) => setFixing({ day })} />}
            {fixing && detail && <FixDialog user={detail.user} day={fixing.day} onClose={() => setFixing(null)} />}
            {change && <ChangeDialog key={`${change.user.id}_${change.date}`} data={change} view={view} onClose={() => go({ change: null }, ['change'])} />}
        </>
    );
}

function StaffSheet({ detail, can, month, onWeek, onClose, onChange, onFix }: { detail: Detail; can: Props['can']; month: string; onWeek: (n: number) => void; onClose: () => void; onChange: (date: string) => void; onFix: (d: DetailDay) => void }) {
    const u = detail.user;
    const s = detail.summary;
    const canEdit = can.shifts && u.active;

    return (
        <Sheet open onOpenChange={(o) => !o && onClose()}>
            <SheetContent close={false} style={{ width: 560, maxWidth: '100%' }} className="gap-5 overflow-y-auto border-l-0 p-7 sm:max-w-none lg:max-w-none">
                <div className="flex items-center gap-3">
                    <Avatar size="lg">
                        {u.photo_url && <AvatarImage src={u.photo_url} alt="" />}
                        <AvatarFallback>{initials(u.name)}</AvatarFallback>
                    </Avatar>
                    <div className="flex min-w-0 flex-1 flex-col gap-0.5">
                        <SheetTitle className="text-h3">{u.name}</SheetTitle>
                        <SheetDescription asChild>
                            <div className="flex items-center gap-1.5">
                                <Badge tone={u.role === 'Kasir' ? 'primary' : 'warning'}>{u.role ?? 'No role'}</Badge>
                                <span className="truncate text-caption text-muted-foreground">{u.schedule ? `Schedule ${u.schedule}` : 'No schedule'}</span>
                            </div>
                        </SheetDescription>
                    </div>
                    <SheetClose asChild>
                        <IconButton variant="ghost" icon={<XIcon />} aria-label="Close" />
                    </SheetClose>
                </div>

                <dl className="flex gap-3 rounded-2xl bg-secondary p-4">
                    {[
                        ['Present', `${s.present} of ${s.scheduled}`, ''],
                        ['Late', `${s.late} ${s.late === 1 ? 'time' : 'times'}`, s.late ? 'text-warning' : ''],
                        ['Hours', hm(s.minutes), ''],
                        ['Month to date', hm(s.month_minutes), ''],
                    ].map(([k, v, tone]) => (
                        <div key={k} className="flex flex-1 flex-col">
                            <dt className="text-caption text-muted-foreground">{k}</dt>
                            <dd className={cn('text-h4 text-foreground', tone)}>{v}</dd>
                        </div>
                    ))}
                </dl>

                <div className="flex items-center gap-2">
                    <IconButton variant="outline" className="size-6 [&_svg]:size-4" aria-label="Previous week" disabled={detail.week <= 1} icon={<ChevronLeftIcon />} onClick={() => onWeek(detail.week - 1)} />
                    <span className="flex-1 text-center text-body-strong">{detail.title}</span>
                    <IconButton variant="outline" className="size-6 [&_svg]:size-4" aria-label="Next week" disabled={detail.week >= detail.weeks} icon={<ArrowRightIcon />} onClick={() => onWeek(detail.week + 1)} />
                </div>

                <div className="overflow-hidden rounded-2xl border border-border">
                    <table className="w-full table-fixed text-body">
                        <caption className="sr-only">{detail.title}</caption>
                        <colgroup>
                            <col style={{ width: 118 }} />
                            <col style={{ width: 68 }} />
                            <col style={{ width: 68 }} />
                            <col style={{ width: 78 }} />
                            <col />
                        </colgroup>
                        <thead>
                            <tr className="h-[34px] text-left text-overline font-medium text-muted-foreground [&>th]:font-medium [&>th:first-child]:pl-4">
                                <th scope="col">Day</th>
                                <th scope="col">In</th>
                                <th scope="col">Out</th>
                                <th scope="col">Hours</th>
                                <th scope="col">
                                    <span className="sr-only">Status</span>
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            {detail.days.map((d) => {
                                const fixable = canEdit && d.records.length > 0;
                                const addable = canEdit && d.addable && d.records.length === 0;
                                const time = (v: string | null, late?: boolean, first?: boolean) =>
                                    addable && first ? (
                                        <button type="button" onClick={() => onFix(d)} aria-label={`Add In/Out, ${d.label}`} title="Add a missing record" className="rounded-sm text-caption text-muted-foreground underline decoration-dotted decoration-1 underline-offset-4 outline-none hover:decoration-solid focus-visible:ring-3 focus-visible:ring-ring/30">
                                            Add
                                        </button>
                                    ) : fixable ? (
                                        <button type="button" onClick={() => onFix(d)} aria-label={`Fix In/Out, ${d.label}`} title="Fix In/Out" className={cn('rounded-sm underline decoration-dotted decoration-1 underline-offset-4 outline-none hover:decoration-solid focus-visible:ring-3 focus-visible:ring-ring/30', late ? 'text-warning decoration-warning/50' : 'decoration-muted-foreground/50')}>
                                            {v ?? '—'}
                                        </button>
                                    ) : (
                                        <span className={late ? 'text-warning' : undefined}>{v ?? '—'}</span>
                                    );

                                return (
                                    <tr key={d.date} className="h-[49px] border-t border-border">
                                        <th scope="row" className="pl-4 text-left text-body-strong">
                                            {d.label}
                                        </th>
                                        <td>{time(d.in, d.status === 'late' && !!d.in, true)}</td>
                                        <td>{time(d.out)}</td>
                                        <td>{d.in ? hm(d.minutes) : '—'}</td>
                                        <td className="pr-4">
                                            <div className="flex items-center justify-end gap-1.5">
                                                <span className="truncate text-caption text-muted-foreground">{d.note}</span>
                                                <DayChip chip={{ ...d, in: !!d.in }} label={`${u.name}, ${d.label}`} onClick={canEdit ? () => onChange(d.date) : undefined} />
                                            </div>
                                        </td>
                                    </tr>
                                );
                            })}
                        </tbody>
                    </table>
                </div>

                <div className="flex justify-end gap-2.5">
                    {can.edit_user && (
                        <Button variant="outline" asChild>
                            <Link href={`/users?edit=${u.id}`}>
                                <CalendarDIcon /> Edit schedule
                            </Link>
                        </Button>
                    )}
                    {can.export && (
                        <Button asChild>
                            <a href={`${here}/export?${new URLSearchParams({ month, open: String(u.id) })}`}>
                                <ReceiptIcon /> Export
                            </a>
                        </Button>
                    )}
                </div>
            </SheetContent>
        </Sheet>
    );
}

/** In/Out of one record, as the Owner's fix-up. A day with several records asks which one; a day with none adds the missing record. */
function FixDialog({ user, day, onClose }: { user: Detail['user']; day: DetailDay; onClose: () => void }) {
    const adding = day.records.length === 0;
    const [pick, setPick] = useState(day.records[0]?.id ?? 0);
    const rec = day.records.find((r) => r.id === pick) ?? day.records[0] ?? { id: 0, in: '', out: '', auto_closed: false };
    const form = useForm({ user_id: user.id, clock_in_at: rec.in, clock_out_at: rec.out ?? '' });
    const choose = (id: number) => {
        const r = day.records.find((x) => x.id === id)!;
        setPick(id);
        form.setData({ clock_in_at: r.in, clock_out_at: r.out ?? '' });
        form.clearErrors();
    };

    return (
        <PosDialog onOpenChange={(o) => !o && onClose()} width={420} title={`${adding ? 'Add In / Out' : 'Fix In / Out'} · ${day.label}`} subtitle={user.name}>
            <form
                className="flex flex-col gap-4"
                onSubmit={(e) => {
                    e.preventDefault();
                    form.transform((d) => ({ ...d, clock_out_at: d.clock_out_at || null }));
                    const opts = { preserveScroll: true, onSuccess: onClose };
                    adding ? form.post('/attendances', opts) : form.put(`/attendances/${rec.id}`, opts);
                }}
            >
                {day.records.length > 1 && (
                    <div className="flex flex-col gap-1.5">
                        <span className="text-body-strong" id="fix-record">
                            Record
                        </span>
                        <Select value={String(pick)} onValueChange={(v) => choose(Number(v))}>
                            <SelectTrigger aria-labelledby="fix-record">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                {day.records.map((r, i) => (
                                    <SelectItem key={r.id} value={String(r.id)}>
                                        {`${i + 1}. ${r.in.slice(11)}–${r.out ? r.out.slice(11) : 'open'}`}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </div>
                )}
                <Input label="Clock in" type="datetime-local" value={form.data.clock_in_at} onChange={(e) => form.setData('clock_in_at', e.target.value)} error={form.errors.clock_in_at || (adding ? form.errors.user_id : undefined)} />
                <Input label="Clock out" type="datetime-local" value={form.data.clock_out_at} onChange={(e) => form.setData('clock_out_at', e.target.value)} error={form.errors.clock_out_at} helper={adding ? 'Nobody clocked in this day. Leave empty while the person is still on shift.' : rec.out === null ? 'Leave empty while the person is still on shift.' : undefined} />
                <div className="flex justify-end gap-2.5">
                    <Button type="button" variant="secondary" onClick={onClose}>
                        Cancel
                    </Button>
                    <Button type="submit" loading={form.processing}>
                        <CheckIcon /> {adding ? 'Add record' : 'Save times'}
                    </Button>
                </div>
            </form>
        </PosDialog>
    );
}

const KINDS = [
    ['usual', 'Usual shift'],
    ['hours', 'Different hours'],
    ['off', 'Day off'],
    ['leave', 'Leave'],
    ['swap', 'Swap with another staff'],
] as const;

function ChangeDialog({ data, view, onClose }: { data: ChangeData; view: { month: string; week: number; staff: number | null; open: number | null; dweek: number | null }; onClose: () => void }) {
    const cur = data.current;
    const first = (n: string) => n.split(' ')[0];
    const form = useForm({
        user_id: data.user.id,
        date: data.date,
        kind: cur?.kind ?? 'usual',
        start: cur?.start ?? data.usual?.start ?? '',
        end: cur?.end ?? data.usual?.end ?? '',
        swap_with: cur?.swap_with ? String(cur.swap_with) : (data.candidates[0] ? String(data.candidates[0].id) : ''),
        reason: cur?.reason ?? '',
        ...Object.fromEntries(Object.entries(view).filter(([, v]) => v != null)),
    });
    const err = form.errors as Record<string, string>;
    const they = data.candidates.find((c) => String(c.id) === form.data.swap_with);
    const canSwap = data.candidates.length > 0 && !!data.mine;
    const range = (s: { start: string; end: string } | null) => (s ? `${s.start}–${s.end}` : '—');
    const sub: Record<string, string> = {
        usual: data.usual ? range(data.usual) : data.usual_off ? 'Day off' : 'No usual shift',
        hours: 'e.g. overtime or a short day',
        off: 'Not expected at work',
        leave: 'Sick or permission, not counted as absent',
        swap: canSwap ? 'Both shifts change for this day' : data.mine ? 'Nobody else works that day' : `${first(data.user.name)} does not work that day`,
    };

    return (
        <PosDialog onOpenChange={(o) => !o && onClose()} width={540} title={`Change shift · ${data.label}`} subtitle={`${data.user.name} · ${data.user.role ?? 'No role'} · usual shift ${data.usual ? range(data.usual) : data.usual_off ? 'day off' : 'none'}`}>
            <form
                className="flex flex-col gap-5"
                onSubmit={(e) => {
                    e.preventDefault();
                    form.transform((d) => ({ ...d, start: d.kind === 'hours' ? d.start : null, end: d.kind === 'hours' ? d.end : null, swap_with: d.kind === 'swap' ? d.swap_with : null }));
                    form.post('/reports/attendance/day', { preserveScroll: true });
                }}
            >
                <RadioGroupPrimitive.Root value={form.data.kind} onValueChange={(v) => form.setData('kind', v)} aria-label="Change" className="flex flex-col rounded-2xl border border-border px-4 py-1">
                    {KINDS.map(([k, label]) => {
                        const disabled = k === 'swap' && !canSwap;
                        return (
                            <div key={k} className="flex flex-col gap-2.5 border-t border-border py-3 first:border-t-0">
                                <div className="flex items-center gap-3">
                                    <RadioGroupPrimitive.Item
                                        id={`kind-${k}`}
                                        value={k}
                                        disabled={disabled}
                                        className="size-5 shrink-0 rounded-full border-[1.5px] border-input bg-card outline-none hover:border-maple-300 focus-visible:ring-3 focus-visible:ring-ring/30 disabled:cursor-not-allowed disabled:opacity-50 data-[state=checked]:border-[6px] data-[state=checked]:border-primary"
                                    />
                                    <label htmlFor={`kind-${k}`} className={cn('flex-1 text-body select-none', disabled && 'opacity-50')}>
                                        {label}
                                    </label>
                                    <span className="text-caption text-muted-foreground">{sub[k]}</span>
                                </div>
                                {k === 'hours' && form.data.kind === 'hours' && (
                                    <div className="flex items-start gap-3 pl-8">
                                        <Input label="From" type="time" value={form.data.start} onChange={(e) => form.setData('start', e.target.value)} error={err.start} />
                                        <Input label="Until" type="time" value={form.data.end} onChange={(e) => form.setData('end', e.target.value)} />
                                    </div>
                                )}
                                {k === 'swap' && form.data.kind === 'swap' && canSwap && (
                                    <>
                                        <div className="flex flex-col gap-1.5">
                                            <span className="text-body-strong" id="swap-with">
                                                Swap with
                                            </span>
                                            <Select value={form.data.swap_with} onValueChange={(v) => form.setData('swap_with', v)}>
                                                <SelectTrigger aria-labelledby="swap-with" aria-invalid={!!err.swap_with}>
                                                    <SelectValue />
                                                </SelectTrigger>
                                                <SelectContent>
                                                    {data.candidates.map((c) => (
                                                        <SelectItem key={c.id} value={String(c.id)}>
                                                            {c.name} · {range(c.shift)}
                                                        </SelectItem>
                                                    ))}
                                                </SelectContent>
                                            </Select>
                                            {err.swap_with && <span className="text-caption text-destructive">{err.swap_with}</span>}
                                        </div>
                                        {they && (
                                            <div aria-label="Result of the swap" className="flex gap-2.5 rounded-xl bg-secondary p-3">
                                                <div className="flex flex-1 flex-col">
                                                    <span className="text-caption text-muted-foreground">{first(data.user.name)} on {data.short}</span>
                                                    <span className="text-body-strong">{range(they.shift)}</span>
                                                </div>
                                                <div className="flex flex-1 flex-col">
                                                    <span className="text-caption text-muted-foreground">{first(they.name)} on {data.short}</span>
                                                    <span className="text-body-strong">{range(data.mine)}</span>
                                                </div>
                                            </div>
                                        )}
                                    </>
                                )}
                            </div>
                        );
                    })}
                </RadioGroupPrimitive.Root>
                {(err.kind || err.user || (err.swap_with && form.data.kind !== 'swap')) && <p role="alert" className="-mt-2 text-caption text-destructive">{err.kind ?? err.user ?? err.swap_with}</p>}
                <Input label="Reason (optional)" value={form.data.reason} maxLength={200} onChange={(e) => form.setData('reason', e.target.value)} error={err.reason} />
                <p className="text-caption text-muted-foreground">Only this day changes; the usual shift in Users stays. The day shows a swap mark in Attendance and the change is written to the audit log.</p>
                <div className="flex justify-end gap-2.5">
                    <Button type="button" variant="secondary" onClick={onClose}>
                        Cancel
                    </Button>
                    <Button type="submit" loading={form.processing}>
                        <CheckIcon /> Save change
                    </Button>
                </div>
            </form>
        </PosDialog>
    );
}
