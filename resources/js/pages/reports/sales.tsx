import { Head, router } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { ArrowDownIcon, ArrowUpIcon, CalendarDIcon, ChevronDownIcon, ChevronLeftIcon, ChevronRightIcon, TrashIcon } from '@/components/icons';
import { MenuPhoto } from '@/components/maple/menu-photo';
import { EmptyState } from '@/components/maple/empty-state';
import { ExportButton } from '@/components/maple/export-button';
import { Bar, BarChart, XAxis } from 'recharts';
import { Button } from '@/components/ui/button';
import { ChartContainer, ChartTooltip } from '@/components/ui/chart';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Tabs } from '@/components/ui/tabs';
import { formatRupiah, jt } from '@/lib/money';
import { cn } from '@/lib/utils';

type Stat = { value: number; change_pct: number | null };
type Point = { label: string; date: string; prev_date: string; net: number; prev: number };
type Item = { id: number; name: string; qty: number; revenue: number; photo_url: string | null };
type Props = {
    today: string;
    filters: { range: 'today' | 'week' | 'month' | 'custom'; from: string; to: string };
    range: { from: string; to: string; days: number };
    previous: { from: string; to: string };
    kpis: { gross: Stat; net: Stat; orders: Stat; portions: Stat; average: Stat; refunds: { value: number; count: number }; dine_in: number; takeaway: number };
    breakdown: { gross: number; discounts: number; promo_discounts: number; service: number; tax: number; rounding: number; total: number; refunds: number; net: number };
    methods: { name: string; total: number; share: number }[];
    chart: Point[];
    top_items: { qty: Item[]; revenue: Item[] };
    bundles: Item[];
    promos: { id: number; name: string; qty: number; discount: number }[];
};

const MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
const PRESETS = [['today', 'Today'], ['week', 'This week'], ['month', 'This month'], ['custom', 'Custom range']] as const;
const day = (iso: string) => Number(iso.slice(8));
const month = (iso: string) => MONTHS[Number(iso.slice(5, 7)) - 1];
const full = (iso: string) => `${day(iso)} ${month(iso).slice(0, 3)} ${iso.slice(0, 4)}`;
/** "1–10 December 2026" / "28 November – 3 December 2026" / "10 December 2026". */
const span = (a: string, b: string) => {
    if (a === b) return `${day(a)} ${month(a)} ${a.slice(0, 4)}`;
    if (a.slice(0, 7) === b.slice(0, 7)) return `${day(a)}–${day(b)} ${month(b)} ${b.slice(0, 4)}`;
    return `${day(a)} ${month(a)}${a.slice(0, 4) === b.slice(0, 4) ? '' : ` ${a.slice(0, 4)}`} – ${day(b)} ${month(b)} ${b.slice(0, 4)}`;
};
/** "1–10 Dec" (legend). */
const shortSpan = (a: string, b: string) => span(a, b).replace(/ 20\d\d$/, '').replace(/(January|February|March|April|May|June|July|August|September|October|November|December)/g, (m) => m.slice(0, 3));
const iso = (y: number, m: number, d: number) => `${y}-${String(m + 1).padStart(2, '0')}-${String(d).padStart(2, '0')}`;

function Trend({ pct }: { pct: number | null }) {
    if (pct === null) return null;
    const up = pct >= 0;
    return (
        <span className={cn('flex items-center gap-1 text-caption', up ? 'text-success' : 'text-destructive')}>
            {up ? <ArrowUpIcon size={12} aria-hidden="true" /> : <ArrowDownIcon size={12} aria-hidden="true" />}
            <b className="text-body-sm font-semibold">{Math.abs(pct).toString().replace('.', ',')}%</b>
            <span className="text-muted-foreground">vs previous period</span>
        </span>
    );
}

function Kpi({ label, value, pct, helper, title }: { label: string; value: string; pct?: number | null; helper: string; title?: string }) {
    return (
        <div title={title} className="flex min-w-0 flex-1 flex-col gap-1 rounded-[18px] bg-card p-4 shadow-e1">
            <span className="text-body-sm text-subtle-foreground">{label}</span>
            <span className="text-h2 font-bold text-foreground">{value}</span>
            {pct !== undefined && <Trend pct={pct} />}
            <span className="text-caption text-muted-foreground">{helper}</span>
        </div>
    );
}

function Card({ title, aside, className, children }: { title: string; aside?: React.ReactNode; className?: string; children: React.ReactNode }) {
    return (
        <section aria-label={title} className={cn('flex flex-col gap-4 rounded-xl bg-card p-5 shadow-e1', className)}>
            <div className="flex flex-wrap items-center gap-3">
                <h2 className="min-w-max flex-1 text-h4 text-foreground">{title}</h2>
                {aside}
            </div>
            {children}
        </section>
    );
}

function Bars({ rows }: { rows: { name: string; total: number; share: number }[] }) {
    const tones = ['bg-chart-1', 'bg-chart-2', 'bg-chart-3', 'bg-chart-4'];
    return (
        <ul className="flex flex-col gap-3.5">
            {rows.map((r, i) => (
                <li key={r.name} className="flex flex-col gap-1.5">
                    <div className="flex items-center gap-2 text-body">
                        <span aria-hidden="true" className={cn('size-2 rounded-full', tones[i % 4])} />
                        <span className="flex-1">{r.name}</span>
                        <span className="text-body-sm text-subtle-foreground">{jt(r.total)}</span>
                        <span className="w-9 text-right font-medium">{r.share}%</span>
                    </div>
                    <div className="h-2 rounded-full bg-secondary">
                        <div className={cn('h-2 rounded-full', tones[i % 4])} style={{ width: `${r.share}%` }} />
                    </div>
                </li>
            ))}
        </ul>
    );
}

function Calendar({ year, month: m, from, to, onPick }: { year: number; month: number; from: string; to: string; onPick: (d: string) => void }) {
    const lead = (new Date(Date.UTC(year, m, 1)).getUTCDay() + 6) % 7; // Monday first
    const dim = new Date(Date.UTC(year, m + 1, 0)).getUTCDate();
    const cells = [...Array(lead).fill(null), ...Array.from({ length: dim }, (_, i) => i + 1)];
    return (
        <div role="grid" aria-label={`${MONTHS[m]} ${year}`} className="grid w-[252px] grid-cols-7 content-start">
            {['Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa', 'Su'].map((w) => (
                <span key={w} className="flex h-8 items-center justify-center text-caption text-muted-foreground">
                    {w}
                </span>
            ))}
            {cells.map((d, i) => {
                if (d === null) return <span key={i} />;
                const id = iso(year, m, d);
                const edge = id === from || id === to;
                const inside = id >= from && id <= to;
                return (
                    <button
                        key={i}
                        type="button"
                        onClick={() => onPick(id)}
                        aria-label={full(id)}
                        aria-pressed={edge}
                        className="flex h-[42px] items-center outline-none focus-visible:ring-3 focus-visible:ring-ring/30"
                    >
                        <span className={cn('flex h-[34px] w-full items-center justify-center text-[14px]', inside && 'bg-maple-100 text-link', id === from && 'rounded-l-full', id === to && 'rounded-r-full')}>
                            <span className={cn('flex size-8 items-center justify-center rounded-full', edge && 'bg-primary font-semibold text-primary-foreground')}>{d}</span>
                        </span>
                    </button>
                );
            })}
        </div>
    );
}

/** Range picker of the design: presets on the left, two months to pick a custom range (up to 1 year), Cancel / Apply. */
function RangePicker({ filters, today }: { filters: Props['filters']; today: string }) {
    const [open, setOpen] = useState(false);
    const [range, setRange] = useState({ from: filters.from, to: filters.to });
    const [preset, setPreset] = useState(filters.range);
    const [anchor, setAnchor] = useState<string | null>(null); // first click of a custom range
    const [view, setView] = useState(() => ({ y: Number(filters.to.slice(0, 4)), m: Number(filters.to.slice(5, 7)) - 1 })); // right-hand month
    const box = useRef<HTMLDivElement>(null);
    useEffect(() => {
        if (!open) return;
        const away = (e: MouseEvent) => !box.current?.contains(e.target as Node) && setOpen(false);
        const esc = (e: KeyboardEvent) => e.key === 'Escape' && setOpen(false);
        document.addEventListener('mousedown', away);
        document.addEventListener('keydown', esc);
        return () => {
            document.removeEventListener('mousedown', away);
            document.removeEventListener('keydown', esc);
        };
    }, [open]);

    const choose = (p: (typeof PRESETS)[number][0]) => {
        setPreset(p);
        if (p === 'custom') return;
        const t = new Date(`${today}T00:00:00Z`);
        const back = p === 'week' ? (t.getUTCDay() + 6) % 7 : t.getUTCDate() - 1;
        const start = p === 'today' ? t : new Date(t.getTime() - back * 864e5);
        setRange({ from: start.toISOString().slice(0, 10), to: today });
        setAnchor(null);
    };
    const pick = (d: string) => {
        setPreset('custom');
        if (anchor === null) {
            setAnchor(d);
            setRange({ from: d, to: d });
        } else {
            setAnchor(null);
            setRange(d < anchor ? { from: d, to: anchor } : { from: anchor, to: d });
        }
    };
    const days = Math.round((Date.parse(range.to) - Date.parse(range.from)) / 864e5) + 1;
    const tooLong = days > 366;
    const apply = () => {
        setOpen(false);
        router.get('/reports/sales', preset === 'custom' ? { range: 'custom', ...range } : { range: preset }, { preserveScroll: true });
    };
    const left = view.m === 0 ? { y: view.y - 1, m: 11 } : { y: view.y, m: view.m - 1 };
    const step = (n: number) => setView(({ y, m }) => ({ y: y + Math.floor((m + n) / 12), m: (m + n + 12) % 12 }));

    return (
        <div ref={box} className="relative">
            <button
                type="button"
                aria-haspopup="dialog"
                aria-expanded={open}
                onClick={() => setOpen(!open)}
                className="flex h-[38px] max-md:min-h-10 items-center gap-2 rounded-full border border-border bg-card px-3 text-body whitespace-nowrap text-foreground outline-none hover:bg-secondary focus-visible:border-ring focus-visible:ring-3 focus-visible:ring-ring/30 aria-expanded:border-maple-300 aria-expanded:bg-card aria-expanded:shadow-[inset_0_0_0_1px_var(--color-maple-300)]"
            >
                <CalendarDIcon size={16} aria-hidden="true" />
                {full(filters.from)} – {full(filters.to)}
                <ChevronDownIcon className={cn('size-3.5', open && 'rotate-180')} aria-hidden="true" />
            </button>
            {open && (
                <div role="dialog" aria-label="Date range" className="absolute top-[calc(100%+8px)] right-0 z-50 flex w-[735px] flex-col rounded-xl border border-border bg-popover shadow-e3">
                    <div className="flex gap-4 px-4 pt-4 pb-3">
                        <ul className="flex w-[165px] shrink-0 flex-col border-r border-border pr-4">
                            {PRESETS.map(([p, label]) => (
                                <li key={p}>
                                    <button type="button" onClick={() => choose(p)} aria-pressed={preset === p} className={cn('h-[38px] w-full rounded-md px-3 text-left text-body outline-none focus-visible:ring-3 focus-visible:ring-ring/30', preset === p ? 'bg-accent font-medium text-accent-foreground' : 'text-foreground hover:bg-secondary')}>
                                        {label}
                                    </button>
                                </li>
                            ))}
                        </ul>
                        <div className="flex flex-col gap-1">
                            <div className="relative flex gap-4">
                                <button type="button" aria-label="Previous month" onClick={() => step(-1)} className="absolute left-0 flex size-7 items-center justify-center rounded-full hover:bg-secondary">
                                    <ChevronLeftIcon size={16} />
                                </button>
                                <span className="w-[252px] text-center text-body-strong leading-7">{MONTHS[left.m]} {left.y}</span>
                                <span className="w-[252px] text-center text-body-strong leading-7">{MONTHS[view.m]} {view.y}</span>
                                <button type="button" aria-label="Next month" onClick={() => step(1)} className="absolute right-0 flex size-7 items-center justify-center rounded-full hover:bg-secondary">
                                    <ChevronRightIcon size={16} />
                                </button>
                            </div>
                            <div className="flex gap-4">
                                <Calendar year={left.y} month={left.m} from={range.from} to={range.to} onPick={pick} />
                                <Calendar year={view.y} month={view.m} from={range.from} to={range.to} onPick={pick} />
                            </div>
                        </div>
                    </div>
                    <div className="flex items-center gap-2.5 border-t border-border px-4 pt-3 pb-[17px]">
                        <div className="flex flex-1 flex-col">
                            <span className="text-body-strong">{full(range.from)} – {full(range.to)}</span>
                            <span className={cn('text-caption', tooLong ? 'text-destructive' : 'text-muted-foreground')}>{days} {days === 1 ? 'day' : 'days'} · any range up to 1 year</span>
                        </div>
                        <Button variant="secondary" onClick={() => setOpen(false)}>
                            Cancel
                        </Button>
                        <Button onClick={apply} disabled={tooLong}>
                            Apply
                        </Button>
                    </div>
                </div>
            )}
        </div>
    );
}

function Chart({ points, hourly, previous }: { points: Point[]; hourly: boolean; previous: Props['previous'] }) {
    const reduceMotion = typeof window !== 'undefined' && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    if (points.length === 0) return <p className="py-12 text-center text-body text-muted-foreground">No sales in this period.</p>;
    return (
        <div role="img" aria-label={hourly ? 'Net sales per hour' : 'Net sales per day'}>
            <ChartContainer config={{ net: { label: 'Net sales', color: 'var(--color-primary)' }, prev: { label: 'Previous period', color: 'var(--color-maple-200)' } }} className="aspect-auto h-[125px] w-full">
                <BarChart data={points} barGap={4} margin={{ top: 0, right: 0, left: 0, bottom: 0 }}>
                    <XAxis dataKey="label" tickLine={false} axisLine={false} tickMargin={6} interval="preserveStartEnd" />
                    <ChartTooltip cursor={false} allowEscapeViewBox={{ x: false, y: true }} content={<Tip />} />
                    <Bar dataKey="net" className="bar-net" fill="var(--color-net)" radius={8} maxBarSize={14} minPointSize={2} isAnimationActive={!reduceMotion} />
                    <Bar dataKey="prev" fill="var(--color-prev)" radius={8} maxBarSize={14} minPointSize={2} isAnimationActive={!reduceMotion} />
                </BarChart>
            </ChartContainer>
            <span className="sr-only">Compared with {span(previous.from, previous.to)}</span>
        </div>
    );
}

/** Hover card for one bar pair: both periods and the change between them. */
function Tip({ active, payload }: { active?: boolean; payload?: { payload: Point }[] }) {
    const tip = payload?.[0]?.payload;
    if (!active || !tip) return null;
    return (
        <div role="status" className="pointer-events-none flex flex-col rounded-lg bg-inverse px-2.5 py-[7px] text-caption leading-[17px] whitespace-nowrap text-inverse-foreground">
            <span>{tip.date} · {jt(tip.net)}</span>
            <span>{tip.prev_date} · {jt(tip.prev)}</span>
            {tip.prev !== 0 && <span>{tip.net >= tip.prev ? '+' : '−'}{Math.abs(Math.round(((tip.net - tip.prev) / Math.abs(tip.prev)) * 100))}% vs previous period</span>}
        </div>
    );
}

function Row({ label, value, strong, minus }: { label: string; value: number; strong?: boolean; minus?: boolean }) {
    return (
        <div className={cn('flex items-center justify-between py-1 text-body', strong ? 'border-t border-border font-semibold' : 'text-subtle-foreground')}>
            <span>{label}</span>
            <span className={cn('tabular-nums', strong && 'text-foreground')}>{minus && value !== 0 ? '−' : ''}{formatRupiah(Math.abs(value))}</span>
        </div>
    );
}

/** Ranked table of what was sold: the top items, and every bundle. */
function Ranking({ label, rows }: { label: 'Item' | 'Bundle'; rows: Item[] }) {
    return (
        <table className="w-full table-fixed">
            <colgroup>
                <col className="w-7" />
                <col />
                <col className="w-[102px] max-sm:w-[68px]" />
                <col className="w-[122px] max-sm:w-[92px]" />
                <col className="w-[74px] max-sm:w-0" />
            </colgroup>
            <thead>
                <tr className="border-b border-border text-caption text-muted-foreground">
                    <th className="px-1 pb-[7px] text-left font-normal">#</th>
                    <th className="pb-[7px] pl-3 text-left font-normal">{label}</th>
                    <th className="pr-3 pb-[7px] text-right font-normal">Qty sold</th>
                    <th className="pr-3 pb-[7px] text-right font-normal">Net sales</th>
                    <th aria-hidden />
                </tr>
            </thead>
            <tbody>
                <tr aria-hidden className="h-2" />
                {rows.map((it, i) => (
                    <tr key={it.id} className="h-12">
                        <td className="px-1 text-body text-link">{i + 1}</td>
                        <td className="pl-3">
                            <div className="flex items-center gap-3">
                                <MenuPhoto src={it.photo_url} category={label} iconSize={16} className="size-8 rounded-lg" />
                                <span className="truncate text-[14px] leading-5">{it.name}</span>
                            </div>
                        </td>
                        <td className="pr-3 text-right text-body">{it.qty}</td>
                        <td className="pr-3 text-right text-body">{jt(it.revenue)}</td>
                        <td aria-hidden />
                    </tr>
                ))}
            </tbody>
        </table>
    );
}

export default function SalesReport({ today, filters, range, previous, kpis, breakdown, methods, chart, top_items, bundles, promos }: Props) {
    const [by, setBy] = useState<'qty' | 'revenue'>('qty');
    const items = top_items[by];

    return (
        <>
            <Head title="Sales Report" />
            <div className="flex flex-1 flex-col gap-5 px-4 pb-4 md:px-0 md:pb-px">
                <div className="flex flex-wrap items-center gap-3">
                    <div className="flex min-w-0 flex-1 basis-full flex-col gap-1 md:basis-0">
                        <h1 className="text-h1 text-foreground">Sales Report</h1>
                        <p className="text-body text-muted-foreground">
                            {span(range.from, range.to)} · compared with {span(previous.from, previous.to)}
                        </p>
                    </div>
                    <RangePicker filters={filters} today={today} />
                    <Select value="previous">
                        <SelectTrigger className="w-auto rounded-full pr-3.5 font-normal" aria-label="Compare with">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="previous">vs Previous period</SelectItem>
                        </SelectContent>
                    </Select>
                    <ExportButton path="/reports/sales/export" query={filters} />
                </div>

                <div className="grid grid-cols-2 gap-4 md:grid-cols-3 xl:grid-cols-6">
                    <Kpi label="Gross sales" value={jt(kpis.gross.value)} pct={kpis.gross.change_pct} helper="Before discounts and refunds" />
                    <Kpi label="Net sales" value={jt(kpis.net.value)} pct={kpis.net.change_pct} helper="After discounts and refunds" />
                    <Kpi label="Orders" value={kpis.orders.value.toLocaleString('id-ID')} pct={kpis.orders.change_pct} helper={`Dine in ${kpis.dine_in} · Takeaway ${kpis.takeaway}`} />
                    <Kpi label="Portions sold" value={kpis.portions.value.toLocaleString('id-ID')} pct={kpis.portions.change_pct} helper="Paid portions" title="Overhead uses kitchen-accepted portions (last 30 days)" />
                    <Kpi label="Average order" value={formatRupiah(kpis.average.value)} pct={kpis.average.change_pct} helper="Net sales ÷ orders" />
                    <Kpi label="Refunds" value={formatRupiah(kpis.refunds.value)} helper={`${kpis.refunds.count} refunded ${kpis.refunds.count === 1 ? 'payment' : 'payments'}`} />
                </div>

                <div className="grid grid-cols-[minmax(0,1fr)] gap-4 xl:grid-cols-[1fr_360px]">
                    <Card
                        title={range.days === 1 ? 'Net sales per hour' : 'Net sales per day'}
                        aside={
                            <>
                                <span className="flex items-center gap-3 text-body-sm text-muted-foreground">
                                    <span className="flex items-center gap-1.5"><span aria-hidden className="size-2 rounded-full bg-primary" />{shortSpan(range.from, range.to)}</span>
                                    <span className="flex items-center gap-1.5"><span aria-hidden className="size-2 rounded-full bg-maple-200" />{shortSpan(previous.from, previous.to)}</span>
                                </span>
                                {/* Day / Week / Month switching is not built: the control keeps its slot so the header keeps the design's layout. */}
                                <div className="w-[196px] max-sm:hidden">
                                    <Tabs variant="segmented" value="x" items={[{ value: 'x', label: range.days === 1 ? 'Hour' : 'Day' }]} />
                                </div>
                            </>
                        }
                    >
                        <Chart points={chart} hourly={range.days === 1} previous={previous} />
                    </Card>
                    <Card title="By payment method">
                        {methods.length ? <Bars rows={methods} /> : <p className="text-body text-muted-foreground">No payments in this period.</p>}
                    </Card>
                </div>

                <div className="grid flex-1 gap-4 xl:grid-cols-[1fr_360px]">
                    <Card
                        title="Top items"
                        aside={
                            <div role="group" aria-label="Rank by" className="flex gap-1">
                                {(['qty', 'revenue'] as const).map((k) => (
                                    <Button key={k} variant={by === k ? 'secondary' : 'ghost'} size="sm" aria-pressed={by === k} onClick={() => setBy(k)}>
                                        {k === 'qty' ? 'By quantity' : 'By revenue'}
                                    </Button>
                                ))}
                            </div>
                        }
                    >
                        {items.length === 0 ? (
                            <EmptyState kind="no-results" title="No items" description="Nothing was sold in this period." />
                        ) : (
                            <Ranking label="Item" rows={items} />
                        )}
                    </Card>
                    <Card title="Sales breakdown" className={cn(bundles.length > 0 && 'xl:row-span-2')}>
                        <div className="flex flex-col">
                            <Row label="Gross sales" value={breakdown.gross} />
                            {breakdown.promo_discounts > 0 ? (
                                <>
                                    <Row label="Promo discounts" value={breakdown.promo_discounts} minus />
                                    <Row label="Other discounts" value={breakdown.discounts - breakdown.promo_discounts} minus />
                                </>
                            ) : (
                                <Row label="Discounts" value={breakdown.discounts} minus />
                            )}
                            <Row label="Service" value={breakdown.service} />
                            <Row label="Tax" value={breakdown.tax} />
                            <Row label="Rounding" value={breakdown.rounding} />
                            <Row label="Total paid" value={breakdown.total} strong />
                            <Row label="Refunds" value={breakdown.refunds} minus />
                            <Row label="Net sales" value={breakdown.net} strong />
                        </div>
                        <div className="flex items-center gap-2.5 rounded-xl bg-error-100 p-3 text-body-sm text-error-700">
                            <TrashIcon size={16} aria-hidden="true" />
                            <span className="flex-1">Refunds {kpis.refunds.count} · {formatRupiah(kpis.refunds.value)}</span>
                        </div>
                    </Card>
                    {bundles.length > 0 && (
                        <Card title="Bundles" aside={<span className="text-caption text-muted-foreground">The items inside also count in Top items</span>}>
                            <Ranking label="Bundle" rows={bundles} />
                        </Card>
                    )}
                    {promos.length > 0 && (
                        <Card title="Promos">
                            <table className="w-full text-body-sm">
                                <thead>
                                    <tr className="text-left text-caption text-muted-foreground"><th className="pb-2 font-medium">Promo</th><th className="pb-2 text-right font-medium">Items</th><th className="pb-2 text-right font-medium">Discount</th></tr>
                                </thead>
                                <tbody>
                                    {promos.map((p) => (
                                        <tr key={p.id} className="border-t border-border"><td className="py-2">{p.name}</td><td className="py-2 text-right">{p.qty}</td><td className="py-2 text-right">{formatRupiah(p.discount)}</td></tr>
                                    ))}
                                </tbody>
                            </table>
                        </Card>
                    )}
                </div>
            </div>
        </>
    );
}
