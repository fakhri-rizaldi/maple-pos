import { useForm } from "@inertiajs/react";
import { useState } from "react";
import { ParameterSelect } from "@/components/maple/parameter-select";
import { PosDialog } from "@/components/pos/pos-panel";
import { Button } from "@/components/ui/button";
import { Field } from "@/components/ui/field";
import { Input } from "@/components/ui/input";
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/components/ui/select";

export type WasteForm = {
    ingredients: { id: number; name: string; base_unit_id: number; stock_qty: number }[];
    units: { id: number; symbol: string; type: string; factor: number }[];
    reasons: string[];
};

/** Spoiled or dropped stock; the quantity is typed in any unit of the ingredient's type and the server converts it. One key per open dialog, so a double submit logs once. */
export function WasteDialog({ ingredients, units, reasons, onClose }: WasteForm & { onClose: () => void }) {
    const [key] = useState(() => crypto.randomUUID());
    const form = useForm({ idempotency_key: key, ingredient_id: "", qty: "", unit_id: "", reason: "", note: "" });
    const err = form.errors as Record<string, string>;
    const ingredient = ingredients.find((i) => String(i.id) === form.data.ingredient_id);
    const type = units.find((u) => u.id === ingredient?.base_unit_id)?.type;

    return (
        <PosDialog onOpenChange={(o) => !o && onClose()} title="Log waste" subtitle="Takes the quantity out of stock at the average cost" width={480}>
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
        </PosDialog>
    );
}
