import { useState } from 'react';
import { Money } from '@/components/maple/money';
import { QuantityStepper } from '@/components/maple/quantity-stepper';
import { Button } from '@/components/ui/button';
import { Sheet, SheetContent, SheetDescription, SheetFooter, SheetHeader, SheetTitle, focusSheet } from '@/components/ui/sheet';
import { Textarea } from '@/components/ui/textarea';
import { bundleUnit, noPicks } from '@/lib/bundles';
import type { Bundle, Picks } from '@/lib/bundles';
import { promoFor } from '@/lib/money';
import type { Promo } from '@/lib/money';
import { cn } from '@/lib/utils';

export type Choice = { id: number; name: string; price_delta: number; disabled: boolean };
export type Group = { id: number; name: string; min_select: number; max_select: number; choices: Choice[] };
export type Item = { id: number; name: string; description: string | null; price: number; photo_url: string | null; /** Category name, for the icon when there is no photo. */ category?: string; allow_notes: boolean; sold_out: boolean; /** Active promos on this item (none on bundles). */ promos?: Promo[]; /** Average and count from 3 ratings up (POS only). */ rating?: { avg: number; count: number } | null; option_groups: Group[]; /** Set on the entries of the Bundles category. */ bundle?: Bundle };
export type Category = { id: number; name: string; photo_url?: string | null; items: Item[] };
export type CartLine = { item: Item; choiceIds: number[]; note: string; qty: number; /** Of a bundle. */ picks?: Picks; takeaway?: boolean };

/** Unit price with chosen option deltas; the server recomputes it, this is only for display. */
/** Adds a line to the cart; an identical one (same item, options in any order, trimmed note, takeaway flag) just gains its qty. Bundles never merge. */
export const addLine = (cart: CartLine[], l: CartLine): CartLine[] => {
    const same = (x: CartLine) => !l.item.bundle && x.item.id === l.item.id && !!x.takeaway === !!l.takeaway && x.note.trim() === l.note.trim()
        && [...x.choiceIds].sort().join() === [...l.choiceIds].sort().join();
    return cart.some(same) ? cart.map((x, i) => (i === cart.findIndex(same) ? { ...x, qty: x.qty + l.qty } : x)) : [...cart, l];
};
/** Moves `n` units of line `i` to takeaway (or back); they join an identical line if there is one, else sit right below their old line. */
export const flipUnits = (cart: CartLine[], i: number, n: number, takeaway: boolean): CartLine[] => {
    const l = cart[i];
    const whole = n >= l.qty;
    const moved = { ...l, qty: Math.min(n, l.qty), takeaway };
    const rest = whole ? cart.filter((_, j) => j !== i) : cart.map((x, j) => (j === i ? { ...x, qty: x.qty - n } : x));
    const merged = addLine(rest, moved);
    const at = whole ? i : i + 1;
    return merged.length === rest.length ? merged : [...rest.slice(0, at), moved, ...rest.slice(at)];
};
export const unit = (l: CartLine) => l.item.bundle ? bundleUnit(l.item.bundle, l.picks ?? noPicks) : Math.max(0, l.item.price + l.item.option_groups.flatMap((g) => g.choices).filter((c) => l.choiceIds.includes(c.id)).reduce((n, c) => n + c.price_delta, 0));

/** Rupiah the active promo takes off a cart line (0 for bundles); the server prices again. */
export const promoOff = (l: CartLine) => (l.item.bundle ? 0 : promoFor(l.item.promos, unit(l), l.qty)?.amount ?? 0);

/** The first group that still needs a choice. */
export const missingGroup = (groups: Group[], ids: number[]) => groups.find((g) => g.min_select > ids.filter((id) => g.choices.some((c) => c.id === id)).length);

/** Choices of an item's option groups, shared by the item and the bundle sheet. */
export function OptionGroups({ groups, value, onChange, units = 1 }: { groups: Group[]; value: number[]; onChange: (ids: number[]) => void; /** Units a choice applies to (a fixed bundle item of qty 2), so the label shows what it really adds. */ units?: number }) {
    const toggle = (g: Group, c: Choice) => {
        const ids = g.choices.map((x) => x.id);
        if (value.includes(c.id)) return onChange(value.filter((x) => x !== c.id));
        // A single-choice group swaps; a multi group stops at its max.
        if (g.max_select === 1) return onChange([...value.filter((x) => !ids.includes(x)), c.id]);
        if (value.filter((x) => ids.includes(x)).length < g.max_select) onChange([...value, c.id]);
    };

    return groups.map((g) => {
        const picked = value.filter((x) => g.choices.some((c) => c.id === x)).length;
        const full = g.max_select > 1 && picked >= g.max_select;
        return (
        <fieldset key={g.id} className="flex flex-col gap-2">
            <legend className="mb-1 text-body-strong">{g.name} <span className="text-body-sm font-normal text-muted-foreground">{g.min_select > 0 ? 'Required' : 'Optional'}{g.max_select > 1 ? ` · ${picked} of ${g.max_select} selected` : ''}</span></legend>
            {g.choices.map((c) => (
                <button key={c.id} type="button" disabled={c.disabled || (full && !value.includes(c.id))} aria-pressed={value.includes(c.id)} onClick={() => toggle(g, c)}
                    className={cn('flex items-center justify-between rounded-xl border px-3 py-2 text-left text-body disabled:opacity-40', value.includes(c.id) ? 'border-primary bg-primary-soft' : 'bg-card')}>
                    <span>{c.name}{c.disabled && ' · unavailable'}</span>
                    {c.price_delta !== 0 && <span className="text-body-sm text-muted-foreground">{c.price_delta > 0 ? '+' : '-'}<Money amount={Math.abs(c.price_delta) * units} /></span>}
                </button>
            ))}
        </fieldset>
        );
    });
}

/** Option, note and quantity picker shared by the guest menu and the POS. */
export function ItemSheet({ item, onClose, onAdd }: { item: Item; onClose: () => void; onAdd: (l: CartLine) => void }) {
    const [choiceIds, setChoiceIds] = useState<number[]>([]);
    const [note, setNote] = useState('');
    const [qty, setQty] = useState(1);
    const missing = missingGroup(item.option_groups, choiceIds);
    const line = { item, choiceIds, note, qty };

    return (
        <Sheet open onOpenChange={(o) => !o && onClose()}>
            <SheetContent onOpenAutoFocus={focusSheet} side="bottom" className="pos-touch mx-auto max-h-[90dvh] max-w-md overflow-y-auto rounded-t-2xl">
                <SheetHeader>
                    <SheetTitle>{item.name}</SheetTitle>
                    <SheetDescription>{item.description ?? <Money amount={item.price} />}</SheetDescription>
                </SheetHeader>
                <div className="flex flex-col gap-4 px-4">
                    <OptionGroups groups={item.option_groups} value={choiceIds} onChange={setChoiceIds} />
                    {item.allow_notes && <Textarea label="Note (optional)" maxLength={140} value={note} onChange={(e) => setNote(e.target.value)} />}
                    <div className="flex items-center justify-between">
                        <span className="text-body-strong">Quantity</span>
                        <QuantityStepper size="md" value={qty} min={1} max={20} itemLabel={item.name} className="max-xl:h-11 max-xl:[&_button]:size-10" onChange={setQty} />
                    </div>
                </div>
                <SheetFooter>
                    <Button size="lg" disabled={!!missing} onClick={() => onAdd(line)}>
                        {missing ? `Choose ${missing.name}` : <>Add · <Money amount={unit(line) * qty - promoOff(line)} /></>}
                    </Button>
                </SheetFooter>
            </SheetContent>
        </Sheet>
    );
}
