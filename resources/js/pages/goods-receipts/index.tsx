import { Head, Link, router } from "@inertiajs/react";
import { PlusIcon } from "@/components/icons";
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
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from "@/components/ui/table";
import { Tabs } from "@/components/ui/tabs";
import { formatRupiah } from "@/lib/money";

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
type Stats = {
    received: number;
    receipts: number;
    suppliers: number;
    top_supplier: string | null;
    price_increases: number;
};

const cell = "px-0! first:pl-4! last:pr-4!";
const ZONE = "Asia/Jakarta";

/** "Today, 16:20" for today's receipts (posted or started time), else "Thu, 10 Dec"; received_on is a business date, read as a plain calendar day. */
function dayLabel(r: Receipt, today: string) {
    if (r.received_on === today)
        return `Today, ${new Date(r.at).toLocaleTimeString("en-GB", { hour: "2-digit", minute: "2-digit", timeZone: ZONE })}`;
    return new Date(`${r.received_on}T00:00:00Z`)
        .toLocaleDateString("en-GB", { weekday: "short", day: "numeric", month: "short", timeZone: "UTC" })
        .replace(/^(\w+) /, "$1, ");
}

export default function GoodsReceipts({
    receipts,
    today,
    suppliers,
    stats,
}: {
    receipts: Receipt[];
    today: string;
    suppliers: { id: number; name: string }[];
    stats: Stats;
}) {
    const [tab, setTab] = useState("all");
    const [supplier, setSupplier] = useState("all");
    const [starting, setStarting] = useState(false);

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
                        onClick={() =>
                            router.post(
                                "/goods-receipts",
                                {},
                                {
                                    onStart: () => setStarting(true),
                                    onFinish: () => setStarting(false),
                                },
                            )
                        }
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
                                <Table className="table-fixed border-separate border-spacing-0">
                                    <colgroup>
                                        {[136, 120, undefined, 60, 115, 101].map((w, n) => (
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
                                                <TableCell className={cell}>{r.supplier ?? "—"}</TableCell>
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
                    {/* Room for "Suggested to buy" (Phase 2, restock formula); keeps the table at the design's width. */}
                    <div aria-hidden className="hidden w-[360px] shrink-0 xl:block" />
                </div>
            </div>
        </>
    );
}
