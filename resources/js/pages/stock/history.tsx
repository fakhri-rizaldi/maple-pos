import { Head, Link, router } from "@inertiajs/react";
import { EmptyState } from "@/components/maple/empty-state";
import { PageHeader } from "@/components/maple/page-header";
import { StatCard } from "@/components/maple/stat-card";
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
import { cn } from "@/lib/utils";

type Movement = {
    id: number;
    created_at: string;
    ingredient: string;
    unit: string;
    type:
        "goods_receipt" | "sale" | "return_void" | "waste_void" | "adjustment";
    reference: string | null;
    reference_url: string | null;
    qty_change: number;
    balance_after: number;
    value: number;
    user: string | null;
};
type Stat = { value: number; refs: number; count?: number };
type Filters = {
    type: string;
    ingredient_id: string | null;
    from: string;
    to: string;
};

const TYPES = {
    goods_receipt: ["Goods receipt", "success"],
    sale: ["Sale", "neutral"],
    return_void: ["Return (void)", "warning"],
    waste_void: ["Waste (void)", "danger"],
    adjustment: ["Adjustment", "primary"],
} as const;
const num = (n: number) =>
    n.toLocaleString("id-ID", { maximumFractionDigits: 3 });
const signed = (n: number, f: (n: number) => string) =>
    (n > 0 ? "+" : n < 0 ? "-" : "") + f(Math.abs(n));
const when = (iso: string) => {
    const d = new Date(iso);
    const t = d.toLocaleTimeString("en-GB", {
        hour: "2-digit",
        minute: "2-digit",
    });
    return d.toDateString() === new Date().toDateString()
        ? `Today, ${t}`
        : `${d.toLocaleDateString("en-GB", { weekday: "short", day: "numeric", month: "short" })} · ${t}`;
};

export default function StockHistory({
    movements,
    filters,
    ingredients,
    stats,
}: {
    movements: {
        data: Movement[];
        current_page: number;
        last_page: number;
        total: number;
    };
    filters: Filters;
    ingredients: { id: number; name: string }[];
    stats: {
        goods_receipt: Stat;
        sale: Stat;
        waste_void: Stat;
        adjustment: Stat;
    };
}) {
    const go = (patch: Partial<Filters> & { page?: number }) =>
        router.get(
            "/stock-history",
            { ...filters, page: undefined, ...patch },
            { preserveState: true, preserveScroll: true, replace: true },
        );

    return (
        <>
            <Head title="Stock History" />
            <div className="flex flex-col gap-5 p-4 md:p-6">
                <PageHeader
                    title="Stock History"
                    subtitle="Every stock movement · sales, goods receipts, waste, voids and opname adjustments"
                />
                <div className="grid grid-cols-2 gap-3 xl:grid-cols-4">
                    <StatCard
                        label="Received"
                        value={
                            <span className="text-success">
                                {signed(
                                    stats.goods_receipt.value,
                                    formatRupiah,
                                )}
                            </span>
                        }
                        helper={`${stats.goods_receipt.refs} goods receipts`}
                    />
                    <StatCard
                        label="Used in sales"
                        value={signed(stats.sale.value, formatRupiah)}
                        helper="at average cost"
                    />
                    <StatCard
                        label="Waste"
                        value={
                            <span className="text-destructive">
                                {signed(stats.waste_void.value, formatRupiah)}
                            </span>
                        }
                        helper={`${stats.waste_void.count ?? 0} voids after cooking`}
                    />
                    <StatCard
                        label="Adjustments"
                        value={signed(stats.adjustment.value, formatRupiah)}
                        helper={`${stats.adjustment.count ?? 0} movements`}
                    />
                </div>

                <div className="flex flex-col gap-4 rounded-xl bg-card p-5 shadow-e1">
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
                                onValueChange={(v) =>
                                    go({
                                        ingredient_id: v === "all" ? null : v,
                                    })
                                }
                            >
                                <SelectTrigger
                                    className="w-48"
                                    aria-label="Filter by ingredient"
                                >
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="all">
                                        All ingredients
                                    </SelectItem>
                                    {ingredients.map((i) => (
                                        <SelectItem
                                            key={i.id}
                                            value={String(i.id)}
                                        >
                                            {i.name}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            <Input
                                aria-label="From"
                                type="date"
                                className="w-40"
                                value={filters.from}
                                max={filters.to}
                                onChange={(e) =>
                                    e.target.value &&
                                    go({ from: e.target.value })
                                }
                            />
                            <Input
                                aria-label="To"
                                type="date"
                                className="w-40"
                                value={filters.to}
                                min={filters.from}
                                onChange={(e) =>
                                    e.target.value && go({ to: e.target.value })
                                }
                            />
                        </div>
                    </div>
                    {movements.data.length === 0 ? (
                        <EmptyState
                            kind="no-results"
                            title="No stock movements"
                            description="Nothing moved for these filters."
                        />
                    ) : (
                        <div className="overflow-x-auto rounded-lg border border-border">
                            <Table>
                                <TableHeader>
                                    <TableRow className="h-10 hover:bg-transparent">
                                        <TableHead>Time</TableHead>
                                        <TableHead>Ingredient</TableHead>
                                        <TableHead>Type</TableHead>
                                        <TableHead>Reference</TableHead>
                                        <TableHead>Change</TableHead>
                                        <TableHead>Balance</TableHead>
                                        <TableHead>Value</TableHead>
                                        <TableHead>By</TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {movements.data.map((m) => (
                                        <TableRow key={m.id}>
                                            <TableCell className="whitespace-nowrap text-subtle-foreground">
                                                {when(m.created_at)}
                                            </TableCell>
                                            <TableCell className="font-medium">
                                                {m.ingredient}
                                            </TableCell>
                                            <TableCell>
                                                <Badge tone={TYPES[m.type][1]}>
                                                    {TYPES[m.type][0]}
                                                </Badge>
                                            </TableCell>
                                            <TableCell>
                                                {m.reference_url ? (
                                                    <Link
                                                        href={m.reference_url}
                                                        className="text-link"
                                                    >
                                                        {m.reference}
                                                    </Link>
                                                ) : (
                                                    <span className="text-subtle-foreground">
                                                        {m.reference ?? "—"}
                                                    </span>
                                                )}
                                            </TableCell>
                                            <TableCell
                                                className={cn(
                                                    "font-medium whitespace-nowrap",
                                                    m.qty_change < 0
                                                        ? "text-destructive"
                                                        : "text-success",
                                                )}
                                            >
                                                {signed(m.qty_change, num)}{" "}
                                                {m.unit}
                                            </TableCell>
                                            <TableCell className="whitespace-nowrap">
                                                {num(m.balance_after)} {m.unit}
                                            </TableCell>
                                            <TableCell className="whitespace-nowrap text-subtle-foreground">
                                                {signed(m.value, formatRupiah)}
                                            </TableCell>
                                            <TableCell className="text-subtle-foreground">
                                                {m.user ?? "System"}
                                            </TableCell>
                                        </TableRow>
                                    ))}
                                </TableBody>
                            </Table>
                        </div>
                    )}
                    <div className="flex items-center gap-3">
                        <span className="flex-1 text-caption text-muted-foreground">
                            Showing {movements.data.length} of{" "}
                            {movements.total.toLocaleString("id-ID")} movements
                            · read only, corrections go through Stock Opname
                        </span>
                        {movements.last_page > 1 && (
                            <Pagination
                                page={movements.current_page}
                                pageCount={movements.last_page}
                                onPageChange={(page) => go({ page })}
                            />
                        )}
                    </div>
                </div>
            </div>
        </>
    );
}
