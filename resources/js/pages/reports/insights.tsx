import { Head, Link, router, usePoll } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { toast } from 'sonner';
import { AlertIcon, ArrowDownIcon, ArrowRightIcon, ChevronRightIcon, ClockIcon, InfoIcon, LoaderIcon, TrendIcon } from '@/components/icons';
import { ForecastChart, type ActualDay, type ForecastDay } from '@/components/insights/forecast-chart';
import { Heatmap, HeatLegend, type HeatmapData } from '@/components/insights/heatmap';
import { RunningOut } from '@/components/insights/running-out';
import { EmptyState } from '@/components/maple/empty-state';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { dayLabel, dayMonth, longDate, weekday, weekOf } from '@/lib/dates';
import { jt } from '@/lib/money';
import type { Suggestion } from '@/lib/restock';
import { cn } from '@/lib/utils';

type Missing = { reason: 'not_enough_history' | 'stale'; weeks_needed: number } | null;
type Type = 'opportunity' | 'warning' | 'risk' | 'info';
type InsightCard = { id: number; type: Type; title: string; body: string; confidence: string; orders: number | null; action: { url: string; label: string } | null };
type Roles = { cashier: number; kitchen: number };
type Block = { date: string; start: string; end: string; needed: Roles; diff: Roles | null };
type Props = {
    today: string;
    ingredients: Suggestion[] | null;
    run: {
        at: string;
        date: string;
        weeks: number;
        accuracy_weeks: number;
        gemini: boolean;
        gemini_missing: number;
        stale: boolean;
        missing: Missing;
        cards: InsightCard[];
        heatmap: HeatmapData;
        staffing: Block[];
    } | null;
    overview: {
        missing: Missing;
        actual: ActualDay[];
        forecast: ForecastDay[];
        total: { value: number; low: number; high: number };
        busiest: ForecastDay | null;
        quietest: ForecastDay | null;
        this_week: { from: string; to: string; actual: number; forecast: number; diff_pct: number } | null;
        accuracy_pct: number | null;
    } | null;
    refresh: { state: 'idle' | 'queued' | 'running' | 'failed'; slow: boolean; can: boolean };
    profit: { from: string; to: string; net_sales: number; hpp: number; operating: number; net_profit: number; break_even_portions: number | null; portions: number } | null;
    schedule: string;
    can: { schedule: boolean; receive: boolean };
};

const TYPES = {
    opportunity: { label: 'Opportunity', tone: 'bg-success-soft text-success', Icon: TrendIcon },
    warning: { label: 'Warning', tone: 'bg-warning-soft text-warning', Icon: AlertIcon },
    risk: { label: 'Risk', tone: 'bg-error-100 text-error-700', Icon: ArrowDownIcon },
    info: { label: 'Info', tone: 'bg-info-soft text-info', Icon: InfoIcon },
};
const weeks = (n: number) => `${n} more ${n === 1 ? 'week' : 'weeks'} of sales`;
const percent = (n: number) => Math.abs(n).toLocaleString('id-ID', { maximumFractionDigits: 1 });

function Card({ title, aside, className, children }: { title: string; aside?: React.ReactNode; className?: string; children: React.ReactNode }) {
    return (
        <section aria-label={title} className={cn('flex min-w-0 flex-col gap-4 rounded-xl bg-card p-5 shadow-e1', className)}>
            <div className="flex flex-wrap items-center gap-x-3 gap-y-2">
                <h2 className="min-w-0 flex-1 basis-60 text-h4 text-foreground">{title}</h2>
                {aside}
            </div>
            {children}
        </section>
    );
}

function Notice({ tone, children }: { tone: 'warning' | 'info'; children: React.ReactNode }) {
    const Icon = tone === 'warning' ? AlertIcon : ClockIcon;
    return (
        <p className={cn('flex items-center gap-2.5 rounded-xl p-3 text-body-sm', tone === 'warning' ? 'bg-warning-soft text-warning' : 'bg-info-soft text-info')}>
            <Icon size={16} className="shrink-0" aria-hidden="true" />
            <span>{children}</span>
        </p>
    );
}

function InsightTile({ card }: { card: InsightCard }) {
    const { label, tone, Icon } = TYPES[card.type];
    return (
        <li className={cn('relative flex flex-col gap-2 rounded-lg border border-border p-4', card.action && 'transition-colors focus-within:border-maple-300 hover:border-maple-300')}>
            <div className="flex items-center gap-2">
                <span aria-hidden="true" className={cn('flex size-8 items-center justify-center rounded-full', tone)}>
                    <Icon size={16} />
                </span>
                <span className={cn('rounded-full px-2 py-0.5 text-caption leading-[18px] font-semibold', tone)}>{label}</span>
            </div>
            <h3 className="text-body-strong break-words text-foreground">{card.title}</h3>
            <p className="text-body-sm break-words text-subtle-foreground">{card.body}</p>
            <div className="mt-auto flex items-center gap-2 text-caption text-muted-foreground">
                <span className="flex-1">
                    Confidence: {card.confidence}
                    {card.orders !== null && ` · ${card.orders.toLocaleString('id-ID')} orders`}
                </span>
                {card.action && (
                    <Link href={card.action.url} aria-label={`${card.title}: open ${card.action.label}`} title={`Open ${card.action.label}`} className="text-link outline-none after:absolute after:inset-0 after:rounded-lg focus-visible:after:ring-3 focus-visible:after:ring-ring/30">
                        <ChevronRightIcon size={14} aria-hidden="true" />
                    </Link>
                )}
            </div>
        </li>
    );
}

function Stat({ label, value, helper }: { label: string; value: string; helper: string }) {
    return (
        <div className="flex flex-col">
            <dt className="text-caption text-muted-foreground">{label}</dt>
            <dd className="flex flex-col">
                <span className="text-h4 text-foreground">{value}</span>
                <span className="text-caption text-subtle-foreground">{helper}</span>
            </dd>
        </div>
    );
}

function Legend() {
    return (
        <span aria-hidden="true" className="flex flex-wrap items-center gap-x-3 gap-y-1 text-caption text-subtle-foreground">
            <span className="flex items-center gap-1.5">
                <span className="h-1 w-4 rounded-full bg-chart-1" /> Actual
            </span>
            <span className="flex items-center gap-1.5">
                <span className="w-4 border-t-[3px] border-dashed border-chart-1" /> Forecast
            </span>
            <span className="flex items-center gap-1.5">
                <span className="h-2.5 w-4 rounded-full bg-(--range)" /> Likely range
            </span>
        </span>
    );
}

function StaffRow({ block }: { block: Block }) {
    const gaps = block.diff && (['cashier', 'kitchen'] as const).filter((r) => block.diff![r] !== 0);
    return (
        <li className="flex items-center gap-2.5 rounded-md bg-secondary px-3 py-2.5">
            <div className="flex min-w-0 flex-1 flex-col">
                <span className="text-body-strong text-foreground">
                    {dayLabel(block.date)} · {block.start}–{block.end}
                </span>
                <span className="text-caption text-muted-foreground">
                    Cashier {block.needed.cashier} · Kitchen {block.needed.kitchen}
                </span>
            </div>
            {gaps && (
                <Badge tone={gaps.length === 0 ? 'success' : gaps.some((r) => block.diff![r] > 0) ? 'warning' : 'info'}>
                    {gaps.length === 0 ? 'As scheduled' : gaps.map((r) => `${block.diff![r] > 0 ? '+' : '−'}${Math.abs(block.diff![r])} ${r}`).join(', ')}
                </Badge>
            )}
        </li>
    );
}

export default function Insights({ today, run, overview, ingredients, refresh, profit, schedule, can }: Props) {
    const busy = refresh.state === 'queued' || refresh.state === 'running';
    const [sending, setSending] = useState(false);
    const { start, stop } = usePoll(3000, { only: ['run', 'overview', 'refresh'] }, { autoStart: false });
    const was = useRef(busy);
    useEffect(() => {
        if (busy) start();
        else stop();
        if (was.current && !busy && refresh.state === 'idle') toast.success('Insights updated');
        was.current = busy;
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [busy]);

    const button = refresh.can && (
        <Button variant="outline" loading={busy || sending} onClick={() => router.post('/reports/insights/refresh', {}, { preserveScroll: true, onStart: () => setSending(true), onFinish: () => setSending(false) })}>
            {!busy && !sending && <LoaderIcon aria-hidden="true" />} Refresh
        </Button>
    );
    const runningOut = ingredients && <RunningOut rows={ingredients} today={today} canReceive={can.receive} />;
    const profitPanel = profit && (
        <Card title="Monthly profit" aside={<span className="text-caption text-muted-foreground">{dayMonth(profit.from)} to {dayMonth(profit.to)}</span>}>
            <dl className="grid grid-cols-2 gap-4 md:grid-cols-5">
                <Stat label="Net sales" value={jt(profit.net_sales)} helper="Before tax and service" />
                <Stat label="HPP" value={jt(profit.hpp)} helper={`${profit.portions} portions sold`} />
                <Stat label="Operating costs" value={jt(profit.operating)} helper="Prorated by days" />
                <Stat label="Net profit" value={jt(profit.net_profit)} helper="After HPP and operating costs" />
                <Stat label="Break-even this month" value={profit.break_even_portions === null ? '—' : `${profit.break_even_portions} portions`} helper={`${profit.portions} sold so far`} />
            </dl>
        </Card>
    );
    const made = run && `${longDate(run.at.slice(0, 10))} ${run.at.slice(11)}`;
    // Nothing at all to draw yet: one clear message instead of four empty cards.
    const blank = !run || !overview || (run.missing && run.heatmap.missing);

    return (
        <>
            <Head title="Insights & Forecast" />
            <div className="flex flex-1 flex-col gap-5 px-4 pb-4 [--range:var(--color-maple-100)] md:px-0 md:pb-px dark:[--range:color-mix(in_oklab,var(--color-maple-800)_55%,transparent)]">
                <div className="flex flex-wrap items-center gap-3">
                    <div className="flex min-w-0 flex-1 flex-col gap-1 max-sm:basis-full">
                        <h1 className="text-h1 text-foreground">Insights & Forecast</h1>
                        <p className="text-body text-muted-foreground">
                            {run && !blank
                                ? `Made ${made} from the last ${run.weeks} ${run.weeks === 1 ? 'week' : 'weeks'} · figures by Maple, text by ${run.gemini ? 'Gemini' : 'Maple'}`
                                : `Made every ${schedule} from your own sales`}
                        </p>
                    </div>
                    {button}
                </div>

                <div role="status" className="empty:hidden">
                    {refresh.state === 'running' && <Notice tone="info">Calculating. This page updates by itself when it is done.</Notice>}
                    {refresh.state === 'queued' && !refresh.slow && <Notice tone="info">Waiting to start. This page updates by itself when it is done.</Notice>}
                    {refresh.state === 'queued' && refresh.slow && <Notice tone="warning">Nothing has started this for over a minute: the background worker on the server seems to be stopped. Ask whoever runs the server to check it. The refresh starts by itself once it is back.</Notice>}
                    {refresh.state === 'failed' && <Notice tone="warning">The last run failed. {run ? `You are looking at the one made ${made}.` : 'There is no earlier one to show.'}{refresh.can && ' Refresh tries again.'}</Notice>}
                    {!busy && refresh.state !== 'failed' && run?.stale && <Notice tone="warning">These insights are more than a week old: the weekly run did not happen.{refresh.can && ' Refresh makes new ones.'}</Notice>}
                </div>

                {blank ? (
                    <section className="rounded-xl bg-card p-5 shadow-e1">
                        <EmptyState
                            icon={<TrendIcon />}
                            title={run ? 'Not enough sales history yet' : 'No insights yet'}
                            description={
                                run?.missing
                                    ? `Busy hours appear after ${weeks(run.heatmap.missing!.weeks_needed)}, the forecast after ${weeks(run.missing.weeks_needed)}.`
                                    : `The first run is made on ${schedule}.${refresh.can ? ' Use Refresh to make it now.' : ''}`
                            }
                        />
                    </section>
                ) : (
                    <>
                        <section aria-label="This week's summary" className="flex flex-col gap-3.5 rounded-xl bg-card p-5 shadow-e1">
                            <div className="flex flex-wrap items-center gap-2">
                                <h2 className="min-w-0 flex-1 text-h4 text-foreground">This week's summary · {weekOf(run.date)}</h2>
                                {run.gemini_missing > 0 && <span className="text-caption text-muted-foreground">AI explanation not available yet{run.gemini && ` for ${run.gemini_missing} ${run.gemini_missing === 1 ? 'card' : 'cards'}`}</span>}
                                {run.gemini && <Badge tone="info">Gemini</Badge>}
                            </div>
                            {run.cards.length ? (
                                <ul className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                                    {run.cards.map((c) => (
                                        <InsightTile key={c.id} card={c} />
                                    ))}
                                </ul>
                            ) : (
                                <p className="text-body text-muted-foreground">{run.missing ? `Warnings, risks and tips appear after ${weeks(run.missing.weeks_needed)}.` : 'Nothing stands out this week: no stock, margin or sales figure passed its limit.'}</p>
                            )}
                        </section>

                        <div className={cn('grid grid-cols-[minmax(0,1fr)] gap-x-4 gap-y-5', !overview.missing && 'xl:grid-cols-[minmax(0,1fr)_360px]')}>
                            <Card title={overview.missing ? 'Net sales forecast' : 'Net sales before tax · last 7 days and next 7 days'} aside={!overview.missing && <Legend />}>
                                {overview.missing ? (
                                    <EmptyState
                                        icon={<TrendIcon />}
                                        className="py-4"
                                        title={overview.missing.reason === 'stale' ? 'This forecast has run out' : 'Not enough sales history yet'}
                                        description={overview.missing.reason === 'stale' ? `Its days have passed. The next run is on ${schedule}.` : `The forecast appears after ${weeks(overview.missing.weeks_needed)}.`}
                                    />
                                ) : (
                                    <ForecastChart actual={overview.actual} forecast={overview.forecast} busiest={overview.busiest} />
                                )}
                            </Card>
                            {!overview.missing && (
                                <Card title="Next 7 days">
                                    <dl className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-1">
                                        <Stat label="Forecast net sales, before tax" value={jt(overview.total.value)} helper={`Likely ${jt(overview.total.low)} – ${jt(overview.total.high)}`} />
                                        <Stat label="Busiest day" value={dayMonth(overview.busiest!.date)} helper={jt(overview.busiest!.value)} />
                                        <Stat label="Quietest day" value={dayMonth(overview.quietest!.date)} helper={jt(overview.quietest!.value)} />
                                        {overview.this_week ? (
                                            <Stat
                                                label={`Actual vs forecast this week (${weekday(overview.this_week.from)}${overview.this_week.from === overview.this_week.to ? '' : `–${weekday(overview.this_week.to)}`})`}
                                                value={jt(overview.this_week.actual)}
                                                helper={`Forecast ${jt(overview.this_week.forecast)} · ${overview.this_week.diff_pct === 0 ? 'exactly as forecast' : `${percent(overview.this_week.diff_pct)}% ${overview.this_week.diff_pct > 0 ? 'above' : 'below'} forecast`}`}
                                            />
                                        ) : (
                                            <Stat label="Actual vs forecast this week" value="Not yet" helper="Starts when a forecast day is over" />
                                        )}
                                        {overview.accuracy_pct !== null ? (
                                            <Stat label={`Accuracy, last ${run.accuracy_weeks} weeks`} value={`± ${percent(overview.accuracy_pct)}%`} helper="Forecast compared with actual" />
                                        ) : (
                                            <Stat label="Accuracy" value="Not yet" helper="Needs a few forecast days to compare with" />
                                        )}
                                    </dl>
                                </Card>
                            )}
                        </div>

                        {runningOut}
                        {profitPanel}

                        <div className="grid grid-cols-[minmax(0,1fr)] gap-x-4 gap-y-5 xl:grid-cols-[minmax(0,1fr)_360px]">
                            <Card title={`Busy hours · average orders per hour${run.heatmap.weeks > 0 ? `, last ${run.heatmap.weeks} ${run.heatmap.weeks === 1 ? 'week' : 'weeks'}` : ''}`} aside={!run.heatmap.missing && <HeatLegend levels={run.heatmap.levels} />}>
                                {run.heatmap.missing ? <p className="text-body text-muted-foreground">Busy hours appear after {weeks(run.heatmap.missing.weeks_needed)}.</p> : <Heatmap data={run.heatmap} />}
                            </Card>
                            <Card title="Suggested staffing">
                                {run.staffing.length ? (
                                    <ul className="grid gap-4 sm:grid-cols-2 xl:grid-cols-1">
                                        {run.staffing.map((b) => (
                                            <StaffRow key={`${b.date} ${b.start}`} block={b} />
                                        ))}
                                    </ul>
                                ) : (
                                    <p className="text-body text-muted-foreground">{run.missing ? `Suggestions appear after ${weeks(run.missing.weeks_needed)}.` : overview.missing ? 'These suggestions have run out. The next run makes new ones.' : 'The schedule already matches the expected orders.'}</p>
                                )}
                                {run.staffing.some((b) => !b.diff) && <p className="text-caption text-muted-foreground">Nobody has a work schedule yet, so this shows only how many people are needed.</p>}
                                {can.schedule && (
                                    <Button asChild variant="link" size="sm" className="self-start">
                                        <Link href="/reports/attendance">
                                            Open staff schedule <ArrowRightIcon aria-hidden="true" />
                                        </Link>
                                    </Button>
                                )}
                            </Card>
                        </div>
                    </>
                )}
                {/* Needs stock, not sales history, so it also shows before the first forecast. */}
                {blank && runningOut}
                {blank && profitPanel}

                <p className="flex items-center gap-2 text-caption text-muted-foreground">
                    <InfoIcon size={14} className="shrink-0" aria-hidden="true" />
                    Maple computes every figure from its own data; Gemini only writes the explanations. Guest names and phone numbers never go to Gemini.
                </p>
            </div>
        </>
    );
}
