import { useState } from 'react';
import { Money } from '@/components/maple/money';
import { QuantityStepper } from '@/components/maple/quantity-stepper';
import { Button } from '@/components/ui/button';
import { Sheet, SheetContent, SheetDescription, SheetFooter, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Textarea } from '@/components/ui/textarea';
import { cn } from '@/lib/utils';

export type Choice = { id: number; name: string; price_delta: number; disabled: boolean };
export type Group = { id: number; name: string; min_select: number; max_select: number; choices: Choice[] };
export type Item = { id: number; name: string; description: string | null; price: number; photo_url: string | null; /** Category name, for the icon when there is no photo. */ category?: string; allow_notes: boolean; sold_out: boolean; option_groups: Group[] };
export type Category = { id: number; name: string; photo_url?: string | null; items: Item[] };
export type CartLine = { item: Item; choiceIds: number[]; note: string; qty: number };

/** Unit price with chosen option deltas; the server recomputes it, this is only for display. */
export const unit = (l: CartLine) => Math.max(0, l.item.price + l.item.option_groups.flatMap((g) => g.choices).filter((c) => l.choiceIds.includes(c.id)).reduce((n, c) => n + c.price_delta, 0));

/** Option, note and quantity picker shared by the guest menu and the POS. */
export function ItemSheet({ item, onClose, onAdd }: { item: Item; onClose: () => void; onAdd: (l: CartLine) => void }) {
    const [choiceIds, setChoiceIds] = useState<number[]>([]);
    const [note, setNote] = useState('');
    const [qty, setQty] = useState(1);
    const toggle = (g: Group, c: Choice) =>
        setChoiceIds((cur) => {
            const ids = g.choices.map((x) => x.id);
            if (cur.includes(c.id)) return cur.filter((x) => x !== c.id);
            const mine = cur.filter((x) => ids.includes(x));
            // A single-choice group swaps; a multi group stops at its max.
            if (g.max_select === 1) return [...cur.filter((x) => !ids.includes(x)), c.id];
            return mine.length >= g.max_select ? cur : [...cur, c.id];
        });
    const missing = item.option_groups.find((g) => g.min_select > choiceIds.filter((id) => g.choices.some((c) => c.id === id)).length);
    const line = { item, choiceIds, note, qty };

    return (
        <Sheet open onOpenChange={(o) => !o && onClose()}>
            <SheetContent side="bottom" className="mx-auto max-h-[90dvh] max-w-md overflow-y-auto rounded-t-2xl">
                <SheetHeader>
                    <SheetTitle>{item.name}</SheetTitle>
                    <SheetDescription>{item.description ?? <Money amount={item.price} />}</SheetDescription>
                </SheetHeader>
                <div className="flex flex-col gap-4 px-4">
                    {item.option_groups.map((g) => (
                        <fieldset key={g.id} className="flex flex-col gap-2">
                            <legend className="mb-1 text-body-strong">{g.name} <span className="text-body-sm font-normal text-muted-foreground">{g.min_select > 0 ? 'Required' : 'Optional'}{g.max_select > 1 ? ` · up to ${g.max_select}` : ''}</span></legend>
                            {g.choices.map((c) => (
                                <button key={c.id} type="button" disabled={c.disabled} aria-pressed={choiceIds.includes(c.id)} onClick={() => toggle(g, c)}
                                    className={cn('flex items-center justify-between rounded-xl border px-3 py-2 text-left text-body disabled:opacity-40', choiceIds.includes(c.id) ? 'border-primary bg-primary-soft' : 'bg-card')}>
                                    <span>{c.name}{c.disabled && ' · unavailable'}</span>
                                    {c.price_delta !== 0 && <span className="text-body-sm text-muted-foreground">{c.price_delta > 0 ? '+' : '-'}<Money amount={Math.abs(c.price_delta)} /></span>}
                                </button>
                            ))}
                        </fieldset>
                    ))}
                    {item.allow_notes && <Textarea label="Note (optional)" maxLength={140} value={note} onChange={(e) => setNote(e.target.value)} />}
                    <div className="flex items-center justify-between">
                        <span className="text-body-strong">Quantity</span>
                        <QuantityStepper size="md" value={qty} min={1} max={20} itemLabel={item.name} onChange={setQty} />
                    </div>
                </div>
                <SheetFooter>
                    <Button size="lg" disabled={!!missing} onClick={() => onAdd(line)}>
                        {missing ? `Choose ${missing.name}` : <>Add · <Money amount={unit(line) * qty} /></>}
                    </Button>
                </SheetFooter>
            </SheetContent>
        </Sheet>
    );
}
