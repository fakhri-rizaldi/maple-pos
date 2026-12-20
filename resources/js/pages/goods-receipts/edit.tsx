import { Head, router, useForm } from "@inertiajs/react";
import { AlertIcon, CheckIcon, PlusIcon, TrashIcon, UploadIcon } from "@/components/icons";
import * as React from "react";
import { useEffect, useRef, useState } from "react";
import { AddPurchaseUnitDialog } from "@/components/maple/add-purchase-unit-dialog";
import { Money } from "@/components/maple/money";
import { FormattedInput } from "@/components/maple/formatted-input";
import { IconButton } from "@/components/maple/icon-button";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import {
    Select,
    SelectContent,
    SelectItem,
    SelectSeparator,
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
import { useCompact } from "@/hooks/use-compact";
import { formatRupiah } from "@/lib/money";
import { cn } from "@/lib/utils";

type Receipt = {
    id: number;
    number: string;
    supplier_id: number | null;
    store_name: string | null;
    supplier_note_no: string | null;
    status: "draft" | "posted";
    total: number;
    discount: number;
    photo_url: string | null;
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

const cell = "px-0! first:pl-4! last:pr-4!";
const day = (iso: string) =>
    new Date(`${iso}T00:00:00Z`).toLocaleDateString("en-GB", { day: "numeric", month: "short", year: "numeric", timeZone: "UTC" });
// Reads "12 Dec 2026" at rest; switches to the native date field while it has focus.
function DateField({ value, onValue, ...props }: { value: string; onValue: (v: string) => void } & Omit<React.ComponentProps<typeof Input>, "value" | "onChange" | "type">) {
    const [focused, setFocused] = useState(false);
    return (
        <Input
            {...props}
            type={focused ? "date" : "text"}
            readOnly={!focused && !props.disabled}
            value={focused || !value ? value : day(value)}
            onChange={(e) => onValue(e.target.value)}
            onFocus={() => setFocused(true)}
            onBlur={() => setFocused(false)}
        />
    );
}
/** "1,5" (Indonesian) and "1.5" both mean 1.5: comma becomes the point, anything but digits and one point is dropped. */
export const cleanQty = (v: string) => {
    const [int, ...rest] = v.replace(/,/g, ".").replace(/[^\d.]/g, "").split(".");
    return rest.length ? `${int}.${rest.join("")}` : int;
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
    can_add_unit,
}: {
    receipt: Receipt;
    lines: Preview[];
    suppliers: { id: number; name: string }[];
    ingredients: IngredientOption[];
    can_add_unit: boolean;
}) {
    const draft = receipt.status === "draft";
    // One key per page visit: a retried Post (double tap, network retry) is recognised by the server.
    const [key] = useState(uuid);
    const [posting, setPosting] = useState(false);
    const form = useForm({
        supplier_id: receipt.supplier_id ? String(receipt.supplier_id) : receipt.store_name !== null ? "other" : "",
        store_name: receipt.store_name ?? "",
        received_on: receipt.received_on,
        supplier_note_no: receipt.supplier_note_no ?? "",
        discount: String(receipt.discount),
        lines: lines.map((l) => ({
            ingredient_id: String(l.ingredient_id ?? ""),
            purchase_unit_id: String(l.purchase_unit_id ?? ""),
            qty: String(l.qty),
            price: String(l.price),
        })),
    });

    // Average cost after and price flags are computed on the server: partial reload with the unsaved lines.
    const linesJson = JSON.stringify(form.data.lines);
    const discountValue = form.data.discount;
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
                    data: { lines: JSON.parse(linesJson), discount: discountValue },
                }),
            400,
        );
        return () => clearTimeout(t);
    }, [linesJson, discountValue, draft]);

    const [addUnitFor, setAddUnitFor] = useState<number | null>(null); // line index
    const addUnitIngredient = ingredients.find((i) => String(i.id) === form.data.lines[addUnitFor ?? -1]?.ingredient_id);
    const pickUnit = (n: number, v: string) => (v === "__add" ? setAddUnitFor(n) : setLine(n, { purchase_unit_id: v }));
    const addUnitItem = can_add_unit && (
        <>
            <SelectSeparator />
            <SelectItem value="__add">+ Add purchase unit</SelectItem>
        </>
    );

    const setLine = (n: number, patch: Partial<Line>) =>
        form.setData(
            "lines",
            form.data.lines.map((l, i) => (i === n ? { ...l, ...patch } : l)),
        );
    const total = form.data.lines.reduce(
        (sum, l) => sum + Math.round(Number(l.qty || 0) * Number(l.price || 0)),
        0,
    );
    const discount = Math.min(Number(form.data.discount || 0), total);
    const photoInput = useRef<HTMLInputElement>(null);
    const uploadPhoto = (file: File | undefined) =>
        file && router.post(`/goods-receipts/${receipt.id}/photo`, { photo: file }, { forceFormData: true, preserveScroll: true });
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

    const compact = useCompact();
    const cards = draft && compact;
    const err0 = form.errors as Record<string, string>;
    const widths = draft ? [undefined, 176, 80, 140, 120, 100, 170, 52] : [undefined, 176, 96, 156, 136, 116];

    return (
        <>
            <Head title={receipt.number} />
            <div className="pos-touch flex flex-1 flex-col gap-5 px-4 pb-4 md:px-0 md:pb-px">
                <div className="flex items-center gap-3">
                    <div className="flex min-w-0 flex-1 flex-col gap-1">
                        <h1 className="text-h1 text-foreground">{`${receipt.number} · ${draft ? "New receipt" : "Posted"}`}</h1>
                        <p className="text-body text-muted-foreground">
                            {draft
                                ? `Draft · started ${time(receipt.created_at)} by ${receipt.user}`
                                : `Posted ${new Date(receipt.posted_at!).toLocaleString("en-GB", { dateStyle: "medium", timeStyle: "short" })} · read only`}
                        </p>
                    </div>
                    {draft && (
                        <>
                            <Button
                                variant="outline"
                                disabled={busy}
                                loading={form.processing && !posting}
                                onClick={() => form.put(`/goods-receipts/${receipt.id}`, { preserveScroll: true })}
                            >
                                Save draft
                            </Button>
                            <Button disabled={busy} loading={posting} onClick={post}>
                                <CheckIcon /> Post receipt
                            </Button>
                        </>
                    )}
                </div>
                {err0.receipt && <p className="text-body text-destructive">{err0.receipt}</p>}

                                <div className="grid grid-cols-1 items-end gap-4 rounded-xl bg-card p-5 shadow-e1 md:grid-cols-[1fr_170px_190px] xl:grid-cols-[1fr_170px_190px_162px]">
                    <div className="flex flex-col gap-1.5">
                        <span className="text-body-strong text-foreground">Supplier</span>
                        <Select value={form.data.supplier_id} onValueChange={(v) => form.setData("supplier_id", v)} disabled={!draft}>
                            <SelectTrigger aria-label="Supplier" aria-invalid={form.errors.supplier_id ? true : undefined}>
                                <SelectValue placeholder="Pick a supplier" />
                            </SelectTrigger>
                            <SelectContent>
                                {suppliers.map((s) => (
                                    <SelectItem key={s.id} value={String(s.id)}>
                                        {s.name}
                                    </SelectItem>
                                ))}
                                <SelectSeparator />
                                <SelectItem value="other">Other store</SelectItem>
                            </SelectContent>
                        </Select>
                        {form.data.supplier_id === "other" && (
                            <Input
                                label="Store name"
                                placeholder="e.g. Toko Sinar"
                                maxLength={100}
                                disabled={!draft}
                                value={form.data.store_name}
                                onChange={(e) => form.setData("store_name", e.target.value)}
                                error={form.errors.store_name}
                            />
                        )}
                        {form.errors.supplier_id && <span className="text-caption text-destructive">{form.errors.supplier_id}</span>}
                    </div>
                    <DateField
                        label="Received on"
                        disabled={!draft}
                        value={form.data.received_on}
                        onValue={(v) => form.setData("received_on", v)}
                        error={form.errors.received_on}
                    />
                    <Input
                        label="Supplier note no."
                        disabled={!draft}
                        value={form.data.supplier_note_no}
                        onChange={(e) => form.setData("supplier_note_no", e.target.value)}
                        error={form.errors.supplier_note_no}
                    />
                    {/* Allowed on posted receipts too: the note often arrives after posting. */}
                    <div className="flex flex-col gap-1.5">
                        <input
                            ref={photoInput}
                            type="file"
                            accept="image/jpeg,image/png,image/webp"
                            className="hidden"
                            aria-label="Photo of note file"
                            onChange={(e) => {
                                uploadPhoto(e.target.files?.[0]);
                                e.target.value = "";
                            }}
                        />
                        {(form.errors as Record<string, string>).photo && <span className="text-caption text-destructive">{(form.errors as Record<string, string>).photo}</span>}
                        <div className="flex items-center gap-2">
                            <Button variant="outline" className="min-w-0 flex-1" onClick={() => photoInput.current?.click()}>
                                <UploadIcon /> Photo of note
                            </Button>
                            {receipt.photo_url && (
                                <a href={receipt.photo_url} target="_blank" rel="noreferrer" aria-label="View photo of note" className="shrink-0">
                                    <img src={receipt.photo_url} alt="Photo of note" className="size-10 rounded-md border border-border object-cover" />
                                </a>
                            )}
                        </div>
                    </div>
                </div>

                <div className="flex flex-1 flex-col gap-4 rounded-xl bg-card p-5 shadow-e1">
                    {!draft && (
                        <ul className="flex flex-col gap-3 md:hidden" aria-label="Receipt lines">
                            {form.data.lines.map((l, n) => {
                                const ingredient = ingredients.find((i) => String(i.id) === l.ingredient_id);
                                const unit = ingredient?.purchase_units.find((u) => String(u.id) === l.purchase_unit_id);
                                const p = lines[n];
                                return (
                                    <li key={n} className="flex flex-col gap-1 rounded-md border border-border p-3">
                                        <div className="flex items-baseline justify-between gap-2">
                                            <span className="text-body-strong">{ingredient?.name ?? "—"}</span>
                                            <Money amount={Math.round(Number(l.qty || 0) * Number(l.price || 0))} className="text-body-strong" />
                                        </div>
                                        <p className="text-body-sm text-subtle-foreground">
                                            {num(Number(l.qty))} {unit && ingredient ? `${unit.name} · ${num(unit.contains_qty)} ${ingredient.unit}` : ""} × <Money amount={Number(l.price)} />
                                        </p>
                                        {p?.base_qty != null && <p className="text-body-sm text-success">+{num(p.base_qty)} {p.unit}</p>}
                                    </li>
                                );
                            })}
                        </ul>
                    )}
                    {cards && (
                        <ul className="flex flex-col gap-3" aria-label="Receipt lines">
                            {form.data.lines.map((l, n) => {
                                const ingredient = ingredients.find((i) => String(i.id) === l.ingredient_id);
                                const p = lines[n];
                                const up = p?.price_change_pct != null && p.price_change_pct > 0;
                                const err = (f: string) => (form.errors as Record<string, string>)[`lines.${n}.${f}`];
                                return (
                                    <li key={n} className="flex flex-col gap-3 rounded-md border border-border p-3">
                                        <Select
                                            value={l.ingredient_id}
                                            onValueChange={(v) => {
                                                const pu = ingredients.find((i) => String(i.id) === v)?.purchase_units[0];
                                                setLine(n, { ingredient_id: v, purchase_unit_id: pu ? String(pu.id) : "" });
                                            }}
                                        >
                                            <SelectTrigger aria-label={`Line ${n + 1} ingredient`} aria-invalid={err("ingredient_id") ? true : undefined}>
                                                <SelectValue placeholder="Pick ingredient" />
                                            </SelectTrigger>
                                            <SelectContent>
                                                {ingredients.map((i) => (
                                                    <SelectItem key={i.id} value={String(i.id)}>{i.name}</SelectItem>
                                                ))}
                                            </SelectContent>
                                        </Select>
                                        {err("ingredient_id") && <span className="text-caption text-destructive">{err("ingredient_id")}</span>}
                                        {up && p.last_price && (
                                            <span className="flex items-center gap-1 text-caption text-warning">
                                                <AlertIcon size={12} /> +{p.price_change_pct}% vs last purchase ({formatRupiah(p.last_price)})
                                            </span>
                                        )}
                                        {ingredient && (
                                            <Select value={l.purchase_unit_id} onValueChange={(v) => pickUnit(n, v)}>
                                                <SelectTrigger aria-label={`Line ${n + 1} purchase unit`} aria-invalid={err("purchase_unit_id") ? true : undefined}>
                                                    <SelectValue placeholder="Unit" />
                                                </SelectTrigger>
                                                <SelectContent>
                                                    {ingredient.purchase_units.map((u) => (
                                                        <SelectItem key={u.id} value={String(u.id)}>
                                                            {u.name} · {num(u.contains_qty)} {ingredient.unit}
                                                        </SelectItem>
                                                    ))}
                                                    {addUnitItem}
                                                </SelectContent>
                                            </Select>
                                        )}
                                        {err("purchase_unit_id") && <span className="text-caption text-destructive">{err("purchase_unit_id")}</span>}
                                        <div className="grid grid-cols-[96px_1fr] gap-3">
                                            <Input
                                                aria-label={`Line ${n + 1} qty`}
                                                inputMode="decimal"
                                                className="text-body-strong"
                                                value={l.qty}
                                                onChange={(e) => setLine(n, { qty: cleanQty(e.target.value) })}
                                                error={!!err("qty")}
                                            />
                                            <FormattedInput
                                                aria-label={`Line ${n + 1} price per unit`}
                                                className={cn("text-body-strong", up && "border-2 border-primary")}
                                                value={l.price}
                                                format={formatRupiah}
                                                onValue={(v) => setLine(n, { price: v.replace(/\D/g, "") })}
                                                error={!!err("price")}
                                            />
                                        </div>
                                        {(err("qty") || err("price")) && <span className="text-caption text-destructive">{err("qty") ?? err("price")}</span>}
                                        <div className="flex items-center justify-between gap-2">
                                            <div className="flex min-w-0 flex-col">
                                                <Money amount={Math.round(Number(l.qty || 0) * Number(l.price || 0))} className="text-body-strong" />
                                                {p?.base_qty != null && <span className="text-body-sm text-success">+{num(p.base_qty)} {p.unit}</span>}
                                            </div>
                                            <IconButton
                                                variant="ghost"
                                                className="text-muted-foreground"
                                                aria-label={`Remove line ${n + 1}`}
                                                icon={<TrashIcon />}
                                                onClick={() => form.setData("lines", form.data.lines.filter((_, i) => i !== n))}
                                            />
                                        </div>
                                    </li>
                                );
                            })}
                        </ul>
                    )}
                    {!cards && <div className={cn("overflow-x-auto rounded-md border border-border", !draft && "max-md:hidden")}>
                        <Table style={minTableWidth(widths, 160)} className="table-fixed border-separate border-spacing-0">
                            <colgroup>
                                {widths.map((w, n) => (
                                    <col key={n} style={w ? { width: w } : undefined} />
                                ))}
                            </colgroup>
                            <TableHeader>
                                <TableRow>
                                    {["Ingredient", "Purchase unit", "Qty", "Price / unit", "Line total", "Adds"].map((h) => (
                                        <TableHead key={h} className={cell}>{h}</TableHead>
                                    ))}
                                    {draft && <TableHead className={cell}>Average cost after</TableHead>}
                                    {draft && (
                                        <TableHead className={cell}>
                                            <span className="sr-only">Remove</span>
                                        </TableHead>
                                    )}
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {form.data.lines.map((l, n) => {
                                    const ingredient = ingredients.find((i) => String(i.id) === l.ingredient_id);
                                    const unit = ingredient?.purchase_units.find((u) => String(u.id) === l.purchase_unit_id);
                                    const p = lines[n];
                                    const up = p?.price_change_pct != null && p.price_change_pct > 0;
                                    const err = (f: string) => (form.errors as Record<string, string>)[`lines.${n}.${f}`];
                                    return (
                                        <TableRow key={n} className="h-16 border-t-0 hover:bg-secondary [&>td]:border-b [&>td]:border-border">
                                            <TableCell className={cell}>
                                                {ingredient && !err("ingredient_id") ? (
                                                    <div className="flex flex-col gap-0.5">
                                                        <span className="text-body-strong">{ingredient.name}</span>
                                                        {up && p.last_price && (
                                                            <span className="flex items-center gap-1 text-caption text-warning">
                                                                <AlertIcon size={12} /> +{p.price_change_pct}% vs last purchase ({formatRupiah(p.last_price)})
                                                            </span>
                                                        )}
                                                    </div>
                                                ) : (
                                                    <div className="pr-3">
                                                        <Select
                                                            value={l.ingredient_id}
                                                            disabled={!draft}
                                                            onValueChange={(v) => {
                                                                const pu = ingredients.find((i) => String(i.id) === v)?.purchase_units[0];
                                                                setLine(n, { ingredient_id: v, purchase_unit_id: pu ? String(pu.id) : "" });
                                                            }}
                                                        >
                                                            <SelectTrigger aria-label={`Line ${n + 1} ingredient`} aria-invalid={err("ingredient_id") ? true : undefined}>
                                                                <SelectValue placeholder="Pick ingredient" />
                                                            </SelectTrigger>
                                                            <SelectContent>
                                                                {ingredients.map((i) => (
                                                                    <SelectItem key={i.id} value={String(i.id)}>{i.name}</SelectItem>
                                                                ))}
                                                            </SelectContent>
                                                        </Select>
                                                    </div>
                                                )}
                                            </TableCell>
                                            <TableCell className={cell}>
                                                {draft && ingredient && (ingredient.purchase_units.length > 1 || can_add_unit) ? (
                                                    <Select value={l.purchase_unit_id} onValueChange={(v) => pickUnit(n, v)}>
                                                        <SelectTrigger
                                                            aria-label={`Line ${n + 1} purchase unit`}
                                                            aria-invalid={err("purchase_unit_id") ? true : undefined}
                                                            className="h-8 gap-1 border-transparent bg-transparent px-0 shadow-none"
                                                        >
                                                            <SelectValue placeholder="Unit" />
                                                        </SelectTrigger>
                                                        <SelectContent>
                                                            {ingredient.purchase_units.map((u) => (
                                                                <SelectItem key={u.id} value={String(u.id)}>
                                                                    {u.name} · {num(u.contains_qty)} {ingredient.unit}
                                                                </SelectItem>
                                                            ))}
                                                            {addUnitItem}
                                                        </SelectContent>
                                                    </Select>
                                                ) : (
                                                    <span>{unit && ingredient ? `${unit.name} · ${num(unit.contains_qty)} ${ingredient.unit}` : "—"}</span>
                                                )}
                                                {err("purchase_unit_id") && <span className="block text-caption text-destructive">{err("purchase_unit_id")}</span>}
                                            </TableCell>
                                            <TableCell className={cell}>
                                                {draft ? (
                                                    <Input
                                                        aria-label={`Line ${n + 1} qty`}
                                                        inputMode="decimal"
                                                        className="h-9 w-16 rounded-sm text-body-strong"
                                                        value={l.qty}
                                                        onChange={(e) => setLine(n, { qty: cleanQty(e.target.value) })}
                                                        error={!!err("qty")}
                                                    />
                                                ) : (
                                                    num(Number(l.qty))
                                                )}
                                                {err("qty") && <span className="block text-caption text-destructive">{err("qty")}</span>}
                                            </TableCell>
                                            <TableCell className={cell}>
                                                {draft ? (
                                                    <FormattedInput
                                                        aria-label={`Line ${n + 1} price per unit`}
                                                        className={cn("h-9 w-[124px] rounded-sm text-body-strong", up && "border-2 border-primary")}
                                                        value={l.price}
                                                        format={formatRupiah}
                                                        onValue={(v) => setLine(n, { price: v.replace(/\D/g, "") })}
                                                        error={!!err("price")}
                                                    />
                                                ) : (
                                                    <Money amount={Number(l.price)} />
                                                )}
                                                {err("price") && <span className="block text-caption text-destructive">{err("price")}</span>}
                                            </TableCell>
                                            <TableCell className={`${cell} text-body-strong`}>
                                                <Money amount={Math.round(Number(l.qty || 0) * Number(l.price || 0))} />
                                            </TableCell>
                                            <TableCell className={`${cell} whitespace-nowrap text-success`}>
                                                {p?.base_qty != null && `+${num(p.base_qty)} ${p.unit}`}
                                            </TableCell>
                                            {draft && (
                                                <TableCell className={`${cell} whitespace-nowrap text-subtle-foreground`}>
                                                    {p?.avg_after != null &&
                                                        (p.avg_before && Math.round(p.avg_before) !== Math.round(p.avg_after)
                                                            ? `${formatRupiah(p.avg_before)} → ${formatRupiah(p.avg_after)} / ${p.unit}`
                                                            : `${formatRupiah(p.avg_after)} / ${p.unit}`)}
                                                </TableCell>
                                            )}
                                            {draft && (
                                                <TableCell className={`${cell} text-right`}>
                                                    <IconButton
                                                        variant="ghost"
                                                        size="sm"
                                                        className="-mr-1 text-muted-foreground"
                                                        aria-label={`Remove line ${n + 1}`}
                                                        icon={<TrashIcon />}
                                                        onClick={() => form.setData("lines", form.data.lines.filter((_, i) => i !== n))}
                                                    />
                                                </TableCell>
                                            )}
                                        </TableRow>
                                    );
                                })}
                            </TableBody>
                        </Table>
                    </div>}
                    <div className="flex flex-wrap items-start gap-6">
                        <div className="flex min-w-60 flex-1 flex-col items-start gap-2.5">
                            {draft && (
                                <Button variant="outline" size="sm" onClick={() => form.setData("lines", [...form.data.lines, blank])}>
                                    <PlusIcon /> Add line
                                </Button>
                            )}
                            {form.errors.lines && <span className="text-caption text-destructive">{form.errors.lines}</span>}
                            <p className="text-caption text-muted-foreground">
                                Post receipt adds stock in the base unit, updates the weighted average cost and writes a Goods receipt line to Stock History.
                                Posted receipts are not edited; fix mistakes with a correction receipt.
                            </p>
                        </div>
                        <div className="flex w-full flex-col gap-2 rounded-lg bg-secondary p-4 md:w-80">
                            <div className="flex items-center justify-between text-body text-subtle-foreground">
                                <span>Subtotal</span>
                                <Money amount={draft ? total : receipt.total + receipt.discount} className="text-foreground" />
                            </div>
                            <div className="flex items-center justify-between text-body text-subtle-foreground">
                                <span>Discount</span>
                                {draft ? (
                                    <FormattedInput
                                        aria-label="Discount"
                                        className="h-6 w-32 rounded-sm border-transparent bg-transparent px-0 text-right text-foreground shadow-none hover:border-border focus:px-2"
                                        value={form.data.discount}
                                        format={formatRupiah}
                                        onValue={(v) => form.setData("discount", v.replace(/\D/g, ""))}
                                        error={!!form.errors.discount}
                                    />
                                ) : (
                                    <Money amount={receipt.discount} className="text-foreground" />
                                )}
                            </div>
                            {form.errors.discount && <span className="text-caption text-destructive">{form.errors.discount}</span>}
                            <div className="flex items-center justify-between text-body-strong text-foreground">
                                <span>Total paid</span>
                                <Money amount={draft ? total - discount : receipt.total} className="text-price" />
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
            {addUnitIngredient && (
                <AddPurchaseUnitDialog
                    ingredient={addUnitIngredient}
                    open={addUnitFor !== null}
                    onOpenChange={(o) => !o && setAddUnitFor(null)}
                    onAdded={(id) => addUnitFor !== null && setLine(addUnitFor, { purchase_unit_id: String(id) })}
                />
            )}
        </>
    );
}
