import { useState } from 'react';
import { missingGroup, OptionGroups } from '@/components/item-sheet';
import type { CartLine, Item } from '@/components/item-sheet';
import { ChevronDownIcon } from '@/components/icons';
import { Money } from '@/components/maple/money';
import { QuantityStepper } from '@/components/maple/quantity-stepper';
import { Button } from '@/components/ui/button';
import { Sheet, SheetContent, SheetDescription, SheetFooter, SheetHeader, SheetTitle, focusSheet } from '@/components/ui/sheet';
import { Textarea } from '@/components/ui/textarea';
import { bundleUnit, optional, required, takesNote } from '@/lib/bundles';
import type { BundleGroup, Picks } from '@/lib/bundles';
import { cn } from '@/lib/utils';

/** Picks of a bundle, shared by the guest menu and the POS: its groups, the required options of the items inside, their extras, one note and the quantity. */
export function BundleSheet({ item, onClose, onAdd }: { item: Item; onClose: () => void; onAdd: (l: CartLine) => void }) {
    const bundle = item.bundle!;
    const [picks, setPicks] = useState<Picks>({ groups: {}, choices: {} });
    const [note, setNote] = useState('');
    const [qty, setQty] = useState(1);
    const [extrasOpen, setExtrasOpen] = useState(false);
    const entries = (g: BundleGroup) => picks.groups[g.id] ?? [];
    const setEntries = (g: BundleGroup, next: Picks['groups'][number]) => setPicks({ ...picks, groups: { ...picks.groups, [g.id]: next } });

    /** What is still to choose, as the button says it. */
    const missing = (() => {
        for (const i of bundle.items) {
            const m = missingGroup(required(i), picks.choices[i.id] ?? []);
            if (m) return `Choose ${m.name} for ${i.name}`;
        }
        for (const g of bundle.groups) {
            const left = g.pick - entries(g).length;
            if (left > 0) return `Pick ${left} more · ${g.name}`;
            for (const e of entries(g)) {
                const o = g.options.find((x) => x.id === e.option_id)!;
                const m = missingGroup(required(o), e.choice_ids);
                if (m) return `Choose ${m.name} for ${o.name}`;
            }
        }
        return null;
    })();
    const allowNotes = takesNote(bundle, picks);
    /** The fixed items and the picks so far that take extras, each with its own choices: a fixed item's choices hold its required and optional ones together. */
    const extras = [
        ...bundle.items.map((i) => ({ key: `i${i.id}`, name: `${i.qty}x ${i.name}`, units: i.qty, groups: optional(i), value: picks.choices[i.id] ?? [], set: (ids: number[]) => setPicks({ ...picks, choices: { ...picks.choices, [i.id]: ids } }) })),
        ...bundle.groups.flatMap((g) => entries(g).map((e, n) => {
            const o = g.options.find((x) => x.id === e.option_id)!;
            const mine = entries(g);
            return { key: `g${g.id}-${n}`, name: `${o.name}${g.pick > 1 ? ` · pick ${n + 1}` : ''}`, units: 1, groups: optional(o), value: e.choice_ids, set: (ids: number[]) => setEntries(g, mine.map((x, j) => (j === n ? { ...x, choice_ids: ids } : x))) };
        })),
    ].filter((p) => p.groups.length > 0);
    const added = extras.reduce((n, p) => n + p.value.filter((id) => p.groups.some((g) => g.choices.some((c) => c.id === id))).length, 0);

    return (
        <Sheet open onOpenChange={(o) => !o && onClose()}>
            <SheetContent onOpenAutoFocus={focusSheet} side="bottom" className="pos-touch mx-auto max-h-[90dvh] max-w-md overflow-y-auto rounded-t-2xl">
                <SheetHeader>
                    <SheetTitle>{bundle.name}</SheetTitle>
                    <SheetDescription><Money amount={bundle.price} /></SheetDescription>
                </SheetHeader>
                <div className="flex flex-col gap-4 px-4">
                    {bundle.items.length > 0 && (
                        <section aria-label="Included" className="flex flex-col gap-2 rounded-xl bg-secondary p-3">
                            {bundle.items.map((i) => (
                                <div key={i.id} className="flex flex-col gap-2">
                                    <p className="text-body"><b className="text-body-strong text-link">{i.qty}x</b> {i.name}</p>
                                    <OptionGroups groups={required(i)} value={picks.choices[i.id] ?? []} onChange={(ids) => setPicks({ ...picks, choices: { ...picks.choices, [i.id]: ids } })} units={i.qty} />
                                </div>
                            ))}
                        </section>
                    )}
                    {bundle.groups.map((g) => {
                        const mine = entries(g);
                        const left = g.pick - mine.length;
                        return (
                            <fieldset key={g.id} className="flex flex-col gap-2">
                                <legend className="mb-1 w-full text-body-strong">
                                    {g.name} <span className="text-body-sm font-normal text-muted-foreground">pick {g.pick} · <span role="status" className={cn(left > 0 && 'text-link')}>{left > 0 ? `${left} left` : 'done'}</span></span>
                                </legend>
                                {g.options.map((o) => {
                                    const count = mine.filter((e) => e.option_id === o.id).length;
                                    const label = <span>{o.name}{o.sold_out && ' · sold out'}{o.upcharge > 0 && <span className="text-body-sm text-muted-foreground"> +<Money amount={o.upcharge} /></span>}</span>;
                                    const box = cn('flex min-h-11 items-center justify-between gap-3 rounded-xl border px-3 py-2 text-left text-body', count > 0 ? 'border-primary bg-primary-soft' : 'bg-card', o.sold_out && 'opacity-40');
                                    // One pick swaps on a tap; several count, so the same option can be taken twice.
                                    return g.pick === 1 ? (
                                        <button key={o.id} type="button" disabled={o.sold_out} aria-pressed={count > 0} className={box} onClick={() => setEntries(g, count > 0 ? [] : [{ option_id: o.id, choice_ids: [] }])}>{label}</button>
                                    ) : (
                                        <div key={o.id} className={box}>
                                            {label}
                                            <QuantityStepper size="md" value={count} min={0} max={count + left} itemLabel={o.name} disabled={o.sold_out} className="max-xl:h-11 max-xl:[&_button]:size-10"
                                                onChange={(n) => setEntries(g, n > count ? [...mine, { option_id: o.id, choice_ids: [] }] : mine.filter((_, i) => i !== mine.findLastIndex((e) => e.option_id === o.id)))} />
                                        </div>
                                    );
                                })}
                                {mine.map((e, i) => {
                                    const o = g.options.find((x) => x.id === e.option_id)!;
                                    if (required(o).length === 0) return null;
                                    return (
                                        <div key={i} className="flex flex-col gap-2 rounded-xl bg-secondary p-3">
                                            <p className="text-body">{o.name}{g.pick > 1 && <span className="text-muted-foreground"> · pick {i + 1}</span>}</p>
                                            <OptionGroups groups={required(o)} value={e.choice_ids} onChange={(ids) => setEntries(g, mine.map((x, j) => (j === i ? { ...x, choice_ids: ids } : x)))} />
                                        </div>
                                    );
                                })}
                            </fieldset>
                        );
                    })}
                    {extras.length > 0 && (
                        <section aria-label="Extras" className="flex flex-col gap-2">
                            <button type="button" aria-expanded={extrasOpen} onClick={() => setExtrasOpen(!extrasOpen)} className="flex min-h-11 items-center justify-between gap-3 rounded-xl border bg-card px-3 py-2 text-left text-body-strong">
                                <span>Add extras{added > 0 && <span className="font-normal text-muted-foreground"> · {added} added</span>}</span> <ChevronDownIcon className={cn('size-4 shrink-0', extrasOpen && 'rotate-180')} />
                            </button>
                            {extrasOpen && extras.map((p) => (
                                <div key={p.key} className="flex flex-col gap-2 rounded-xl bg-secondary p-3">
                                    <p className="text-body">{p.name}</p>
                                    <OptionGroups groups={p.groups} value={p.value} onChange={p.set} units={p.units} />
                                </div>
                            ))}
                        </section>
                    )}
                    {allowNotes && <Textarea label="Note (optional)" maxLength={140} value={note} onChange={(e) => setNote(e.target.value)} />}
                    <div className="flex items-center justify-between">
                        <span className="text-body-strong">Quantity</span>
                        <QuantityStepper size="md" value={qty} min={1} max={20} itemLabel={bundle.name} className="max-xl:h-11 max-xl:[&_button]:size-10" onChange={setQty} />
                    </div>
                </div>
                <SheetFooter>
                    {missing && <p className="flex justify-between text-body-sm text-muted-foreground">Total <Money amount={bundleUnit(bundle, picks) * qty} /></p>}
                    <Button size="lg" disabled={!!missing} onClick={() => onAdd({ item: { ...item, allow_notes: allowNotes }, choiceIds: [], note, qty, picks })}>
                        {missing ?? <>Add · <Money amount={bundleUnit(bundle, picks) * qty} /></>}
                    </Button>
                </SheetFooter>
            </SheetContent>
        </Sheet>
    );
}
