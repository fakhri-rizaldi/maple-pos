import { Head, router, usePage } from "@inertiajs/react";
import { BagIcon, WalletIcon, ClockIcon, LogoutIcon, ReceiptIcon, SoupIcon } from "@/components/icons";
import { useRef, useState } from "react";
import { Money } from "@/components/maple/money";
import { PageHeader } from "@/components/maple/page-header";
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
import { dashboard } from "@/routes";
import { cn, uuid } from "@/lib/utils";

type Shift = {
    id: number;
    opened_by: string;
    opened_at: string;
    opening_cash: number;
    cash_sales: number;
    cash_refunds: number;
    expected_cash: number;
};
type Props = {
    stats: { orders: number; revenue?: number };
    kitchen: { pending: number; cooking: number; ready: number };
    sales_by_hour?: { hour: number; total: number }[];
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

export default function Dashboard({
    stats,
    kitchen,
    sales_by_hour,
    shift,
}: Props) {
    const canShift =
        usePage().props.auth.user.permissions.includes("pos.shift");
    const [dialog, setDialog] = useState<"open" | "close" | null>(null);
    const peak = Math.max(1, ...(sales_by_hour ?? []).map((h) => h.total));

    return (
        <>
            <Head title="Dashboard" />
            <div className="flex flex-col gap-5 p-4 md:p-6">
                <PageHeader
                    title="Dashboard"
                    subtitle="Today's trading day"
                    actions={
                        canShift &&
                        (shift ? (
                            <>
                                <Badge tone="success">
                                    Shift active · since{" "}
                                    {clock(shift.opened_at)}
                                </Badge>
                                <Button
                                    variant="outline"
                                    onClick={() => setDialog("close")}
                                >
                                    <LogoutIcon /> Close Shift
                                </Button>
                            </>
                        ) : (
                            <Button onClick={() => setDialog("open")}>
                                <ClockIcon /> Clock In
                            </Button>
                        ))
                    }
                />

                <img
                    src="/images/hero-food.png"
                    alt=""
                    className="h-40 w-full rounded-xl object-cover md:h-52"
                />

                <div className="grid grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-5">
                    <StatCard
                        label="Orders today"
                        value={stats.orders}
                        icon={<BagIcon />}
                    />
                    {stats.revenue !== undefined && (
                        <StatCard
                            label="Revenue today"
                            value={<Money amount={stats.revenue} />}
                            tone="orange"
                            icon={<WalletIcon />}
                        />
                    )}
                    <StatCard
                        label="Pending"
                        value={kitchen.pending}
                        tone="plum"
                        icon={<ReceiptIcon />}
                        helper="kitchen"
                    />
                    <StatCard
                        label="Cooking"
                        value={kitchen.cooking}
                        tone="amber"
                        icon={<SoupIcon />}
                        helper="kitchen"
                    />
                    <StatCard
                        label="Ready"
                        value={kitchen.ready}
                        tone="leaf"
                        icon={<ReceiptIcon />}
                        helper="to serve"
                    />
                </div>

                {sales_by_hour && (
                <div className="flex flex-col gap-4 rounded-xl bg-card p-5 shadow-e1">
                    <h3 className="text-h4">Sales by hour</h3>
                    {sales_by_hour.length === 0 ? (
                        <p className="py-8 text-center text-body text-muted-foreground">
                            No sales yet today.
                        </p>
                    ) : (
                        <ul
                            className="flex h-48 items-end gap-2"
                            aria-label="Sales by hour"
                        >
                            {sales_by_hour.map((h) => (
                                <li
                                    key={h.hour}
                                    className="flex h-full min-w-0 flex-1 flex-col items-center justify-end gap-1"
                                    title={formatRupiah(h.total)}
                                >
                                    <div
                                        className={cn(
                                            "w-full rounded-t-md",
                                            h.total === peak
                                                ? "bg-orange-500"
                                                : "bg-primary",
                                        )}
                                        style={{
                                            height: `${(h.total / peak) * 100}%`,
                                        }}
                                    />
                                    <span className="text-caption text-muted-foreground">
                                        {String(h.hour).padStart(2, "0")}:00
                                    </span>
                                </li>
                            ))}
                        </ul>
                    )}
                </div>
                )}
            </div>

            {dialog === "open" && (
                <ClockInDialog onClose={() => setDialog(null)} />
            )}
            {dialog === "close" && shift && (
                <CloseShiftDialog
                    shift={shift}
                    onClose={() => setDialog(null)}
                />
            )}
        </>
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

Dashboard.layout = {
    breadcrumbs: [
        {
            title: "Dashboard",
            href: dashboard(),
        },
    ],
};
