import { Head, Link, router } from "@inertiajs/react";
import { PlusIcon, PrinterIcon } from "@/components/icons";
import { useState } from "react";
import { Money } from "@/components/maple/money";
import { EmptyState } from "@/components/maple/empty-state";
import { SummaryCard } from "@/components/maple/summary-card";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from "@/components/ui/select";
import { minTableWidth,
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from "@/components/ui/table";
import { Tabs } from "@/components/ui/tabs";
import { formatRupiah } from "@/lib/money";
import { qty } from "@/lib/opname";

type Receipt = {
    id: number;
    number: string;
    received_on: string;
    at: string;
    supplier_id: number | null;
    supplier: string | null;
    items: number;
    total: number;
    status: "draft" | "posted";
};
type Suggestion = {
    id: number;
    name: string;
    // Absent for users without stock.history: the card then shows what to buy, never the stock on hand.
    days_left?: number;
    tone?: "danger" | "warning" | "success";
    stock?: number;
    buy_units: number;
    unit_name: string;
    base_qty: number;
    base_unit: string;
    order_by: string;
    enough_until: string | null;
};
type Stats = {
    received: number;
    receipts: number;
    suppliers: number;
    top_supplier: string | null;
    price_increases: number;
};

const cell = "px-0! first:pl-4! last:pr-4!";
const ZONE = "Asia/Jakarta";
const MEASURE = /^(kg|g|l|ml|pcs)$/i;
const plain = (iso: string) =>
    new Date(`${iso}T00:00:00Z`)
        .toLocaleDateString("en-GB", { weekday: "short", day: "numeric", month: "short", timeZone: "UTC" })
        .replace(/^(\w+) /, "$1, ");

function suggestionLine(s: Suggestion) {
    if (s.enough_until) return `Enough until ${plain(s.enough_until)}`;
    const measure = MEASURE.test(s.unit_name);
    const name = s.unit_name.toLowerCase() + (s.buy_units !== 1 && !measure ? "s" : "");
    return `${qty(s.buy_units)} ${name}${measure ? "" : ` (${qty(s.base_qty)} ${s.base_unit})`}`;
}
function daysLeft(s: Suggestion) {
    if (s.stock === undefined || s.days_left === undefined) return null;
    if (s.stock <= 0) return "Out of stock";
    const d = Math.floor(s.days_left);
    return d < 1 ? "Under a day" : `${d} ${d === 1 ? "day" : "days"} left`;
}

/** "Today, 16:20" for today's receipts (posted or started time), else "Thu, 10 Dec"; received_on is a business date, read as a plain calendar day. */
function dayLabel(r: Receipt, today: string) {
    if (r.received_on === today)
        return `Today, ${new Date(r.at).toLocaleTimeString("en-GB", { hour: "2-digit", minute: "2-digit", timeZone: ZONE })}`;
    return new Date(`${r.received_on}T00:00:00Z`)
        .toLocaleDateString("en-GB", { weekday: "short", day: "numeric", month: "short", timeZone: "UTC" })
        .replace(/^(\w+) /, "$1, ");
}

const COLS = [136, 120, undefined, 60, 115, 101];

export default function GoodsReceipts({
    receipts,
    today,
    restock,
    suppliers,
    stats,
}: {
    receipts: Receipt[];
    today: string;
    restock: Suggestion[];
    suppliers: { id: number; name: string }[];
    stats: Stats;
}) {
    const [tab, setTab] = useState("all");
    const [supplier, setSupplier] = useState("all");
    const [starting, setStarting] = useState(false);
    const startReceipt = () =>
        router.post("/goods-receipts", {}, { onStart: () => setStarting(true), onFinish: () => setStarting(false) });

    const drafts = receipts.filter((r) => r.status === "draft");
    const shown = receipts.filter(
        (r) =>
            (tab === "all" || r.status === tab) &&
            (supplier === "all" || String(r.supplier_id) === supplier),
    );

    return (
        <>
            <Head title="Goods Receipt" />
            <div className="flex flex-1 flex-col gap-5 px-4 pb-4 md:px-0 md:pb-px">
                <div className="flex items-center gap-3">
                    <div className="flex min-w-0 flex-1 flex-col gap-1">
                        <h1 className="text-h1 text-foreground">Goods Receipt</h1>
                        <p className="text-body text-muted-foreground">
                            What arrived from suppliers · adds stock and updates average cost
                        </p>
                    </div>
                    <Button
                        loading={starting}
                        onClick={startReceipt}
                    >
                        <PlusIcon /> New receipt
                    </Button>
                </div>
                <div className="grid grid-cols-2 gap-4 xl:grid-cols-4">
                    <SummaryCard
                        label="Received this month"
                        value={formatRupiah(stats.received)}
                        caption={`${stats.receipts} receipts`}
                    />
                    <SummaryCard
                        label="Suppliers"
                        value={stats.suppliers}
                        caption={
                            stats.top_supplier
                                ? `${stats.top_supplier} used most`
                                : "\u00a0"
                        }
                    />
                    <SummaryCard
                        label="Price increases"
                        value={`${stats.price_increases} items`}
                        caption="vs their previous purchase"
                        tone="warning"
                    />
                    <SummaryCard
                        label="Drafts"
                        value={drafts.length}
                        caption={
                            drafts.length
                                ? `${drafts[0].number} · not posted yet`
                                : "Nothing waiting to be posted"
                        }
                        tone="muted"
                    />
                </div>

                <div className="flex flex-1 gap-4">
                    <div className="flex flex-1 flex-col gap-4 rounded-xl bg-card p-5 shadow-e1">
                        <div className="flex flex-wrap items-center gap-3">
                            <Tabs
                                label="Status"
                                value={tab}
                                onValueChange={setTab}
                                items={[
                                    { value: "all", label: `All ${receipts.length}` },
                                    { value: "draft", label: `Draft ${drafts.length}` },
                                    { value: "posted", label: `Posted ${receipts.length - drafts.length}` },
                                ]}
                            />
                            <div className="ml-auto">
                                <Select value={supplier} onValueChange={setSupplier}>
                                    <SelectTrigger className="w-auto" aria-label="Filter by supplier">
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="all">All suppliers</SelectItem>
                                        {suppliers.map((s) => (
                                            <SelectItem key={s.id} value={String(s.id)}>
                                                {s.name}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>
                        </div>
                        {shown.length === 0 ? (
                            <EmptyState
                                kind={receipts.length ? "no-results" : "no-data"}
                                title={receipts.length ? "No receipts match" : "No goods receipts yet"}
                                description={
                                    receipts.length
                                        ? "Try another tab or supplier."
                                        : "Record the first delivery with New receipt."
                                }
                            />
                        ) : (
                            <div className="overflow-hidden rounded-md border border-border">
                                <Table style={minTableWidth(COLS, 150)} className="table-fixed border-separate border-spacing-0">
                                    <colgroup>
                                        {COLS.map((w, n) => (
                                            <col key={n} style={w ? { width: w } : undefined} />
                                        ))}
                                    </colgroup>
                                    <TableHeader>
                                        <TableRow>
                                            {["Receipt", "Date", "Supplier", "Items", "Total", "Status"].map((h) => (
                                                <TableHead key={h} className={cell}>
                                                    {h}
                                                </TableHead>
                                            ))}
                                        </TableRow>
                                    </TableHeader>
                                    <TableBody>
                                        {shown.map((r) => (
                                            <TableRow
                                                key={r.id}
                                                className="h-14 cursor-pointer border-t-0 hover:bg-secondary [&>td]:border-b [&>td]:border-border"
                                                onClick={() => router.visit(`/goods-receipts/${r.id}`)}
                                            >
                                                <TableCell className={`${cell} text-body-strong`}>
                                                    <Link href={`/goods-receipts/${r.id}`}>{r.number}</Link>
                                                </TableCell>
                                                <TableCell className={`${cell} text-subtle-foreground`}>
                                                    {dayLabel(r, today)}
                                                </TableCell>
                                                <TableCell className={`${cell} whitespace-normal pr-2!`}>{r.supplier ?? "—"}</TableCell>
                                                <TableCell className={`${cell} text-subtle-foreground`}>{r.items}</TableCell>
                                                <TableCell className={`${cell} text-body-strong`}>
                                                    <Money amount={r.total} />
                                                </TableCell>
                                                <TableCell className={cell}>
                                                    <Badge tone={r.status === "draft" ? "neutral" : "success"}>
                                                        {r.status === "draft" ? "Draft" : "Posted"}
                                                    </Badge>
                                                </TableCell>
                                            </TableRow>
                                        ))}
                                    </TableBody>
                                </Table>
                            </div>
                        )}
                    </div>
                    <section aria-label="Suggested to buy" className="hidden w-[360px] shrink-0 flex-col gap-4 rounded-xl bg-card p-5 shadow-e1 xl:flex print:flex">
                        <h2 className="text-h4 text-foreground">Suggested to buy</h2>
                        <p className="text-caption text-muted-foreground">
                            From the forecast and current stock (lead time and min stock per ingredient).
                        </p>
                        {restock.length === 0 && (
                            <p className="text-caption text-muted-foreground">Nothing to buy yet: no ingredient has been used in the last 14 days.</p>
                        )}
                        {restock.map((s) => (
                            <div key={s.id} title={`Order by ${plain(s.order_by)}`} className="flex items-center gap-2.5 rounded-xl bg-secondary px-3 py-2.5">
                                <div className="flex min-w-0 flex-1 flex-col gap-0.5">
                                    <span className="text-body-strong text-foreground">{s.name}</span>
                                    <span className="text-caption text-muted-foreground">{suggestionLine(s)}</span>
                                </div>
                                {s.tone && <Badge tone={s.tone}>{daysLeft(s)}</Badge>}
                            </div>
                        ))}
                        <div className="flex-1" aria-hidden />
                        <div className="flex gap-2 print:hidden">
                            <Button variant="outline" size="sm" onClick={() => window.print()}>
                                <PrinterIcon /> Print list
                            </Button>
                            <div className="flex-1" aria-hidden />
                            <Button size="sm" loading={starting} onClick={startReceipt}>
                                <PlusIcon /> Start receipt
                            </Button>
                        </div>
                    </section>
                </div>
            </div>
        </>
    );
}
