import { Head, router, usePage } from '@inertiajs/react';
import { ShoppingBag } from 'lucide-react';
import { useRef, useState } from 'react';
import { BillSheet } from '@/components/guest/bill-sheet';
import { Money } from '@/components/maple/money';
import { QuantityStepper } from '@/components/maple/quantity-stepper';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Sheet, SheetContent, SheetDescription, SheetFooter, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Textarea } from '@/components/ui/textarea';
import { cn } from '@/lib/utils';

type Choice = { id: number; name: string; price_delta: number; disabled: boolean };
type Group = { id: number; name: string; min_select: number; max_select: number; choices: Choice[] };
type Item = { id: number; name: string; description: string | null; price: number; photo_url: string | null; allow_notes: boolean; sold_out: boolean; option_groups: Group[] };
type Category = { id: number; name: string; items: Item[] };
type CartLine = { item: Item; choiceIds: number[]; note: string; qty: number };

const uuid = () =>
    crypto.randomUUID?.() ??
    '10000000-1000-4000-8000-100000000000'.replace(/[018]/g, (c) => (Number(c) ^ (crypto.getRandomValues(new Uint8Array(1))[0] & (15 >> (Number(c) / 4)))).toString(16));

const unit = (l: CartLine) => Math.max(0, l.item.price + l.item.option_groups.flatMap((g) => g.choices).filter((c) => l.choiceIds.includes(c.id)).reduce((n, c) => n + c.price_delta, 0));
const PHONE = /^(\+62|08)\d{7,13}$/;

export default function Menu({ categories }: { categories: Category[] }) {
    const token = usePage().url.split('/')[2];
    const [cat, setCat] = useState<number | null>(null);
    const [picked, setPicked] = useState<Item | null>(null);
    const [cart, setCart] = useState<CartLine[]>([]);
    const [cartOpen, setCartOpen] = useState(false);
    const [billOpen, setBillOpen] = useState(false);
    const [name, setName] = useState('');
    const [phone, setPhone] = useState('');
    const [sending, setSending] = useState(false);
    const [errors, setErrors] = useState<string[]>([]);
    const key = useRef<string | null>(null); // one key per cart content: a retry reuses it, a changed cart gets a new one

    const change = (next: CartLine[]) => {
        key.current = null;
        setCart(next);
    };
    const count = cart.reduce((n, l) => n + l.qty, 0);
    const total = cart.reduce((n, l) => n + unit(l) * l.qty, 0);
    const phoneBad = phone !== '' && !PHONE.test(phone);
    const canSend = !sending && cart.length > 0 && name.trim() !== '' && !phoneBad;

    const send = () => {
        key.current ??= uuid();
        setSending(true);
        setErrors([]);
        router.post(
            `/t/${token}/orders`,
            {
                idempotency_key: key.current,
                guest_name: name.trim(),
                guest_phone: phone || null,
                lines: cart.map((l) => ({ menu_item_id: l.item.id, qty: l.qty, choice_ids: l.choiceIds, note: l.item.allow_notes && l.note.trim() ? l.note.trim() : null })),
            },
            {
                onError: (e) => setErrors(Object.values(e)),
                onFinish: () => setSending(false),
            },
        );
    };

    const shown = categories.filter((c) => cat === null || c.id === cat);
    return (
        <>
            <Head title="Menu" />
            <div className="flex flex-col gap-4 px-4 pb-28">
                <div className="flex gap-2 overflow-x-auto pb-1" role="tablist" aria-label="Categories">
                    {[{ id: null, name: 'All' }, ...categories].map((c) => (
                        <button key={c.id ?? 'all'} role="tab" aria-selected={cat === c.id} onClick={() => setCat(c.id)}
                            className={cn('shrink-0 rounded-xl px-4 py-2 text-body-strong transition-colors', cat === c.id ? 'bg-primary text-primary-foreground' : 'bg-card shadow-e1')}>
                            {c.name}
                        </button>
                    ))}
                </div>

                {shown.map((c) => (
                    <section key={c.id} className="flex flex-col gap-3">
                        <h2 className="text-h4">{c.name}</h2>
                        <div className="grid grid-cols-2 gap-3">
                            {c.items.map((i) => (
                                <div key={i.id} className={cn('flex flex-col overflow-hidden rounded-xl bg-card shadow-e1', i.sold_out && 'opacity-50 grayscale')}>
                                    {i.photo_url ? <img src={i.photo_url} alt="" className="aspect-[4/3] w-full object-cover" /> : <div className="aspect-[4/3] w-full bg-secondary" />}
                                    <div className="flex flex-1 flex-col gap-1 p-3">
                                        <p className="text-body-strong">{i.name}</p>
                                        {i.description && <p className="line-clamp-2 text-body-sm text-muted-foreground">{i.description}</p>}
                                        <div className="mt-auto flex items-center justify-between gap-2 pt-2">
                                            <Money amount={i.price} className="text-body-strong" />
                                            <Button size="sm" disabled={i.sold_out} onClick={() => setPicked(i)} aria-label={i.sold_out ? `${i.name} is sold out` : `Add ${i.name}`}>
                                                {i.sold_out ? 'Sold out' : 'Add'}
                                            </Button>
                                        </div>
                                    </div>
                                </div>
                            ))}
                        </div>
                    </section>
                ))}
            </div>

            <div className="fixed inset-x-0 bottom-0 z-40 mx-auto flex max-w-md gap-2 border-t bg-background p-3">
                <Button variant="outline" size="lg" onClick={() => setBillOpen(true)}>My table's bill</Button>
                <Button size="lg" className="flex-1" disabled={cart.length === 0} onClick={() => setCartOpen(true)}>
                    <ShoppingBag /> {count > 0 ? <>Cart · {count} · <Money amount={total} /></> : 'Cart is empty'}
                </Button>
            </div>

            {picked && <ItemSheet key={picked.id} item={picked} onClose={() => setPicked(null)} onAdd={(l) => { change([...cart, l]); setPicked(null); }} />}

            <Sheet open={cartOpen} onOpenChange={setCartOpen}>
                <SheetContent side="bottom" className="mx-auto max-h-[90dvh] max-w-md overflow-y-auto rounded-t-2xl">
                    <SheetHeader>
                        <SheetTitle>Your order</SheetTitle>
                        <SheetDescription>The cashier confirms it before the kitchen starts.</SheetDescription>
                    </SheetHeader>
                    <div className="flex flex-col gap-3 px-4">
                        {cart.map((l, i) => (
                            <div key={i} className="flex items-start justify-between gap-3">
                                <div className="min-w-0 text-body">
                                    <p className="text-body-strong">{l.item.name}</p>
                                    <p className="text-body-sm text-muted-foreground">
                                        {l.item.option_groups.flatMap((g) => g.choices).filter((c) => l.choiceIds.includes(c.id)).map((c) => c.name).join(', ')}
                                    </p>
                                    {l.note && <p className="text-body-sm text-muted-foreground">Note: {l.note}</p>}
                                    <Money amount={unit(l) * l.qty} />
                                </div>
                                <QuantityStepper value={l.qty} min={0} max={20} itemLabel={l.item.name}
                                    onChange={(q) => change(q === 0 ? cart.filter((_, j) => j !== i) : cart.map((x, j) => (j === i ? { ...x, qty: q } : x)))} />
                            </div>
                        ))}
                        <div className="flex justify-between border-t pt-3 text-body-strong">
                            <span>Subtotal</span>
                            <Money amount={total} />
                        </div>
                        <Input label="Your name" value={name} maxLength={40} autoComplete="name" onChange={(e) => setName(e.target.value)} />
                        <Input label="Phone (optional)" type="tel" inputMode="tel" value={phone} autoComplete="tel" placeholder="08… or +62…"
                            error={phoneBad ? 'Use 08… or +62…, 9 to 15 digits' : undefined} onChange={(e) => setPhone(e.target.value.replace(/\s/g, ''))} />
                        {errors.length > 0 && (
                            <div role="alert" className="rounded-lg bg-destructive/10 p-3 text-body text-destructive">
                                {errors.map((e) => <p key={e}>{e}</p>)}
                            </div>
                        )}
                    </div>
                    <SheetFooter>
                        <Button size="lg" disabled={!canSend} loading={sending} onClick={send}>Send order</Button>
                    </SheetFooter>
                </SheetContent>
            </Sheet>

            <BillSheet token={token} open={billOpen} onOpenChange={setBillOpen} />
        </>
    );
}

function ItemSheet({ item, onClose, onAdd }: { item: Item; onClose: () => void; onAdd: (l: CartLine) => void }) {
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
