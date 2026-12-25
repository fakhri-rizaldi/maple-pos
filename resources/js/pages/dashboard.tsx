import { Head, Link, router, usePage } from "@inertiajs/react";
import { ArrowDownIcon, ArrowUpIcon, BagIcon, CalendarDIcon, CheckCircleIcon, ClockIcon, FlameIcon, LogoutIcon, UsersIcon, UtensilsIcon, WalletIcon } from "@/components/icons";
import { useEffect, useRef, useState } from "react";
import { Bar, BarChart, CartesianGrid, Cell, Line, LineChart, XAxis, YAxis } from "recharts";
import { CashInput, ClockInDialog } from "@/components/maple/clock-in-dialog";
import { Money } from "@/components/maple/money";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from "@/components/ui/dialog";
import { ChartContainer, ChartTooltip, ChartTooltipContent } from "@/components/ui/chart";
import { Input } from "@/components/ui/input";
import { useIsMobile } from "@/hooks/use-mobile";
import { formatRupiah } from "@/lib/money";
import { cn, uuid } from "@/lib/utils";

type Shift = {
    id: number;
    opened_by: string;
    opened_at: string;
    opening_cash: number;
    cash_sales: number;
    qris_sales: number;
    cash_refunds: number;
    expected_cash: number;
};
/** `change` (a plain difference) replaces the % when yesterday's count was under 5. */
type Stat = { value: number; change_pct: number | null; change?: number };
type RecentOrder = {
    number: string;
    table_or_pickup: string;
    guest: string | null;
    items: number;
    total: number | null;
    status: keyof typeof AGO_TONE;
    photo_url: string | null;
    time: string;
};
type Cards = {
    promos: { name: string; type: "percent" | "amount"; value: number; until: string | null }[];
    bundles: { name: string; price: number }[];
    attention: { incoming: number | null; long_open: number | null; low_stock: number | null } | null;
    profit: { gross: number | null; net: number | null; operating_today: number; need_portions: number | null; per_portion: number | null; sold: number; break_even: number | null } | null;
};
type Props = {
    now: string;
    cards: Cards;
    stats: { orders: Stat; customers: Stat; revenue?: Stat };
    kitchen: { pending: number; cooking: number; ready: number };
    /** One of the two: sales in rupiah, or the number of orders for people who may not see money. */
    sales_by_hour?: { hour: number; total: number }[];
    orders_by_hour?: { hour: number; total: number }[];
    hours: number[];
    recent_orders: RecentOrder[] | null;
    shift: Shift | null;
};

const clock = (iso: string) =>
    new Date(iso)
        .toLocaleTimeString("id-ID", {
            hour: "2-digit",
            minute: "2-digit",
            timeZone: "Asia/Jakarta",
        })
        .replace(".", ":");

/** Rupiah text box: digits only, shown with dot grouping; the value stays an integer. */
const AGO_TONE = { served: "success", picked_up: "success", ready: "success", cooking: "warning", pending: "info", waiting: "neutral", rejected: "danger", voided: "danger" } as const;
const AGO_LABEL: Record<string, string> = { served: "Completed", picked_up: "Completed", ready: "Ready", cooking: "Cooking", pending: "Pending", waiting: "Waiting", rejected: "Cancelled", voided: "Cancelled" };

/** "Rp 8,4 jt" for millions (the design's short form), full rupiah below 100 rb. */
const jt = (n: number) => (n >= 100_000 ? `Rp ${(n / 1e6).toFixed(1).replace(".", ",")} jt` : formatRupiah(n));

/** Axis ceiling for the hourly bars: the peak rounded up to 1, 2, 2.5, 5 or 10 times a power of ten. */
const niceCeil = (n: number) => {
    const p = 10 ** Math.floor(Math.log10(n));
    return p * ([1, 2, 2.5, 5, 10].find((m) => m * p >= n) ?? 10);
};

/** Centered note over a faded chart while nothing has been paid today. */
/** A chart value: rupiah, or a number of orders. */
const hourValue = (n: number, money: boolean) => (money ? formatRupiah(n) : `${n} ${n === 1 ? "order" : "orders"}`);

function EmptyChart({ money }: { money: boolean }) {
    return (
        <div className="absolute inset-0 flex flex-col items-center justify-center gap-0.5 text-center max-md:bottom-8">
            <span className="text-body-strong text-muted-foreground">{money ? "No sales yet today" : "No orders yet today"}</span>
            <span className="text-caption text-muted-foreground">{money ? "The chart fills in as orders are paid" : "The chart fills in as orders come in"}</span>
        </div>
    );
}

function ShiftControl({ shift, now, onOpen, onClose }: { shift: Shift | null; now: number; onOpen: () => void; onClose: () => void }) {
    if (!shift)
        return (
            <div className="flex w-full items-center justify-between gap-3 sm:w-auto">
                <div className="flex items-center gap-2">
                    <span className="size-2.5 rounded-full bg-neutral-400" />
                    <div className="flex flex-col">
                        <span className="text-body-strong text-foreground">No shift open</span>
                        <span className="text-caption text-muted-foreground">Start a shift to take orders</span>
                    </div>
                </div>
                <Button onClick={onOpen}>
                    <ClockIcon /> Start shift
                </Button>
            </div>
        );
    const mins = Math.max(0, Math.floor((now - new Date(shift.opened_at).getTime()) / 60000));
    return (
        <div className="flex w-full items-center justify-between gap-3 sm:w-auto">
            <div className="flex items-center gap-2.5 rounded-full bg-success-soft py-1.5 pr-4 pl-3">
                <span className="size-2.5 rounded-full bg-success ring-4 ring-success/20" />
                <div className="flex flex-col">
                    <span className="text-body-strong text-success">Shift active</span>
                    <span className="text-caption text-subtle-foreground">
                        Since {clock(shift.opened_at)} · {Math.floor(mins / 60)}h {mins % 60}m
                    </span>
                </div>
            </div>
            <Button variant="outline" onClick={onClose}>
                <LogoutIcon /> Close Shift
            </Button>
        </div>
    );
}

/** Today's Overview: orders, revenue and new customers with the hourly sales line. The period picker does not exist yet. */
function Overview({ stats, byHour, money, hours }: { stats: Props["stats"]; byHour: { hour: number; total: number }[]; money: boolean; hours: number[] }) {
    const kpis = [
        { label: "Total Orders", value: String(stats.orders.value), pct: stats.orders.change_pct, diff: stats.orders.change, icon: <UtensilsIcon size={20} />, tone: "bg-orange-100 text-orange-500" },
        ...(stats.revenue ? [{ label: "Total Revenue", value: jt(stats.revenue.value), pct: stats.revenue.change_pct, diff: undefined, icon: <WalletIcon size={20} />, tone: "bg-warning-100 text-warning-400" }] : []),
        { label: "New Customers", value: String(stats.customers.value), pct: stats.customers.change_pct, diff: stats.customers.change, icon: <UsersIcon size={20} />, tone: "bg-maple-100 text-maple-500" },
    ];
    // One point per opening hour: hours without sales sit on the baseline.
    const data = hours.map((h) => ({ hour: `${h}:00`, revenue: byHour.find((s) => s.hour === h)?.total ?? 0 }));
    const reduceMotion = typeof window !== "undefined" && window.matchMedia("(prefers-reduced-motion: reduce)").matches;
    const empty = byHour.length === 0;
    return (
        <section aria-label="Today's overview" className="flex flex-col gap-3 overflow-hidden rounded-xl bg-card p-4 shadow-e1 xl:h-[292px] xl:shrink-0 [&>*]:shrink-0">
            <div className="flex h-[28px] items-center">
                <h3 className="text-h4 text-foreground">Today's Overview</h3>
            </div>
            <hr className="border-border" />
            <div className="flex">
                {kpis.map((k, i) => (
                    <div key={k.label} className={cn("flex-1 basis-0 flex flex-col items-center gap-0.5", i > 0 && "border-l border-border")}>
                        <span className={cn("flex size-9 items-center justify-center rounded-full", k.tone)}>{k.icon}</span>
                        <span className="text-numeric whitespace-nowrap text-foreground">{k.value}</span>
                        <span className="text-caption text-subtle-foreground">{k.label}</span>
                        {k.pct !== null && (
                            <span className={cn("flex items-center gap-0.5 pt-1.5 text-[12px] font-semibold", k.pct > 0 ? "text-success" : k.pct < 0 ? "text-destructive" : "text-muted-foreground")}>
                                {k.pct !== 0 && (k.pct > 0 ? <ArrowUpIcon size={12} className="stroke-[2.4]" /> : <ArrowDownIcon size={12} className="stroke-[2.4]" />)}
                                {Math.abs(k.pct)}%
                            </span>
                        )}
                        {k.diff !== undefined && (
                            <span data-kpi-diff className={cn("pt-1.5 text-center text-[12px] font-semibold", k.diff > 0 ? "text-success" : k.diff < 0 ? "text-destructive" : "text-muted-foreground")}>
                                {k.diff === 0 ? "Same as yesterday" : `${k.diff > 0 ? "+" : "−"}${Math.abs(k.diff)} from yesterday`}
                            </span>
                        )}
                    </div>
                ))}
            </div>
            <hr className="border-border" />
            {data.length > 1 && (
                <div className="relative h-[82px]">
                    <ChartContainer config={{ revenue: { label: money ? "Revenue" : "Orders", color: "var(--color-chart-1)" } }} className={cn("aspect-auto size-full", empty && "opacity-40")}>
                        <LineChart data={data} margin={{ top: 4, right: 8, left: 8, bottom: 0 }}>
                            <CartesianGrid vertical={false} />
                            <XAxis dataKey="hour" tickLine={false} axisLine={false} tickMargin={8} interval="preserveStartEnd" />
                            <ChartTooltip cursor={false} content={<ChartTooltipContent hideLabel formatter={(v) => <span className="font-medium text-foreground">{hourValue(Number(v), money)}</span>} />} />
                            <Line dataKey="revenue" type="linear" stroke="var(--color-revenue)" dot={false} strokeDasharray="4 4" isAnimationActive={!empty && !reduceMotion} />
                        </LineChart>
                    </ChartContainer>
                    {empty && <EmptyChart money={money} />}
                    {stats.revenue?.change_pct != null && (
                        <Badge tone="primary" appearance="solid" className="absolute -top-1.5 right-0">
                            {stats.revenue.change_pct > 0 ? "+" : ""}
                            {stats.revenue.change_pct}%
                        </Badge>
                    )}
                </div>
            )}
        </section>
    );
}

const rowLink = "flex min-h-10 items-center justify-between gap-3 rounded-lg px-2 text-body hover:bg-secondary xl:min-h-8";

function DashboardCard({ title, children, testId }: { title: string; children: React.ReactNode; testId: string }) {
    return (
        <section data-test={testId} className="flex min-w-0 flex-col gap-2 rounded-xl bg-card p-5 shadow-e1">
            <h3 className="text-h4 text-foreground">{title}</h3>
            {children}
        </section>
    );
}

/** In the banner's old slot: what is running, what needs a hand, and (owner) how the day pays. */
function DashboardCards({ cards }: { cards: Cards }) {
    const { promos, bundles, attention, profit } = cards;
    const rows = attention ? [
        { label: "QR orders waiting", n: attention.incoming, href: "/pos?panel=incoming" },
        { label: "Bills open over 2 hours", n: attention.long_open, href: "/pos?panel=bills" },
        { label: "Low-stock ingredients", n: attention.low_stock, href: "/ingredients" },
    ].filter((r) => r.n !== null) : [];

    return (
        <div className={cn("grid gap-4 md:grid-cols-2", profit ? "xl:grid-cols-4" : "xl:grid-cols-3")}>
            <DashboardCard title="Active promos & bundles" testId="card-promos">
                {promos.length + bundles.length === 0 && <p className="text-body text-muted-foreground">No promo running</p>}
                {promos.map((p) => (
                    <p key={p.name} className="flex justify-between gap-3 text-body"><span className="min-w-0 truncate">{p.name}</span><span className="shrink-0 text-muted-foreground">{p.type === "percent" ? `−${p.value}%` : <>−<Money amount={p.value} /></>}{p.until && ` · until ${p.until}`}</span></p>
                ))}
                {bundles.map((b) => (
                    <p key={b.name} className="flex justify-between gap-3 text-body"><span className="min-w-0 truncate">{b.name}</span><Money amount={b.price} className="shrink-0 text-muted-foreground" /></p>
                ))}
            </DashboardCard>
            {rows.length > 0 && (
                <DashboardCard title="Needs attention" testId="card-attention">
                    {rows.map((r) => (
                        <Link key={r.label} href={r.href} className={rowLink}><span>{r.label}</span><Badge tone={r.n ? "warning" : "primary"}>{r.n}</Badge></Link>
                    ))}
                </DashboardCard>
            )}
            {profit && (
                <>
                    <DashboardCard title="Gross profit today" testId="card-gross">
                        <p className={cn("text-h2", profit.gross !== null && profit.gross < 0 && "text-destructive")}>{profit.gross === null ? "—" : <Money amount={profit.gross} />}</p>
                        <p className="text-body text-muted-foreground">Sales minus ingredients (HPP)</p>
                    </DashboardCard>
                    <DashboardCard title="Net profit today" testId="card-net">
                        <p className={cn("text-h2", profit.net !== null && profit.net < 0 && "text-destructive")}>{profit.net === null ? "—" : <Money amount={profit.net} />}</p>
                        <p className="text-body text-muted-foreground">After today's share of operating costs (<Money amount={profit.operating_today} />)</p>
                        <p className={cn("text-body", profit.need_portions === 0 && "text-success")}>
                            {profit.need_portions === null ? "Not enough sales yet to estimate portions"
                                : profit.need_portions === 0 ? "Today's operating costs are covered"
                                : `Need ${profit.need_portions} more ${profit.need_portions === 1 ? "portion" : "portions"} to cover today's operating costs`}
                        </p>
                        {profit.break_even !== null && (
                            <p className="text-caption text-muted-foreground">This month: {profit.sold >= profit.break_even ? "break-even reached" : `${profit.sold} of ${profit.break_even} portions to break even`}</p>
                        )}
                    </DashboardCard>
                </>
            )}
        </div>
    );
}

export default function Dashboard({ now: serverNow, cards, stats, kitchen, sales_by_hour, orders_by_hour, hours, recent_orders, shift }: Props) {
    const money = sales_by_hour !== undefined;
    const byHour = sales_by_hour ?? orders_by_hour ?? [];
    const chartTitle = money ? "Sales by hour" : "Orders by hour";
    const perms = usePage().props.auth.user.permissions;
    const canShift = perms.includes("pos.shift");
    const [dialog, setDialog] = useState<"open" | "close" | null>(null);
    // The server clock leads: the page keeps its offset so the date line and shift timer agree with the outlet, not the device.
    const offset = useRef(new Date(serverNow).getTime() - Date.now());
    const [now, setNow] = useState(() => new Date(serverNow).getTime());
    useEffect(() => {
        const t = setInterval(() => setNow(Date.now() + offset.current), 30_000);
        return () => clearInterval(t);
    }, []);
    const date = new Date(now);
    const dateLine = `${date.toLocaleDateString("en-US", { weekday: "long", timeZone: "Asia/Jakarta" })}, ${date.toLocaleDateString("en-GB", { day: "numeric", month: "long", year: "numeric", timeZone: "Asia/Jakarta" })} · ${clock(date.toISOString())}`;
    const isMobile = useIsMobile();
    const ceiling = niceCeil(Math.max(1, ...byHour.map((h) => h.total)));
    const dense = hours.length > 14 || isMobile; // round-the-clock hours or a phone: narrower bars and "10" instead of "10:00"
    const barData = hours.map((h) => ({ hour: h, label: dense ? String(h).padStart(2, "0") : `${String(h).padStart(2, "0")}:00`, total: byHour.find((x) => x.hour === h)?.total ?? 0, track: ceiling }));
    const reduceMotion = typeof window !== "undefined" && window.matchMedia("(prefers-reduced-motion: reduce)").matches;
    const peak = byHour.reduce<{ hour: number; total: number } | null>((p, h) => (!p || h.total > p.total ? h : p), null);

    return (
        <>
            <Head title="Dashboard" />
            <div className="flex flex-1 flex-col gap-5 px-4 pb-4 md:px-0 md:pb-px">
                <div className="flex flex-wrap items-center gap-3">
                    <div className="flex min-w-0 flex-1 basis-full flex-col gap-1 sm:basis-0">
                        <h1 className="text-h1 text-foreground">Dashboard</h1>
                        <p className="flex items-center gap-2 text-body text-muted-foreground">
                            <CalendarDIcon size={16} /> {dateLine}
                        </p>
                    </div>
                    {canShift && <ShiftControl shift={shift} now={now} onOpen={() => setDialog("open")} onClose={() => setDialog("close")} />}
                </div>

                <div className="flex flex-1 flex-col gap-6 xl:flex-row">
                    <div className="flex min-w-0 flex-col gap-5 xl:flex-1">
                        <DashboardCards cards={cards} />

                            <section className="flex flex-col gap-4 rounded-xl bg-card p-5 shadow-e1 xl:flex-1">
                                <div className="flex items-center gap-2">
                                    <h3 className="flex-1 text-h4 text-foreground">{chartTitle}</h3>
                                    {peak && <Badge tone="primary">Peak {String(peak.hour).padStart(2, "0")}:00</Badge>}
                                </div>
                                <div className="relative min-h-[214px] flex-1" role="img" aria-label={chartTitle}>
                                    <ChartContainer config={{ total: { label: money ? "Sales" : "Orders", color: "var(--color-chart-1)" } }} className="absolute inset-0 aspect-auto">
                                        <BarChart data={barData} margin={{ top: 22, right: 0, left: 0, bottom: 0 }}>
                                            <XAxis dataKey="label" tickLine={false} axisLine={false} tickMargin={8} interval={isMobile ? 3 : 0} />
                                            {/* track on its own axis so it sits under each bar: Recharts draws no background for zero bars */}
                                            <XAxis xAxisId="track" dataKey="label" hide />
                                            <YAxis hide domain={[0, ceiling]} />
                                            <ChartTooltip cursor={false} content={<ChartTooltipContent hideLabel formatter={(v) => <span className="font-medium text-foreground">{hourValue(Number(v), money)}</span>} />} />
                                            <Bar xAxisId="track" dataKey="track" fill="var(--secondary)" radius={12} maxBarSize={dense ? 20 : 40} isAnimationActive={false} tooltipType="none" activeBar={false} />
                                            <Bar dataKey="total" fill="var(--color-total)" radius={12} maxBarSize={dense ? 20 : 40} isAnimationActive={!reduceMotion}>
                                                {barData.map((d) => (
                                                    <Cell key={d.hour} fill={peak && d.hour === peak.hour ? "var(--color-chart-2)" : "var(--color-chart-1)"} />
                                                ))}
                                            </Bar>
                                        </BarChart>
                                    </ChartContainer>
                                    {byHour.length === 0 && <EmptyChart money={money} />}
                                </div>
                            </section>
                    </div>

                    <div className="flex flex-col gap-5 xl:w-[335px] xl:shrink-0">
                        <Overview stats={stats} byHour={byHour} money={money} hours={hours} />
                        {recent_orders && <section aria-label="Recent orders" className="flex flex-col gap-1 rounded-xl bg-card p-4 pb-0 shadow-e1 xl:min-h-0 xl:flex-[1_1_0px]">
                                <h3 className="box-content flex min-h-[26px] items-center border-b border-border pb-3.5 text-h4 text-foreground">Recent Orders</h3>
                                {recent_orders.length === 0 && (
                                    <div className="flex min-h-[160px] flex-1 flex-col items-center justify-center gap-0.5 pb-4 text-center">
                                        <span className="text-body-strong text-muted-foreground">No orders yet today</span>
                                        <span className="text-caption text-muted-foreground">Orders show up here as they come in</span>
                                    </div>
                                )}
                                <ul className="flex min-h-0 flex-col overflow-y-auto">
                                    {recent_orders.map((o) => (
                                        <li key={o.number} className="flex items-center gap-3.5 py-2">
                                            {o.photo_url ? <img src={o.photo_url} alt="" className="mt-px size-12 shrink-0 self-start rounded-full object-cover" /> : <span className="mt-px flex size-12 shrink-0 items-center justify-center self-start rounded-full bg-primary-soft text-link"><BagIcon size={20} /></span>}
                                            <div className="flex min-w-0 flex-1 flex-col gap-0.5">
                                                <span className="text-[13px] leading-[18px] font-semibold text-foreground">{o.number}</span>
                                                <span className="truncate text-caption leading-4 text-subtle-foreground">{o.table_or_pickup}</span>
                                                <span className="text-caption leading-4 text-muted-foreground">{o.time}</span>
                                            </div>
                                            <div className="flex flex-col items-end gap-1.5">
                                                {o.total !== null && <Money amount={o.total} className="text-[13px] font-semibold text-foreground" />}
                                                <Badge tone={AGO_TONE[o.status]}>{AGO_LABEL[o.status]}</Badge>
                                            </div>
                                        </li>
                                    ))}
                                </ul>
                            </section>}
                    </div>
                </div>

                <div className="flex flex-col gap-4 xl:flex-row">
                    <KitchenStrip kitchen={kitchen} />
                </div>
            </div>

            {dialog === "open" && <ClockInDialog onClose={() => setDialog(null)} />}
            {dialog === "close" && shift && <CloseShiftDialog shift={shift} onClose={() => setDialog(null)} />}
        </>
    );
}

function KitchenStrip({ kitchen }: { kitchen: Props["kitchen"] }) {
    const segs = [
        { label: "Pending", n: kitchen.pending, icon: <ClockIcon size={20} />, tone: "bg-info-soft text-info" },
        { label: "Cooking", n: kitchen.cooking, icon: <FlameIcon size={20} />, tone: "bg-warning-soft text-warning" },
        { label: "Ready", n: kitchen.ready, icon: <CheckCircleIcon size={20} />, tone: "bg-success-soft text-success" },
    ];
    return (
        <section aria-label="Kitchen status" className="flex flex-1 items-center gap-3 rounded-xl bg-card px-5 shadow-e1 max-sm:flex-wrap max-sm:py-4 sm:h-[90px]">
            <div className="flex w-full shrink-0 flex-col gap-0.5 sm:w-[104px]">
                <span className="text-body-sm text-subtle-foreground">Kitchen Status</span>
                <span className="flex items-center gap-1.5 text-[11px] font-semibold text-success">
                    <span className="size-1.5 rounded-full bg-success" /> Live
                </span>
            </div>
            {segs.map((s) => (
                <div key={s.label} className="flex flex-1 items-center gap-3 border-border sm:border-l sm:pl-4">
                    <span className={cn("flex size-10 shrink-0 items-center justify-center rounded-full", s.tone)}>{s.icon}</span>
                    <div className="flex flex-col">
                        <span className="text-h2 text-foreground">{s.n}</span>
                        <span className="text-caption text-subtle-foreground">{s.label}</span>
                    </div>
                </div>
            ))}
        </section>
    );
}

function CloseShiftDialog({
    shift,
    onClose,
}: {
    shift: Shift;
    onClose: () => void;
}) {
    const [counted, setCounted] = useState<number | null>(null);
    const [note, setNote] = useState("");
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [sending, setSending] = useState(false);
    const diff = counted === null ? 0 : counted - shift.expected_cash;
    const row = (label: string, amount: number, strong = false) => (
        <div
            className={cn(
                "flex justify-between text-body",
                strong && "font-semibold",
            )}
        >
            <span>{label}</span>
            <Money amount={amount} />
        </div>
    );

    const submit = () => {
        setSending(true);
        setErrors({});
        router.post(
            `/shifts/${shift.id}/close`,
            { counted_cash: counted, close_note: note },
            {
                preserveScroll: true,
                onSuccess: onClose,
                onError: setErrors,
                onFinish: () => setSending(false),
            },
        );
    };

    return (
        <Dialog open onOpenChange={(o) => !o && !sending && onClose()}>
            <DialogContent className="sm:max-w-[480px]">
                <DialogHeader>
                    <DialogTitle>Close shift</DialogTitle>
                    <DialogDescription>
                        {shift.opened_by} · since {clock(shift.opened_at)}
                    </DialogDescription>
                </DialogHeader>
                <div className="flex flex-col gap-1.5">
                    <span className="text-body font-medium">Cash drawer</span>
                    {row("Opening cash", shift.opening_cash)}
                    {row("+ Cash sales", shift.cash_sales)}
                    {row("− Cash refunds", shift.cash_refunds)}
                    {row("Expected in drawer", shift.expected_cash, true)}
                    {shift.qris_sales > 0 && row("QRIS sales (not in the drawer)", shift.qris_sales)}
                </div>
                <CashInput
                    label="Counted cash"
                    value={counted}
                    onChange={setCounted}
                    error={errors.counted_cash}
                />
                {counted !== null && diff !== 0 && (
                    <div
                        role="status"
                        className={cn(
                            "flex items-center justify-between rounded-lg p-3 text-body-strong",
                            diff < 0
                                ? "bg-error-100 text-error-700"
                                : "bg-warning-100 text-warning-700",
                        )}
                    >
                        <span>{diff < 0 ? "Short" : "Over"}</span>
                        <Money amount={Math.abs(diff)} />
                    </div>
                )}
                {counted !== null && diff !== 0 && (
                    <Input
                        label="Reason for the difference"
                        value={note}
                        maxLength={200}
                        onChange={(e) => setNote(e.target.value)}
                        error={errors.close_note}
                    />
                )}
                {(errors.shift || errors.close_note) && !diff && (
                    <p className="text-body-sm text-destructive">
                        {errors.shift ?? errors.close_note}
                    </p>
                )}
                <DialogFooter>
                    <Button
                        variant="secondary"
                        onClick={onClose}
                        disabled={sending}
                    >
                        Cancel
                    </Button>
                    <Button
                        onClick={submit}
                        disabled={
                            sending ||
                            counted === null ||
                            (diff !== 0 && note.trim() === "")
                        }
                    >
                        <LogoutIcon /> Close Shift
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
