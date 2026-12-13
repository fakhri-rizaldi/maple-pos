import { router } from '@inertiajs/react';
import { BagIcon, EditIcon, TrashIcon, UtensilsIcon } from '@/components/icons';
import { useEffect, useRef, useState } from 'react';
import { unit } from '@/components/item-sheet';
import type { CartLine } from '@/components/item-sheet';
import { Money } from '@/components/maple/money';
import { QuantityStepper } from '@/components/maple/quantity-stepper';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { cn, uuid } from '@/lib/utils';
import type { PosTable } from '@/types/pos';

const PHONE = /^(\+62|08)\d{7,13}$/;

/** Cart, order type and guest details. Prices shown here are a preview: the server prices every line again. */
export function OrderSummary({ cart, onChange, tables, onPay }: { cart: CartLine[]; onChange: (cart: CartLine[]) => void; tables: PosTable[]; onPay: (billId: number) => void }) {
    const [type, setType] = useState<'dine_in' | 'takeaway'>('dine_in');
    const [tableId, setTableId] = useState('');
    const [name, setName] = useState('');
    const [phone, setPhone] = useState('');
    const [noteOpen, setNoteOpen] = useState<number | null>(null);
    const [sending, setSending] = useState(false);
    const [errors, setErrors] = useState<string[]>([]);
    const key = useRef<string | null>(null); // a retry of the same order reuses its key; any change gets a new one

    useEffect(() => {
        key.current = null;
    }, [cart, type, tableId, name, phone]);

    const subtotal = cart.reduce((n, l) => n + unit(l) * l.qty, 0);
    const phoneBad = phone !== '' && !PHONE.test(phone);
    const canSend = !sending && cart.length > 0 && name.trim() !== '' && !phoneBad && (type === 'takeaway' || tableId !== '');
    const setLine = (i: number, patch: Partial<CartLine> | null) => onChange(patch === null ? cart.filter((_, j) => j !== i) : cart.map((l, j) => (j === i ? { ...l, ...patch } : l)));
    const clear = () => {
        onChange([]);
        setName('');
        setPhone('');
        setTableId('');
        setErrors([]);
    };

    /** thenPay: save/send the order, then open the payment for its bill (the server flashes the bill id). */
    const send = (thenPay = false) => {
        key.current ??= uuid();
        setSending(true);
        setErrors([]);
        router.post(
            '/orders',
            {
                idempotency_key: key.current,
                type,
                table_id: type === 'dine_in' ? Number(tableId) : null,
                guest_name: name.trim(),
                guest_phone: type === 'takeaway' && phone ? phone : null,
                lines: cart.map((l) => ({ menu_item_id: l.item.id, qty: l.qty, choice_ids: l.choiceIds, note: l.item.allow_notes && l.note.trim() ? l.note.trim() : null })),
            },
            { preserveScroll: true, onSuccess: (page) => { clear(); if (thenPay) onPay(Number(page.flash.bill_id)); }, onError: (e) => setErrors(Object.values(e)), onFinish: () => setSending(false) },
        );
    };

    return (
        <aside className="flex w-full shrink-0 flex-col gap-4 rounded-xl bg-card p-4 shadow-e1 lg:sticky lg:top-4 lg:max-h-[calc(100dvh-2rem)] lg:w-80 xl:w-96" aria-label="Order summary">
            <div className="flex items-center justify-between">
                <div>
                    <h2 className="text-h4">Order Summary</h2>
                    <p className="text-body-sm text-muted-foreground">{type === 'dine_in' ? 'Dine in at the cashier' : 'Takeaway · pickup number after payment'}</p>
                </div>
                <Button variant="ghost" size="sm" onClick={clear} disabled={cart.length === 0 && !name}>
                    <TrashIcon /> Clear
                </Button>
            </div>

            <div className="grid grid-cols-2 gap-1 rounded-full bg-secondary p-1" role="radiogroup" aria-label="Order type">
                {(['dine_in', 'takeaway'] as const).map((t) => (
                    <button key={t} role="radio" aria-checked={type === t} onClick={() => setType(t)}
                        className={cn('flex items-center justify-center gap-1.5 rounded-full py-1.5 text-body-sm font-semibold', type === t ? 'bg-card shadow-e1' : 'text-muted-foreground')}>
                        {t === 'dine_in' ? <UtensilsIcon className="size-4" /> : <BagIcon className="size-4" />}
                        {t === 'dine_in' ? 'Dine in' : 'Takeaway'}
                    </button>
                ))}
            </div>

            <div className="grid grid-cols-2 gap-3">
                {type === 'dine_in' ? (
                    <>
                        <div className="flex flex-col gap-1.5">
                            <span className="text-label">Table</span>
                            <Select value={tableId} onValueChange={setTableId}>
                                <SelectTrigger aria-label="Table"><SelectValue placeholder="Pick a table" /></SelectTrigger>
                                <SelectContent>
                                    {tables.map((t) => <SelectItem key={t.id} value={String(t.id)}>{t.name} · {t.area}</SelectItem>)}
                                </SelectContent>
                            </Select>
                        </div>
                        <Input label="Guest name" value={name} maxLength={100} onChange={(e) => setName(e.target.value)} />
                    </>
                ) : (
                    <>
                        <Input label="Name for pickup" value={name} maxLength={100} onChange={(e) => setName(e.target.value)} />
                        <Input label="Phone (optional)" type="tel" inputMode="tel" placeholder="08…" value={phone} error={phoneBad ? 'Use 08… or +62…' : undefined}
                            onChange={(e) => setPhone(e.target.value.replace(/\s/g, ''))} />
                    </>
                )}
            </div>

            <div className="-mx-1 flex min-h-24 flex-1 flex-col gap-3 overflow-y-auto px-1">
                {cart.length === 0 && <p className="py-6 text-center text-body-sm text-muted-foreground">Add menu items to start an order.</p>}
                {cart.map((l, i) => (
                    <div key={i} className="flex flex-col gap-1.5">
                        <div className="flex items-start gap-2">
                            {l.item.photo_url ? <img src={l.item.photo_url} alt="" className="size-10 rounded-md object-cover" /> : <div className="size-10 rounded-md bg-secondary" />}
                            <div className="min-w-0 flex-1">
                                <p className="truncate text-body-strong">{l.item.name}</p>
                                <Money amount={unit(l)} className="text-body-sm text-muted-foreground" />
                            </div>
                            <QuantityStepper value={l.qty} min={0} max={99} itemLabel={l.item.name} onChange={(q) => setLine(i, q === 0 ? null : { qty: q })} />
                            <Money amount={unit(l) * l.qty} className="w-20 text-right text-body-strong" />
                        </div>
                        {l.choiceIds.length > 0 && (
                            <p className="pl-12 text-body-sm text-muted-foreground">
                                {l.item.option_groups.flatMap((g) => g.choices).filter((c) => l.choiceIds.includes(c.id)).map((c) => c.name).join(', ')}
                            </p>
                        )}
                        {l.item.allow_notes && (noteOpen === i || l.note ? (
                            <Input className="ml-12" aria-label={`Note for ${l.item.name}`} placeholder="Note for the kitchen" maxLength={200} value={l.note}
                                autoFocus={noteOpen === i} onChange={(e) => setLine(i, { note: e.target.value })} />
                        ) : (
                            <button className="ml-12 flex items-center gap-1 self-start text-body-sm text-link" onClick={() => setNoteOpen(i)}>
                                <EditIcon className="size-3.5" /> Add note
                            </button>
                        ))}
                    </div>
                ))}
            </div>

            {errors.length > 0 && (
                <div role="alert" className="rounded-lg bg-destructive/10 p-3 text-body-sm text-destructive">
                    {errors.map((e) => <p key={e}>{e}</p>)}
                </div>
            )}

            <div className="flex flex-col gap-1 border-t pt-3">
                <div className="flex justify-between text-body-strong">
                    <span>Subtotal</span>
                    <Money amount={subtotal} />
                </div>
                <p className="text-body-sm text-muted-foreground">Tax and total are worked out at payment.</p>
            </div>
            <div className="flex gap-2">
                <Button variant="secondary" size="lg" disabled={!canSend} onClick={() => send(true)}>Pay</Button>
                <Button size="lg" className="flex-1" disabled={!canSend} loading={sending} onClick={() => send()}>
                    {type === 'dine_in' ? 'Send to kitchen' : 'Save order'}
                </Button>
            </div>
        </aside>
    );
}
