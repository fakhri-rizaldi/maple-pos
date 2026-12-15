import { Head, Link, router, usePage } from "@inertiajs/react";
import { ArrowDownIcon, ArrowRightIcon, ArrowUpIcon, BagIcon, CalendarDIcon, CartIcon, CheckCircleIcon, ClockIcon, FlameIcon, LogoutIcon, UsersIcon, UtensilsIcon, WalletIcon } from "@/components/icons";
import { useEffect, useRef, useState } from "react";
import { Money } from "@/components/maple/money";
import { StatCard } from "@/components/maple/stat-card";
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
import { Input } from "@/components/ui/input";
import { formatRupiah } from "@/lib/money";
import { cn, uuid } from "@/lib/utils";
import pos from "@/routes/pos";

type Shift = {
    id: number;
    opened_by: string;
    opened_at: string;
    opening_cash: number;
    cash_sales: number;
    cash_refunds: number;
    expected_cash: number;
};
type Stat = { value: number; change_pct: number | null };
type RecentOrder = {
    number: string;
    table_or_pickup: string;
    guest: string;
    items: number;
    total: number;
    status: keyof typeof AGO_TONE;
    photo_url: string | null;
    time: string;
};
type Props = {
    now: string;
    stats: { orders: Stat; revenue?: Stat };
    kitchen: { pending: number; cooking: number; ready: number };
    sales_by_hour?: { hour: number; total: number }[];
    hours?: number[];
    recent_orders: RecentOrder[];
    shift: Shift | null;
};

const QUICK_CASH = [300_000, 500_000, 1_000_000];
const clock = (iso: string) =>
    new Date(iso)
        .toLocaleTimeString("id-ID", {
            hour: "2-digit",
            minute: "2-digit",
            timeZone: "Asia/Jakarta",
        })
        .replace(".", ":");

/** Rupiah text box: digits only, shown with dot grouping; the value stays an integer. */
function CashInput({
    label,
    value,
    onChange,
    error,
}: {
    label: string;
    value: number | null;
    onChange: (n: number | null) => void;
    error?: string;
}) {
    return (
        <Input
            label={label}
            inputMode="numeric"
            placeholder="Rp 0"
            value={value === null ? "" : formatRupiah(value)}
            error={error}
            onChange={(e) => {
                const digits = e.target.value.replace(/\D/g, "").slice(0, 10);
                onChange(
                    digits ? Math.min(Number(digits), 2_000_000_000) : null,
                );
            }}
        />
    );
}

const AGO_TONE = { served: "success", picked_up: "success", ready: "success", cooking: "warning", pending: "info", waiting: "neutral", rejected: "danger", voided: "danger" } as const;
const AGO_LABEL: Record<string, string> = { served: "Completed", picked_up: "Completed", ready: "Ready", cooking: "Cooking", pending: "Pending", waiting: "Waiting", rejected: "Cancelled", voided: "Cancelled" };

/** Vs-yesterday trend next to a figure; null (no sales yesterday) draws nothing. */
function Trend({ pct }: { pct: number | null }) {
    if (pct === null) return null;
    const tone = pct > 0 ? "text-success" : pct < 0 ? "text-destructive" : "text-muted-foreground";
    return (
        <span className={cn("inline-flex items-center gap-0.5 text-overline font-medium", tone)} aria-label={`${pct}% vs yesterday`}>
            {pct !== 0 && (pct > 0 ? <ArrowUpIcon size={12} className="stroke-[2.4]" /> : <ArrowDownIcon size={12} className="stroke-[2.4]" />)}
            {Math.abs(pct)}%
        </span>
    );
}

/** "Rp 8,4 jt" for millions (the design's short form), full rupiah below 100 rb. */
const jt = (n: number) => (n >= 100_000 ? `Rp ${(n / 1e6).toFixed(1).replace(".", ",")} jt` : formatRupiah(n));

/** Axis ceiling for the hourly bars: the peak rounded up to 1, 2, 2.5, 5 or 10 times a power of ten. */
const niceCeil = (n: number) => {
    const p = 10 ** Math.floor(Math.log10(n));
    return p * ([1, 2, 2.5, 5, 10].find((m) => m * p >= n) ?? 10);
};

/** Centered note over a faded chart while nothing has been paid today. */
function EmptyChart() {
    return (
        <div className="absolute inset-0 flex flex-col items-center justify-center gap-0.5 text-center">
            <span className="text-body-strong text-muted-foreground">No sales yet today</span>
            <span className="text-caption text-muted-foreground">The chart fills in as orders are paid</span>
        </div>
    );
}

function ShiftControl({ shift, now, onOpen, onClose }: { shift: Shift | null; now: number; onOpen: () => void; onClose: () => void }) {
    if (!shift)
        return (
            <div className="flex items-center gap-3">
                <div className="flex items-center gap-2">
                    <span className="size-2.5 rounded-full bg-neutral-400" />
                    <div className="flex flex-col">
                        <span className="text-body-strong text-foreground">Not clocked in</span>
                        <span className="text-caption text-muted-foreground">Clock in to start taking orders</span>
                    </div>
                </div>
                <Button onClick={onOpen}>
                    <ClockIcon /> Clock In
                </Button>
            </div>
        );
    const mins = Math.max(0, Math.floor((now - new Date(shift.opened_at).getTime()) / 60000));
    return (
        <div className="flex items-center gap-3">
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

/** Today's Overview: orders and revenue with the hourly sales line. Customers and the period picker do not exist yet. */
function Overview({ stats, sales, hours }: { stats: Props["stats"]; sales?: { hour: number; total: number }[]; hours?: number[] }) {
    const kpis = [
        { label: "Total Orders", value: String(stats.orders.value), pct: stats.orders.change_pct, icon: <UtensilsIcon size={20} />, tone: "bg-orange-100 text-orange-500" },
        ...(stats.revenue ? [{ label: "Total Revenue", value: jt(stats.revenue.value), pct: stats.revenue.change_pct, icon: <WalletIcon size={20} />, tone: "bg-warning-100 text-warning-400" }] : []),
    ];
    // One point per opening hour: hours without sales sit on the baseline.
    const totals = (hours ?? []).map((h) => sales?.find((s) => s.hour === h)?.total ?? 0);
    const max = Math.max(1, ...totals);
    const pts = totals.length > 1 ? totals.map((t, i) => [2 + (i * 299) / (totals.length - 1), 80 - (t / max) * 60, t > 0] as const) : [];
    const line = pts.map(([x, y]) => `${x} ${y}`).join(" L");
    const empty = !!sales && sales.length === 0;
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
                        <span className="text-numeric text-foreground">{k.value}</span>
                        <span className="text-caption text-subtle-foreground">{k.label}</span>
                        {k.pct !== null && (
                            <span className={cn("flex items-center gap-0.5 pt-1.5 text-[12px] font-semibold", k.pct > 0 ? "text-success" : k.pct < 0 ? "text-destructive" : "text-muted-foreground")}>
                                {k.pct !== 0 && (k.pct > 0 ? <ArrowUpIcon size={12} className="stroke-[2.4]" /> : <ArrowDownIcon size={12} className="stroke-[2.4]" />)}
                                {Math.abs(k.pct)}%
                            </span>
                        )}
                    </div>
                ))}
                {/* New Customers is a placeholder until the Customers module (Phase 3) provides the figure. */}
                <div className="hidden flex-1 basis-0 flex-col items-center gap-0.5 border-l border-border xl:flex">
                    <span className="flex size-9 items-center justify-center rounded-full bg-secondary text-muted-foreground">
                        <UsersIcon size={20} />
                    </span>
                    <span className="text-numeric text-muted-foreground" aria-label="No figure yet">—</span>
                    <span className="px-1 text-center text-caption text-subtle-foreground">Available with Customers</span>
                </div>
            </div>
            <hr className="border-border" />
            {pts.length > 0 && (
                <div className="relative h-[82px]">
                    {/* Remounts (and redraws left to right) whenever the figures change. */}
                    <div key={totals.join()} className={cn("absolute inset-0", !empty && "reveal-x")}>
                        <svg viewBox="0 0 303 82" preserveAspectRatio="none" className={cn("absolute inset-0 size-full", empty && "opacity-40")} aria-hidden="true">
                            <defs>
                                <linearGradient id="spark-area" x1="0" y1="0" x2="0" y2="1">
                                    <stop offset="0" stopColor="var(--color-chart-1)" stopOpacity="0.22" />
                                    <stop offset="1" stopColor="var(--color-chart-1)" stopOpacity="0" />
                                </linearGradient>
                            </defs>
                            <path d={`M${line} L301 82 L2 82 Z`} fill="url(#spark-area)" />
                            <path d={`M${line}`} fill="none" stroke="var(--color-chart-1)" strokeWidth="2.2" vectorEffect="non-scaling-stroke" />
                        </svg>
                        {pts.slice(1, -1).map(([x, y, sold]) => (
                            <span key={x} className={cn("absolute size-1.5 rounded-full bg-chart-1", !sold && "opacity-40", !empty && "dot-pop")} style={{ left: `calc(${(x / 303) * 100}% - 3px)`, top: y - 3, animationDelay: `${(x / 303) * 1000}ms` }} />
                        ))}
                    </div>
                    {empty && <EmptyChart />}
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

export default function Dashboard({ now: serverNow, stats, kitchen, sales_by_hour, hours, recent_orders, shift }: Props) {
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
    const ceiling = niceCeil(Math.max(1, ...(sales_by_hour ?? []).map((h) => h.total)));
    const peak = (sales_by_hour ?? []).reduce<{ hour: number; total: number } | null>((p, h) => (!p || h.total > p.total ? h : p), null);

    return (
        <>
            <Head title="Dashboard" />
            <div className="flex flex-1 flex-col gap-5 px-4 pb-4 md:px-0 md:pb-px">
                <div className="flex items-center gap-3">
                    <div className="flex min-w-0 flex-1 flex-col gap-1">
                        <h1 className="text-h1 text-foreground">Dashboard</h1>
                        <p className="flex items-center gap-2 text-body text-muted-foreground">
                            <CalendarDIcon size={16} /> {dateLine}
                        </p>
                    </div>
                    {canShift && <ShiftControl shift={shift} now={now} onOpen={() => setDialog("open")} onClose={() => setDialog("close")} />}
                </div>

                <div className="flex flex-1 flex-col gap-6 xl:flex-row">
                    <div className="flex min-w-0 flex-col gap-5 xl:flex-1">
                        <section className="relative flex h-[253px] flex-col items-start justify-start gap-3 overflow-hidden rounded-xl bg-hero bg-[image:var(--gradient-hero-warm)] pt-10 pl-8">
                            <img src="/images/hero-food.png" alt="" className="absolute top-0 right-0 hidden h-full w-[448px] object-cover md:block" />
                            <div className="absolute top-0 right-[448px] hidden h-full w-[72px] translate-x-[72px] bg-gradient-to-r from-[#FCEFE3] to-[#FCEFE300] md:block" />
                            <h2 className="relative text-display text-foreground">
                                Good Food,
                                <br />
                                Good <span className="text-link">Mood!</span>
                            </h2>
                            <p className="relative text-body-lg text-foreground">Delicious meals, delivered with love.</p>
                            {perms.includes("pos.order") && (
                                <Button asChild className="relative">
                                    <Link href={pos.index()}>
                                        View Menu <ArrowRightIcon />
                                    </Link>
                                </Button>
                            )}
                        </section>

                        {sales_by_hour && (
                            <section className="flex flex-col gap-4 rounded-xl bg-card p-5 shadow-e1 xl:flex-1">
                                <div className="flex items-center gap-2">
                                    <h3 className="flex-1 text-h4 text-foreground">Sales by hour</h3>
                                    {peak && <Badge tone="primary">Peak {String(peak.hour).padStart(2, "0")}:00</Badge>}
                                </div>
                                <div className="relative">
                                    <ul className="flex items-end justify-between" aria-label="Sales by hour">
                                        {(hours ?? []).map((hour) => {
                                            const total = sales_by_hour.find((s) => s.hour === hour)?.total ?? 0;
                                            const dense = (hours ?? []).length > 14; // round-the-clock hours: narrower bars and "10" instead of "10:00"
                                            return (
                                                <li key={hour} className="group flex min-w-0 flex-col items-center gap-2" title={total ? formatRupiah(total) : undefined}>
                                                    <span className={cn("rounded-full bg-inverse px-2 py-0.5 text-[11px] font-semibold whitespace-nowrap text-inverse-foreground opacity-0", total > 0 && "group-hover:opacity-100")}>
                                                        {jt(total)}
                                                    </span>
                                                    <div className={cn("flex h-40 flex-col justify-end rounded-[12px] bg-secondary", dense ? "w-5" : "w-10", total === 0 && "opacity-50")}>
                                                        {total > 0 && (
                                                            <div key={total} className={cn("grow-up rounded-[12px]", peak && hour === peak.hour ? "bg-chart-2" : "bg-chart-1")} style={{ height: `${(total / ceiling) * 100}%` }} />
                                                        )}
                                                    </div>
                                                    <span className="text-caption text-muted-foreground">{dense ? String(hour).padStart(2, "0") : `${String(hour).padStart(2, "0")}:00`}</span>
                                                </li>
                                            );
                                        })}
                                    </ul>
                                    {sales_by_hour.length === 0 && <EmptyChart />}
                                </div>
                            </section>
                        )}
                    </div>

                    <div className="flex flex-col gap-5 xl:w-[335px] xl:shrink-0">
                        <Overview stats={stats} sales={sales_by_hour} hours={hours} />
                        {recent_orders.length > 0 && (
                            <section aria-label="Recent orders" className="flex flex-col gap-1 rounded-xl bg-card p-4 pb-0 shadow-e1 xl:min-h-0 xl:flex-[1_1_0px]">
                                <h3 className="box-content flex min-h-[26px] items-center border-b border-border pb-3.5 text-h4 text-foreground">Recent Orders</h3>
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
                                                <Money amount={o.total} className="text-[13px] font-semibold text-foreground" />
                                                <Badge tone={AGO_TONE[o.status]}>{AGO_LABEL[o.status]}</Badge>
                                            </div>
                                        </li>
                                    ))}
                                </ul>
                            </section>
                        )}
                    </div>
                </div>

                <div className="flex flex-col gap-4 xl:flex-row">
                    <StatCard className="xl:w-[280px]" label="Total Orders" value={stats.orders.value} tone="maple" icon={<CartIcon />} helper={<Trend pct={stats.orders.change_pct} />} />
                    {stats.revenue && <StatCard className="xl:w-[280px]" label="Total Revenue" value={<Money amount={stats.revenue.value} />} tone="orange" icon={<WalletIcon />} helper={<Trend pct={stats.revenue.change_pct} />} />}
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
        <section aria-label="Kitchen status" className="flex h-[90px] flex-1 items-center gap-3 rounded-xl bg-card px-5 shadow-e1">
            <div className="flex w-[104px] shrink-0 flex-col gap-0.5">
                <span className="text-body-sm text-subtle-foreground">Kitchen Status</span>
                <span className="flex items-center gap-1.5 text-[11px] font-semibold text-success">
                    <span className="size-1.5 rounded-full bg-success" /> Live
                </span>
            </div>
            {segs.map((s) => (
                <div key={s.label} className="flex flex-1 items-center gap-3 border-l border-border pl-4">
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

function ClockInDialog({ onClose }: { onClose: () => void }) {
    const [cash, setCash] = useState<number | null>(null);
    const [error, setError] = useState<string>();
    const [sending, setSending] = useState(false);
    const key = useRef<string | null>(null); // a retry of the same count reuses its key

    const submit = () => {
        key.current ??= uuid();
        setSending(true);
        setError(undefined);
        router.post(
            "/shifts",
            { idempotency_key: key.current, opening_cash: cash },
            {
                preserveScroll: true,
                onSuccess: onClose,
                onError: (e) =>
                    setError(e.opening_cash ?? e.shift ?? e.idempotency_key),
                onFinish: () => setSending(false),
            },
        );
    };
    const pick = (n: number | null) => {
        key.current = null;
        setCash(n);
    };

    return (
        <Dialog open onOpenChange={(o) => !o && !sending && onClose()}>
            <DialogContent className="sm:max-w-[440px]">
                <DialogHeader>
                    <DialogTitle>Start shift</DialogTitle>
                    <DialogDescription>
                        Count the cash before you start. It is the starting
                        point for the Close Shift count.
                    </DialogDescription>
                </DialogHeader>
                <CashInput
                    label="Opening cash in the drawer"
                    value={cash}
                    onChange={pick}
                    error={error}
                />
                <div className="flex flex-wrap gap-2">
                    {QUICK_CASH.map((n) => (
                        <Button
                            key={n}
                            type="button"
                            size="sm"
                            variant="secondary"
                            onClick={() => pick(n)}
                        >
                            {formatRupiah(n)}
                        </Button>
                    ))}
                </div>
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
                        disabled={sending || cash === null}
                    >
                        <ClockIcon /> Clock In
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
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
