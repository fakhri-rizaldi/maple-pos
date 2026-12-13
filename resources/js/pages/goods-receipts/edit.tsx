import { Head, router, useForm } from "@inertiajs/react";
import { AlertIcon, ArrowLeftIcon, CheckIcon, PlusIcon, TrashIcon } from "@/components/icons";
import { useEffect, useRef, useState } from "react";
import { Money } from "@/components/maple/money";
import { PageHeader } from "@/components/maple/page-header";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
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
import { formatRupiah } from "@/lib/money";
import { cn } from "@/lib/utils";

type Receipt = {
    id: number;
    number: string;
    supplier_id: number | null;
    supplier_note_no: string | null;
    status: "draft" | "posted";
    total: number;
    received_on: string;
    created_at: string;
    posted_at: string | null;
    user: string;
};
type Preview = {
    ingredient_id: number | null;
    purchase_unit_id: number | null;
    qty: number;
    price: number;
    line_total: number;
    base_qty: number | null;
    unit: string | null;
    avg_before: number | null;
    avg_after: number | null;
    last_price: number | null;
    price_change_pct: number | null;
};
type IngredientOption = {
    id: number;
    name: string;
    unit: string;
    purchase_units: { id: number; name: string; contains_qty: number }[];
};
type Line = {
    ingredient_id: string;
    purchase_unit_id: string;
    qty: string;
    price: string;
};

const num = (n: number) =>
    n.toLocaleString("id-ID", { maximumFractionDigits: 3 });
const time = (iso: string) =>
    new Date(iso).toLocaleTimeString("en-GB", {
        hour: "2-digit",
        minute: "2-digit",
    });
const blank: Line = {
    ingredient_id: "",
    purchase_unit_id: "",
    qty: "1",
    price: "",
};
// crypto.randomUUID needs a secure context; tablets on plain-http LAN fall back to getRandomValues.
const uuid = () =>
    crypto.randomUUID?.() ??
    "10000000-1000-4000-8000-100000000000".replace(/[018]/g, (c) =>
        (
            +c ^
            (crypto.getRandomValues(new Uint8Array(1))[0] & (15 >> (+c / 4)))
        ).toString(16),
    );

export default function GoodsReceiptEdit({
    receipt,
    lines,
    suppliers,
    ingredients,
}: {
    receipt: Receipt;
    lines: Preview[];
    suppliers: { id: number; name: string }[];
    ingredients: IngredientOption[];
}) {
    const draft = receipt.status === "draft";
    // One key per page visit: a retried Post (double tap, network retry) is recognised by the server.
    const [key] = useState(uuid);
    const [posting, setPosting] = useState(false);
    const form = useForm({
        supplier_id: receipt.supplier_id ? String(receipt.supplier_id) : "",
        received_on: receipt.received_on,
        supplier_note_no: receipt.supplier_note_no ?? "",
        lines: lines.map((l) => ({
            ingredient_id: String(l.ingredient_id ?? ""),
            purchase_unit_id: String(l.purchase_unit_id ?? ""),
            qty: String(l.qty),
            price: String(l.price),
        })),
    });

    // Average cost after and price flags are computed on the server: partial reload with the unsaved lines.
    const linesJson = JSON.stringify(form.data.lines);
    const first = useRef(true);
    useEffect(() => {
        if (first.current || !draft) {
            first.current = false;
            return;
        }
        const t = setTimeout(
            () =>
                router.reload({
                    only: ["lines"],
                    data: { lines: JSON.parse(linesJson) },
                }),
            400,
        );
        return () => clearTimeout(t);
    }, [linesJson, draft]);

    const setLine = (n: number, patch: Partial<Line>) =>
        form.setData(
            "lines",
            form.data.lines.map((l, i) => (i === n ? { ...l, ...patch } : l)),
        );
    const total = form.data.lines.reduce(
        (sum, l) => sum + Math.round(Number(l.qty || 0) * Number(l.price || 0)),
        0,
    );
    const busy = posting || form.processing;

    const post = () => {
        form.transform((d) => ({ ...d, idempotency_key: key }));
        form.post(`/goods-receipts/${receipt.id}/post`, {
            preserveScroll: true,
            onStart: () => setPosting(true),
            onFinish: () => {
                setPosting(false);
                form.transform((d) => d);
            },
        });
    };

    return (
        <>
            <Head title={receipt.number} />
            <div className="flex flex-col gap-5 p-4 md:p-6">
                <PageHeader
                    title={`${receipt.number} · ${draft ? "New receipt" : "Posted"}`}
                    subtitle={
                        draft
                            ? `Draft · started ${time(receipt.created_at)} by ${receipt.user}`
                            : `Posted ${new Date(receipt.posted_at!).toLocaleString("en-GB", { dateStyle: "medium", timeStyle: "short" })} · read only`
                    }
                    actions={
                        <>
                            <Button
                                variant="outline"
                                onClick={() => router.visit("/goods-receipts")}
                            >
                                <ArrowLeftIcon /> All receipts
                            </Button>
                            {draft && (
                                <>
                                    <Button
                                        variant="outline"
                                        disabled={busy}
                                        loading={form.processing && !posting}
                                        onClick={() =>
                                            form.put(
                                                `/goods-receipts/${receipt.id}`,
                                                { preserveScroll: true },
                                            )
                                        }
                                    >
                                        Save draft
                                    </Button>
                                    <Button
                                        disabled={busy}
                                        loading={posting}
                                        onClick={post}
                                    >
                                        <CheckIcon /> Post receipt
                                    </Button>
                                </>
                            )}
                        </>
                    }
                />
                {(form.errors as Record<string, string>).receipt && (
                    <p className="text-body text-destructive">
                        {(form.errors as Record<string, string>).receipt}
                    </p>
                )}

                <div className="grid grid-cols-1 gap-4 rounded-xl bg-card p-5 shadow-e1 md:grid-cols-[1fr_170px_190px]">
                    <div className="flex flex-col gap-1.5">
                        <span className="text-body font-medium">Supplier</span>
                        <Select
                            value={form.data.supplier_id}
                            onValueChange={(v) =>
                                form.setData("supplier_id", v)
                            }
                            disabled={!draft}
                        >
                            <SelectTrigger
                                aria-label="Supplier"
                                aria-invalid={
                                    form.errors.supplier_id ? true : undefined
                                }
                            >
                                <SelectValue placeholder="Pick a supplier" />
                            </SelectTrigger>
                            <SelectContent>
                                {suppliers.map((s) => (
                                    <SelectItem key={s.id} value={String(s.id)}>
                                        {s.name}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        {form.errors.supplier_id && (
                            <span className="text-caption text-destructive">
                                {form.errors.supplier_id}
                            </span>
                        )}
                    </div>
                    <Input
                        label="Received on"
                        type="date"
                        disabled={!draft}
                        value={form.data.received_on}
                        onChange={(e) =>
                            form.setData("received_on", e.target.value)
                        }
                        error={form.errors.received_on}
                    />
                    <Input
                        label="Supplier note no."
                        disabled={!draft}
                        value={form.data.supplier_note_no}
                        onChange={(e) =>
                            form.setData("supplier_note_no", e.target.value)
                        }
                        error={form.errors.supplier_note_no}
                    />
                </div>

                <div className="flex flex-col gap-4 rounded-xl bg-card p-5 shadow-e1">
                    <div className="overflow-x-auto rounded-lg border border-border">
                        <Table>
                            <TableHeader>
                                <TableRow className="h-10 hover:bg-transparent">
                                    <TableHead>Ingredient</TableHead>
                                    <TableHead>Purchase unit</TableHead>
                                    <TableHead>Qty</TableHead>
                                    <TableHead>Price / unit</TableHead>
                                    <TableHead>Line total</TableHead>
                                    <TableHead>Adds</TableHead>
                                    {draft && (
                                        <TableHead>
                                            Average cost after
                                        </TableHead>
                                    )}
                                    {draft && <TableHead />}
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {form.data.lines.map((l, n) => {
                                    const ingredient = ingredients.find(
                                        (i) => String(i.id) === l.ingredient_id,
                                    );
                                    const p = lines[n];
                                    const up =
                                        p?.price_change_pct != null &&
                                        p.price_change_pct > 0;
                                    const err = (f: string) =>
                                        (form.errors as Record<string, string>)[
                                            `lines.${n}.${f}`
                                        ];
                                    return (
                                        <TableRow key={n}>
                                            <TableCell className="min-w-48">
                                                <Select
                                                    value={l.ingredient_id}
                                                    disabled={!draft}
                                                    onValueChange={(v) => {
                                                        const pu =
                                                            ingredients.find(
                                                                (i) =>
                                                                    String(
                                                                        i.id,
                                                                    ) === v,
                                                            )
                                                                ?.purchase_units[0];
                                                        setLine(n, {
                                                            ingredient_id: v,
                                                            purchase_unit_id: pu
                                                                ? String(pu.id)
                                                                : "",
                                                        });
                                                    }}
                                                >
                                                    <SelectTrigger
                                                        aria-label={`Line ${n + 1} ingredient`}
                                                        aria-invalid={
                                                            err("ingredient_id")
                                                                ? true
                                                                : undefined
                                                        }
                                                    >
                                                        <SelectValue placeholder="Ingredient" />
                                                    </SelectTrigger>
                                                    <SelectContent>
                                                        {ingredients.map(
                                                            (i) => (
                                                                <SelectItem
                                                                    key={i.id}
                                                                    value={String(
                                                                        i.id,
                                                                    )}
                                                                >
                                                                    {i.name}
                                                                </SelectItem>
                                                            ),
                                                        )}
                                                    </SelectContent>
                                                </Select>
                                                {up && p.last_price && (
                                                    <span className="mt-1 flex items-center gap-1 text-caption text-warning">
                                                        <AlertIcon className="size-3" />{" "}
                                                        +{p.price_change_pct}%
                                                        vs last purchase (
                                                        {formatRupiah(
                                                            p.last_price,
                                                        )}
                                                        )
                                                    </span>
                                                )}
                                            </TableCell>
                                            <TableCell className="min-w-40">
                                                <Select
                                                    value={l.purchase_unit_id}
                                                    disabled={
                                                        !draft || !ingredient
                                                    }
                                                    onValueChange={(v) =>
                                                        setLine(n, {
                                                            purchase_unit_id: v,
                                                        })
                                                    }
                                                >
                                                    <SelectTrigger
                                                        aria-label={`Line ${n + 1} purchase unit`}
                                                        aria-invalid={
                                                            err(
                                                                "purchase_unit_id",
                                                            )
                                                                ? true
                                                                : undefined
                                                        }
                                                    >
                                                        <SelectValue placeholder="Unit" />
                                                    </SelectTrigger>
                                                    <SelectContent>
                                                        {ingredient?.purchase_units.map(
                                                            (u) => (
                                                                <SelectItem
                                                                    key={u.id}
                                                                    value={String(
                                                                        u.id,
                                                                    )}
                                                                >
                                                                    {u.name} ·{" "}
                                                                    {num(
                                                                        u.contains_qty,
                                                                    )}{" "}
                                                                    {
                                                                        ingredient.unit
                                                                    }
                                                                </SelectItem>
                                                            ),
                                                        )}
                                                    </SelectContent>
                                                </Select>
                                                {err("purchase_unit_id") && (
                                                    <span className="text-caption text-destructive">
                                                        {err(
                                                            "purchase_unit_id",
                                                        )}
                                                    </span>
                                                )}
                                            </TableCell>
                                            <TableCell>
                                                <Input
                                                    aria-label={`Line ${n + 1} qty`}
                                                    type="number"
                                                    min={0}
                                                    step="any"
                                                    className="w-20"
                                                    disabled={!draft}
                                                    value={l.qty}
                                                    onChange={(e) =>
                                                        setLine(n, {
                                                            qty: e.target.value,
                                                        })
                                                    }
                                                    error={err("qty")}
                                                />
                                            </TableCell>
                                            <TableCell>
                                                <Input
                                                    aria-label={`Line ${n + 1} price per unit`}
                                                    type="number"
                                                    min={0}
                                                    step={1}
                                                    className={cn(
                                                        "w-32",
                                                        up && "border-warning",
                                                    )}
                                                    disabled={!draft}
                                                    value={l.price}
                                                    onChange={(e) =>
                                                        setLine(n, {
                                                            price: e.target
                                                                .value,
                                                        })
                                                    }
                                                    error={err("price")}
                                                />
                                            </TableCell>
                                            <TableCell className="font-medium whitespace-nowrap">
                                                <Money
                                                    amount={Math.round(
                                                        Number(l.qty || 0) *
                                                            Number(
                                                                l.price || 0,
                                                            ),
                                                    )}
                                                />
                                            </TableCell>
                                            <TableCell className="whitespace-nowrap text-success">
                                                {p?.base_qty != null &&
                                                    `+${num(p.base_qty)} ${p.unit}`}
                                            </TableCell>
                                            {draft && (
                                                <TableCell className="whitespace-nowrap text-subtle-foreground">
                                                    {p?.avg_after != null &&
                                                        (p.avg_before &&
                                                        Math.round(
                                                            p.avg_before,
                                                        ) !==
                                                            Math.round(
                                                                p.avg_after,
                                                            )
                                                            ? `${formatRupiah(p.avg_before)} → ${formatRupiah(p.avg_after)} / ${p.unit}`
                                                            : `${formatRupiah(p.avg_after)} / ${p.unit}`)}
                                                </TableCell>
                                            )}
                                            {draft && (
                                                <TableCell className="text-right">
                                                    <Button
                                                        variant="ghost"
                                                        size="icon"
                                                        aria-label={`Remove line ${n + 1}`}
                                                        onClick={() =>
                                                            form.setData(
                                                                "lines",
                                                                form.data.lines.filter(
                                                                    (_, i) =>
                                                                        i !== n,
                                                                ),
                                                            )
                                                        }
                                                    >
                                                        <TrashIcon />
                                                    </Button>
                                                </TableCell>
                                            )}
                                        </TableRow>
                                    );
                                })}
                            </TableBody>
                        </Table>
                    </div>
                    <div className="flex flex-wrap items-start gap-6">
                        <div className="flex flex-1 flex-col items-start gap-2.5">
                            {draft && (
                                <Button
                                    variant="outline"
                                    size="sm"
                                    onClick={() =>
                                        form.setData("lines", [
                                            ...form.data.lines,
                                            blank,
                                        ])
                                    }
                                >
                                    <PlusIcon /> Add line
                                </Button>
                            )}
                            {form.errors.lines && (
                                <span className="text-caption text-destructive">
                                    {form.errors.lines}
                                </span>
                            )}
                            <p className="text-caption text-muted-foreground">
                                Post receipt adds stock in the base unit,
                                updates the weighted average cost and writes a
                                Goods receipt line to Stock History. Posted
                                receipts are not edited; fix mistakes with a
                                correction receipt.
                            </p>
                        </div>
                        <div className="flex w-full flex-col gap-2 rounded-lg bg-secondary p-4 md:w-80">
                            <div className="flex justify-between text-body">
                                <span>Lines</span>
                                <span>{form.data.lines.length}</span>
                            </div>
                            <div className="flex justify-between text-body-strong font-semibold">
                                <span>Total</span>
                                <Money amount={draft ? total : receipt.total} />
                            </div>
                            {!draft && (
                                <Badge tone="success" className="self-start">
                                    Posted
                                </Badge>
                            )}
                        </div>
                    </div>
                </div>
            </div>
        </>
    );
}
