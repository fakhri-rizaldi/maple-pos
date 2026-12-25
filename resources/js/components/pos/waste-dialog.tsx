import { useForm } from "@inertiajs/react";
import { useState } from "react";
import { XIcon } from "@/components/icons";
import { QuantityStepper } from "@/components/maple/quantity-stepper";
import { IconButton } from "@/components/maple/icon-button";
import { ParameterSelect } from "@/components/maple/parameter-select";
import { PosDialog } from "@/components/pos/pos-panel";
import { Button } from "@/components/ui/button";
import { Combobox } from "@/components/ui/combobox";
import { Field } from "@/components/ui/field";
import { Input } from "@/components/ui/input";
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/components/ui/select";
import { SegmentedToggle } from "@/components/ui/segmented-toggle";

export type WasteForm = {
    ingredients: { id: number; name: string; base_unit_id: number; shared: boolean }[];
    units: { id: number; symbol: string; type: string; factor: number }[];
    reasons: string[];
    dishes: { id: number; name: string; lines: { ingredient_id: number; base_qty: number }[] }[];
};

/** Spoiled or dropped stock; the quantity is typed in any unit of the ingredient's type and the server converts it. One key per open dialog, so a double submit logs once. */
export function WasteDialog({ ingredients, units, reasons, dishes, onClose }: WasteForm & { onClose: () => void }) {
    const [mode, setMode] = useState<"ingredient" | "dish">("ingredient");
    const [key] = useState(() => crypto.randomUUID());
    const form = useForm({ idempotency_key: key, ingredient_id: "", qty: "", unit_id: "", reason: "", note: "" });
    const err = form.errors as Record<string, string>;
    const ingredient = ingredients.find((i) => String(i.id) === form.data.ingredient_id);
    const type = units.find((u) => u.id === ingredient?.base_unit_id)?.type;

    return (
        <PosDialog onOpenChange={(o) => !o && onClose()} title="Log waste" subtitle="Takes the quantity out of stock at the average cost" width={480}>
            <SegmentedToggle aria-label="Waste mode" value={mode} onValueChange={setMode} options={[{ value: "ingredient", label: "Ingredient" }, { value: "dish", label: "Dish" }]} className="w-full max-md:h-10" />
            {mode === "dish" ? (
                <DishForm {...{ ingredients, units, reasons, dishes, onClose, idempotencyKey: key }} />
            ) : (
            <form
                className="flex flex-col gap-5"
                onSubmit={(e) => {
                    e.preventDefault();
                    form.post("/stock-waste", { preserveScroll: true, onSuccess: onClose });
                }}
            >
                <Field id="waste-ingredient" label="Ingredient" error={err.ingredient_id}>
                    <Select
                        value={form.data.ingredient_id}
                        onValueChange={(v) => form.setData((d) => ({ ...d, ingredient_id: v, unit_id: String(ingredients.find((i) => String(i.id) === v)?.base_unit_id ?? "") }))}
                    >
                        <SelectTrigger id="waste-ingredient">
                            <SelectValue placeholder="Select…" />
                        </SelectTrigger>
                        <SelectContent>
                            {ingredients.map((i) => (
                                <SelectItem key={i.id} value={String(i.id)}>
                                    {i.name}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                </Field>
                <div className="flex items-start gap-3">
                    <div className="min-w-0 flex-1">
                        <Input label="Quantity" type="number" inputMode="decimal" min="0" step="any" value={form.data.qty} onChange={(e) => form.setData("qty", e.target.value)} error={err.qty} />
                    </div>
                    <div className="w-[96px]">
                        <Field id="waste-unit" label="Unit" error={err.unit_id}>
                            <Select value={form.data.unit_id} onValueChange={(v) => form.setData("unit_id", v)} disabled={!ingredient}>
                                <SelectTrigger id="waste-unit">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    {units
                                        .filter((u) => u.type === type)
                                        .map((u) => (
                                            <SelectItem key={u.id} value={String(u.id)}>
                                                {u.symbol}
                                            </SelectItem>
                                        ))}
                                </SelectContent>
                            </Select>
                        </Field>
                    </div>
                </div>
                <ParameterSelect id="waste-reason" label="Reason" value={form.data.reason} options={reasons} onChange={(v) => form.setData("reason", v)} error={err.reason} />
                <Input label="Note (optional)" value={form.data.note} onChange={(e) => form.setData("note", e.target.value)} error={err.note} />
                <div className="flex items-center justify-end gap-2.5">
                    <Button type="button" variant="secondary" onClick={onClose}>
                        Cancel
                    </Button>
                    <Button type="submit" loading={form.processing}>
                        Log waste
                    </Button>
                </div>
            </form>
            )}
        </PosDialog>
    );
}

type Row = { ingredient_id: string; qty: string };

/** A wasted dish: the recipe rows prefill (per portion x portions, base units) and stay editable; one submit logs them all. */
function DishForm({ ingredients, units, reasons, dishes, onClose, idempotencyKey }: WasteForm & { onClose: () => void; idempotencyKey: string }) {
    const form = useForm<{ idempotency_key: string; menu_item_id: string; portions: number; lines: Row[]; reason: string; note: string }>({ idempotency_key: idempotencyKey, menu_item_id: "", portions: 1, lines: [], reason: "", note: "" });
    const err = form.errors as Record<string, string>;
    const dish = dishes.find((d) => String(d.id) === form.data.menu_item_id);
    const scaled = (base: number, portions: number) => String(Math.round(base * portions * 1000) / 1000);
    const symbol = (id: string) => units.find((u) => u.id === ingredients.find((i) => String(i.id) === id)?.base_unit_id)?.symbol ?? "";
    const setRow = (n: number, patch: Partial<Row>) => form.setData("lines", form.data.lines.map((r, i) => (i === n ? { ...r, ...patch } : r)));
    const pickDish = (v: string) => {
        const d = dishes.find((x) => String(x.id) === v)!;
        form.setData((f) => ({ ...f, menu_item_id: v, lines: d.lines.map((l) => ({ ingredient_id: String(l.ingredient_id), qty: scaled(l.base_qty, f.portions) })) }));
    };
    // Rows still at the old prefill follow the new portion count; rows the user edited keep their quantity.
    const setPortions = (portions: number) =>
        form.setData((f) => ({
            ...f,
            portions,
            lines: f.lines.map((r) => {
                const base = dish?.lines.find((l) => String(l.ingredient_id) === r.ingredient_id)?.base_qty;
                return base !== undefined && r.qty === scaled(base, f.portions) ? { ...r, qty: scaled(base, portions) } : r;
            }),
        }));

    return (
        <form
            className="flex flex-col gap-5"
            onSubmit={(e) => {
                e.preventDefault();
                form.post("/stock-waste/dish", { preserveScroll: true, onSuccess: onClose });
            }}
        >
            <Field id="waste-dish" label="Menu item" error={err.menu_item_id}>
                <Combobox contained id="waste-dish" placeholder="Select…" searchPlaceholder="Search menu" emptyText="No menu item found" value={form.data.menu_item_id} onValueChange={pickDish} options={dishes.map((d) => ({ value: String(d.id), label: d.name }))} />
            </Field>
            <Field id="waste-portions" label="Portions" error={err.portions}>
                <QuantityStepper value={form.data.portions} onChange={setPortions} min={1} max={99} size="md" itemLabel="portion" className="w-fit" />
            </Field>
            <div className="flex flex-col gap-2">
                <span className="text-body-sm font-medium">Ingredients</span>
                {form.data.lines.map((r, n) => (
                    <div key={n} className="flex flex-wrap items-start gap-2">
                        <div className="w-full min-w-0 sm:w-auto sm:flex-1">
                            <Combobox contained aria-label={`Row ${n + 1} ingredient`} aria-invalid={err[`lines.${n}.ingredient_id`] ? true : undefined} placeholder="Pick ingredient" searchPlaceholder="Search ingredients" emptyText="No ingredient found" value={r.ingredient_id} onValueChange={(v) => setRow(n, { ingredient_id: v })} options={ingredients.filter((i) => !i.shared || String(i.id) === r.ingredient_id || dish?.lines.some((l) => l.ingredient_id === i.id)).map((i) => ({ value: String(i.id), label: i.name }))} />
                            {(err[`lines.${n}.ingredient_id`]) && <span className="text-caption text-destructive">{err[`lines.${n}.ingredient_id`]}</span>}
                        </div>
                        <div className="min-w-0 flex-1 sm:w-28 sm:flex-none">
                            <Input aria-label={`Row ${n + 1} quantity`} type="number" inputMode="decimal" min="0" step="any" value={r.qty} onChange={(e) => setRow(n, { qty: e.target.value })} error={err[`lines.${n}.qty`]} />
                        </div>
                        <span className="flex h-[38px] w-8 items-center text-body text-muted-foreground max-md:h-10">{symbol(r.ingredient_id)}</span>
                        <IconButton aria-label={`Remove row ${n + 1}`} variant="ghost" size="md" icon={<XIcon />} onClick={() => form.setData("lines", form.data.lines.filter((_, i) => i !== n))} />
                    </div>
                ))}
                {err.lines && <span className="text-caption text-destructive">{err.lines}</span>}
                <Button type="button" variant="outline" className="self-start" onClick={() => form.setData("lines", [...form.data.lines, { ingredient_id: "", qty: "" }])}>
                    + Add ingredient
                </Button>
            </div>
            <ParameterSelect id="waste-reason" label="Reason" value={form.data.reason} options={reasons} onChange={(v) => form.setData("reason", v)} error={err.reason} />
            <Input label="Note (optional)" value={form.data.note} onChange={(e) => form.setData("note", e.target.value)} error={err.note} />
            <div className="flex items-center justify-end gap-2.5">
                <Button type="button" variant="secondary" onClick={onClose}>
                    Cancel
                </Button>
                <Button type="submit" loading={form.processing} disabled={!dish}>
                    Log waste
                </Button>
            </div>
        </form>
    );
}
