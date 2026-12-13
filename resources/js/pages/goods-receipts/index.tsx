import { Head, Link, router } from "@inertiajs/react";
import { PlusIcon } from "@/components/icons";
import { useState } from "react";
import { EmptyState } from "@/components/maple/empty-state";
import { Money } from "@/components/maple/money";
import { PageHeader } from "@/components/maple/page-header";
import { StatCard } from "@/components/maple/stat-card";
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
    created_at: string;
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

const day = (iso: string) =>
    new Date(`${iso}T00:00:00`).toLocaleDateString("en-GB", {
        weekday: "short",
        day: "numeric",
        month: "short",
    });

export default function GoodsReceipts({
    receipts,
    suppliers,
    stats,
}: {
    receipts: Receipt[];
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
            <div className="flex flex-col gap-5 p-4 md:p-6">
                <PageHeader
                    title="Goods Receipt"
                    subtitle="What arrived from suppliers · adds stock and updates average cost"
                    actions={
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
                    }
                />
                <div className="grid grid-cols-2 gap-3 xl:grid-cols-4">
                    <StatCard
                        label="Received this month"
                        value={formatRupiah(stats.received)}
                        helper={`${stats.receipts} receipts`}
                    />
                    <StatCard
                        label="Suppliers"
                        value={stats.suppliers}
                        helper={
                            stats.top_supplier
                                ? `${stats.top_supplier} used most`
                                : undefined
                        }
                    />
                    <StatCard
                        label="Price increases"
                        value={`${stats.price_increases} items`}
                        helper="vs their previous purchase"
                    />
                    <StatCard
                        label="Drafts"
                        value={drafts.length}
                        helper={
                            drafts.length
                                ? `${drafts[0].number} · not posted yet`
                                : undefined
                        }
                    />
                </div>

                <div className="flex flex-col gap-4 rounded-xl bg-card p-5 shadow-e1">
                    <div className="flex flex-wrap items-center gap-3">
                        <Tabs
                            label="Status"
                            value={tab}
                            onValueChange={setTab}
                            items={[
                                {
                                    value: "all",
                                    label: `All ${receipts.length}`,
                                },
                                {
                                    value: "draft",
                                    label: `Draft ${drafts.length}`,
                                },
                                {
                                    value: "posted",
                                    label: `Posted ${receipts.length - drafts.length}`,
                                },
                            ]}
                        />
                        <Select value={supplier} onValueChange={setSupplier}>
                            <SelectTrigger
                                className="ml-auto w-48"
                                aria-label="Filter by supplier"
                            >
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="all">
                                    All suppliers
                                </SelectItem>
                                {suppliers.map((s) => (
                                    <SelectItem key={s.id} value={String(s.id)}>
                                        {s.name}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </div>
                    {shown.length === 0 ? (
                        <EmptyState
                            kind={receipts.length ? "no-results" : "no-data"}
                            title={
                                receipts.length
                                    ? "No receipts match"
                                    : "No goods receipts yet"
                            }
                            description={
                                receipts.length
                                    ? "Try another tab or supplier."
                                    : "Record the first delivery with New receipt."
                            }
                        />
                    ) : (
                        <div className="overflow-x-auto rounded-lg border border-border">
                            <Table>
                                <TableHeader>
                                    <TableRow className="h-10 hover:bg-transparent">
                                        <TableHead>Receipt</TableHead>
                                        <TableHead>Date</TableHead>
                                        <TableHead>Supplier</TableHead>
                                        <TableHead>Items</TableHead>
                                        <TableHead>Total</TableHead>
                                        <TableHead>Status</TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {shown.map((r) => (
                                        <TableRow
                                            key={r.id}
                                            className="cursor-pointer"
                                            onClick={() =>
                                                router.visit(
                                                    `/goods-receipts/${r.id}`,
                                                )
                                            }
                                        >
                                            <TableCell className="font-medium">
                                                <Link
                                                    href={`/goods-receipts/${r.id}`}
                                                >
                                                    {r.number}
                                                </Link>
                                            </TableCell>
                                            <TableCell className="text-subtle-foreground">
                                                {day(r.received_on)}
                                            </TableCell>
                                            <TableCell>
                                                {r.supplier ?? "—"}
                                            </TableCell>
                                            <TableCell className="text-subtle-foreground">
                                                {r.items}
                                            </TableCell>
                                            <TableCell className="font-medium">
                                                <Money amount={r.total} />
                                            </TableCell>
                                            <TableCell>
                                                <Badge
                                                    tone={
                                                        r.status === "draft"
                                                            ? "neutral"
                                                            : "success"
                                                    }
                                                >
                                                    {r.status === "draft"
                                                        ? "Draft"
                                                        : "Posted"}
                                                </Badge>
                                            </TableCell>
                                        </TableRow>
                                    ))}
                                </TableBody>
                            </Table>
                        </div>
                    )}
                </div>
            </div>
        </>
    );
}
