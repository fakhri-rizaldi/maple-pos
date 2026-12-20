import { Head, Link, router, useForm } from "@inertiajs/react";
import { useState } from "react";
import { EmptyState } from "@/components/maple/empty-state";
import { ExportButton } from "@/components/maple/export-button";
import { ParameterSelect } from "@/components/maple/parameter-select";
import { WasteDialog } from "@/components/pos/waste-dialog";
import type { WasteForm } from "@/components/pos/waste-dialog";
import { Button } from "@/components/ui/button";
import { Field } from "@/components/ui/field";
import { SummaryCard } from "@/components/maple/summary-card";
import { Badge } from "@/components/ui/badge";
import { Input } from "@/components/ui/input";
import { Pagination } from "@/components/ui/pagination";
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
import { cn } from "@/lib/utils";

type Movement = {
    id: number;
    created_at: string;
    ingredient: string;
    unit: string;
    type:
        "goods_receipt" | "sale" | "return_void" | "waste_void" | "waste_spoiled" | "adjustment" | "shared_replace";
    reference: string | null;
    reference_url: string | null;
    qty_change: number;
    balance_after: number;
    value: number;
    user: string | null;
};
type Stat = { value: number; refs: number; count?: number; latest?: { note: string | null; at: string } | null };
type Filters = {
    type: string;
    ingredient_id: string | null;
    from: string;
    to: string;
};

const TYPES = {
    goods_receipt: ["Goods receipt", "success"],
    sale: ["Sale", "neutral"],
    return_void: ["Return (void)", "primary"],
    waste_void: ["Waste (void)", "danger"],
    waste_spoiled: ["Waste (spoiled)", "danger"],
    adjustment: ["Opname adjustment", "info"],
    shared_replace: ["Shared replacement", "info"],
} as const;
const num = (n: number) =>
    n.toLocaleString("id-ID", { maximumFractionDigits: 3 });
const signed = (n: number, f: (n: number) => string) =>
    (n > 0 ? "+" : n < 0 ? "-" : "") + f(Math.abs(n));
const ZONE = "Asia/Jakarta";
const short = (d: Date, o: Intl.DateTimeFormatOptions) => d.toLocaleDateString("en-GB", { timeZone: ZONE, ...o });
const when = (iso: string, today: string) => {
    const d = new Date(iso);
    const t = d.toLocaleTimeString("en-GB", { hour: "2-digit", minute: "2-digit", timeZone: ZONE });
    return d.toLocaleDateString("en-CA", { timeZone: ZONE }) === today
        ? `Today, ${t}`
        : `${short(d, { weekday: "short", day: "numeric", month: "short" }).replace(/^(\w+) /, "$1, ")} · ${t}`;
};
const cell = "px-0! first:pl-4! last:pr-4!";
const COLS = [141, 150, 165, 175, 100, 100, 120, undefined];

/** "1–12 Dec 2026"; the month is named once when both ends share it. */
function rangeLabel(from: string, to: string) {
    const f = new Date(`${from}T00:00:00Z`);
    const t = new Date(`${to}T00:00:00Z`);
    const o = (d: Date, x: Intl.DateTimeFormatOptions) => d.toLocaleDateString("en-GB", { timeZone: "UTC", ...x });
    if (from === to) return o(t, { day: "numeric", month: "short", year: "numeric" });
    if (f.getUTCFullYear() === t.getUTCFullYear() && f.getUTCMonth() === t.getUTCMonth())
        return `${f.getUTCDate()}–${o(t, { day: "numeric", month: "short", year: "numeric" })}`;
    return `${o(f, { day: "numeric", month: "short" })} – ${o(t, { day: "numeric", month: "short", year: "numeric" })}`;
}
const iso = (d: Date) => d.toISOString().slice(0, 10);
const addDays = (date: string, n: number) => iso(new Date(new Date(`${date}T00:00:00Z`).getTime() + n * 86_400_000));

export default function StockHistory({
    today,
    movements,
    filters,
    ingredients,
    waste,
    stats,
}: {
    today: string;
    movements: {
        data: Movement[];
        current_page: number;
        last_page: number;
        total: number;
    };
    filters: Filters;
    ingredients: { id: number; name: string }[];
    waste: WasteForm | null;
    stats: {
        goods_receipt: Stat;
        sale: Stat;
        waste_void: Stat;
        waste_spoiled: Stat;
        adjustment: Stat;
    };
}) {
    const go = (patch: Partial<Filters> & { page?: number }) =>
        router.get(
            "/stock-history",
            { ...filters, page: undefined, ...patch },
            { preserveState: true, preserveScroll: true, replace: true },
        );

    const presets = [
        { id: "month", label: "This month", from: `${today.slice(0, 8)}01`, to: today },
        { id: "week", label: "Last 7 days", from: addDays(today, -6), to: today },
        { id: "today", label: "Today", from: today, to: today },
    ];
    const [custom, setCustom] = useState(false);
    const matched = presets.find((p) => p.from === filters.from && p.to === filters.to)?.id;
    const showCustom = custom || !matched;
    const preset = showCustom ? "custom" : matched;
    const latest = stats.adjustment.latest;
    const [logging, setLogging] = useState(false);
    const spoiled = stats.waste_spoiled;

    return (
        <>
            <Head title="Stock History" />
            <div className="flex flex-1 flex-col gap-5 px-4 pb-4 md:px-0 md:pb-px">
                <div className="flex items-center gap-3">
                    <div className="flex min-w-0 flex-1 flex-col gap-1">
                        <h1 className="text-h1 text-foreground">Stock History</h1>
                        <p className="text-body text-muted-foreground">
                            Every stock movement · sales, goods receipts, waste, voids and opname adjustments
                        </p>
                    </div>
                    {waste && (
                        <Button variant="outline" onClick={() => setLogging(true)}>
                            Log waste
                        </Button>
                    )}
                    <ExportButton path="/stock-history/export" query={filters} />
                </div>
                <div className="grid grid-cols-2 gap-4 xl:grid-cols-4">
                    <SummaryCard
                        label="Received"
                        value={signed(stats.goods_receipt.value, formatRupiah)}
                        caption={`${stats.goods_receipt.refs} goods receipts`}
                        tone="success"
                    />
                    <SummaryCard label="Used in sales" value={signed(stats.sale.value, formatRupiah)} caption="at average cost" />
                    <SummaryCard
                        label="Waste"
                        value={signed(stats.waste_void.value + spoiled.value, formatRupiah)}
                        caption={`${stats.waste_void.count ?? 0} restaurant mistakes${spoiled.count ? ` · ${spoiled.count} spoiled` : ""}`}
                        tone="destructive"
                    />
                    <SummaryCard
                        label="Opname adjustments"
                        value={signed(stats.adjustment.value, formatRupiah)}
                        caption={
                            latest
                                ? [latest.note, short(new Date(latest.at), { day: "numeric", month: "short" })].filter(Boolean).join(" · ")
                                : "No adjustments"
                        }
                    />
                </div>

                <div className="flex flex-1 flex-col gap-4 rounded-xl bg-card p-5 shadow-e1">
                    <div className="flex flex-wrap items-center gap-3">
                        <Tabs
                            label="Type"
                            value={filters.type}
                            onValueChange={(type) => go({ type })}
                            items={[
                                { value: "all", label: "All" },
                                { value: "in", label: "In" },
                                { value: "sales", label: "Sales" },
                                { value: "waste", label: "Waste" },
                                { value: "adjustments", label: "Adjustments" },
                            ]}
                        />
                        <div className="ml-auto flex flex-wrap items-center gap-3">
                            <Select
                                value={filters.ingredient_id ?? "all"}
                                onValueChange={(v) => go({ ingredient_id: v === "all" ? null : v })}
                            >
                                <SelectTrigger className="w-auto" aria-label="Filter by ingredient">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="all">All ingredients</SelectItem>
                                    {ingredients.map((i) => (
                                        <SelectItem key={i.id} value={String(i.id)}>
                                            {i.name}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            {showCustom && (
                                <>
                                    <Input type="date" aria-label="From date" className="w-auto" value={filters.from} max={filters.to} onChange={(e) => e.target.value && go({ from: e.target.value })} />
                                    <Input type="date" aria-label="To date" className="w-auto" value={filters.to} min={filters.from} onChange={(e) => e.target.value && go({ to: e.target.value })} />
                                </>
                            )}
                            <Select
                                value={preset}
                                onValueChange={(v) => {
                                    const p = presets.find((x) => x.id === v);
                                    setCustom(!p);
                                    if (p) go({ from: p.from, to: p.to });
                                }}
                            >
                                <SelectTrigger className="w-auto" aria-label="Date range">
                                    <SelectValue>{rangeLabel(filters.from, filters.to)}</SelectValue>
                                </SelectTrigger>
                                <SelectContent>
                                    {presets.map((p) => (
                                        <SelectItem key={p.id} value={p.id}>
                                            {p.label}
                                        </SelectItem>
                                    ))}
                                    <SelectItem value="custom">Custom…</SelectItem>
                                </SelectContent>
                            </Select>
                        </div>
                    </div>
                    {movements.data.length === 0 ? (
                        <EmptyState kind="no-results" title="No stock movements" description="Nothing moved for these filters." />
                    ) : (
                        <div className="overflow-x-auto rounded-md border border-border">
                            <Table style={minTableWidth(COLS, 140)} className="table-fixed border-separate border-spacing-0">
                                <colgroup>
                                    {COLS.map((w, n) => (
                                        <col key={n} style={w ? { width: w } : undefined} />
                                    ))}
                                </colgroup>
                                <TableHeader>
                                    <TableRow>
                                        {["Time", "Ingredient", "Type", "Reference", "Change", "Balance", "Value", "By"].map((h) => (
                                            <TableHead key={h} className={cell}>
                                                {h}
                                            </TableHead>
                                        ))}
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {movements.data.map((m) => (
                                        <TableRow key={m.id} className="h-[52px] border-t-0 hover:bg-secondary [&>td]:border-b [&>td]:border-border">
                                            <TableCell className={`${cell} whitespace-nowrap text-subtle-foreground`}>{when(m.created_at, today)}</TableCell>
                                            <TableCell className={`${cell} text-body-strong`}>{m.ingredient}</TableCell>
                                            <TableCell className={cell}>
                                                <Badge tone={TYPES[m.type][1]}>{TYPES[m.type][0]}</Badge>
                                            </TableCell>
                                            <TableCell className={`${cell} truncate pr-2!`}>
                                                {m.reference_url ? (
                                                    <Link href={m.reference_url} className="text-link">
                                                        {m.reference}
                                                    </Link>
                                                ) : (
                                                    <span className="text-subtle-foreground">{m.reference ?? "—"}</span>
                                                )}
                                            </TableCell>
                                            <TableCell className={cn(cell, "text-body-strong whitespace-nowrap", m.qty_change < 0 ? "text-destructive" : "text-success")}>
                                                {signed(m.qty_change, num)} {m.unit}
                                            </TableCell>
                                            <TableCell className={`${cell} whitespace-nowrap`}>
                                                {num(m.balance_after)} {m.unit}
                                            </TableCell>
                                            <TableCell className={`${cell} whitespace-nowrap text-subtle-foreground`}>{signed(m.value, formatRupiah)}</TableCell>
                                            <TableCell className={`${cell} text-subtle-foreground`}>{m.user ?? "System"}</TableCell>
                                        </TableRow>
                                    ))}
                                </TableBody>
                            </Table>
                        </div>
                    )}
                    <div className="flex items-center gap-1.5">
                        <span className="flex-1 text-caption text-muted-foreground">
                            Showing {movements.data.length} of {movements.total.toLocaleString("id-ID")} movements · read only, corrections go
                            through Stock Opname
                        </span>
                        {movements.last_page > 1 && (
                            <Pagination page={movements.current_page} pageCount={movements.last_page} onPageChange={(page) => go({ page })} />
                        )}
                    </div>
                </div>
            </div>
            {waste && logging && <WasteDialog {...waste} onClose={() => setLogging(false)} />}
        </>
    );
}
