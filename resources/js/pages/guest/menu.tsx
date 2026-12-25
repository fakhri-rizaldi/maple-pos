import { Head, router, usePage } from '@inertiajs/react';
import { BagIcon } from '@/components/icons';
import { useEffect, useRef, useState } from 'react';
import { BannerCarousel } from '@/components/banner/banner-view';
import type { BannerOptions, SlideView } from '@/components/banner/banner-view';
import { MyOrders } from '@/components/guest/my-orders';
import type { MyOrder } from '@/components/guest/my-orders';
import { BundleSheet } from '@/components/bundle-sheet';
import { ItemSheet, addLine, flipUnits, promoOff, unit } from '@/components/item-sheet';
import type { CartLine, Category, Item } from '@/components/item-sheet';
import { PartList } from '@/components/maple/bundle-lines';
import { EmptyState } from '@/components/maple/empty-state';
import { MenuPhoto } from '@/components/maple/menu-photo';
import { Money } from '@/components/maple/money';
import { QuantityStepper } from '@/components/maple/quantity-stepper';
import { SearchBar } from '@/components/maple/search-bar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Switch } from '@/components/ui/switch';
import { TakeawayCount } from '@/components/takeaway-count';
import type { TakeawayAsk } from '@/components/takeaway-count';
import { Sheet, SheetContent, SheetDescription, SheetFooter, SheetHeader, SheetTitle, focusSheet } from '@/components/ui/sheet';
import { bundleCategory, noPicks, orderErrors, orderPayload, partLines } from '@/lib/bundles';
import type { Bundle } from '@/lib/bundles';
import { promoFor } from '@/lib/money';
import { cn, uuid } from '@/lib/utils';

const PHONE = /^(\+62|08)\d{7,13}$/;
/** For search: case and accents do not matter. */
const plain = (s: string) => s.normalize('NFD').replace(/\p{Diacritic}/gu, '').toLowerCase();

export default function Menu({ categories: items, bundles, closed, my_orders, prices_include_tax, banner, seated, joining }: { prices_include_tax?: boolean; joining: { name: string } | null; seated: { name: string; phone_masked: string | null } | null; banner: BannerOptions & { slides: SlideView[] }; categories: Category[]; bundles: Bundle[]; closed: string | null; my_orders: MyOrder[] }) {
    const token = usePage().url.split('/')[2];
    const categories = [...bundleCategory(bundles), ...items];
    const [tab, setCat] = useState<number | null>(null);
    // Search filters the items already on the phone, across all categories; picking a category ends it.
    const [query, setQuery] = useState('');
    const [term, setTerm] = useState('');
    useEffect(() => {
        const wait = setTimeout(() => setTerm(query.trim()), 200);
        return () => clearTimeout(wait);
    }, [query]);
    const cat = !term && categories.some((c) => c.id === tab) ? tab : null; // Bundles comes and goes with its hours
    const pickCat = (id: number | null) => {
        setQuery('');
        setTerm('');
        setCat(id);
    };
    const [picked, setPicked] = useState<Item | null>(null);
    const [cart, setCart] = useState<CartLine[]>([]);
    const [cartOpen, setCartOpen] = useState(false);
    const [ask, setAsk] = useState<TakeawayAsk | null>(null);
    // This device's last order, so ordering again does not ask again (a seated guest's bill name wins).
    const last = (() => { try { return JSON.parse(localStorage.getItem('maple_guest') ?? '{}') as { name?: string; phone?: string }; } catch { return {}; } })();
    const [name, setName] = useState(last.name ?? '');
    const [phone, setPhone] = useState(last.phone ?? '');
    const [sending, setSending] = useState(false);
    const [errors, setErrors] = useState<string[]>([]);
    const key = useRef<string | null>(null); // one key per cart content: a retry reuses it, a changed cart gets a new one

    const change = (next: CartLine[]) => {
        key.current = null;
        setCart(next);
    };
    const count = cart.reduce((n, l) => n + l.qty, 0);
    const total = cart.reduce((n, l) => n + unit(l) * l.qty - promoOff(l), 0);
    const phoneBad = phone !== '' && !PHONE.test(phone);
    const canSend = !sending && cart.length > 0 && (!!seated || (name.trim() !== '' && !phoneBad));

    const send = () => {
        key.current ??= uuid();
        if (!seated) localStorage.setItem('maple_guest', JSON.stringify({ name: name.trim(), phone }));
        setSending(true);
        setErrors([]);
        router.post(
            `/t/${token}/orders`,
            {
                idempotency_key: key.current,
                guest_name: seated ? seated.name : name.trim(),
                guest_phone: seated ? null : phone || null,
                ...orderPayload(cart),
            },
            {
                onError: (e) => setErrors(orderErrors(e, cart)),
                onFinish: () => setSending(false),
            },
        );
    };

    const PickSheet = picked?.bundle ? BundleSheet : ItemSheet;
    const shown = term
        ? categories.map((c) => ({ ...c, items: c.items.filter((i) => plain(`${i.name} ${i.description ?? ''}`).includes(plain(term))) })).filter((c) => c.items.length > 0)
        : categories.filter((c) => cat === null || c.id === cat);
    return (
        <>
            <Head title="Menu" />
            <div className="flex flex-col gap-4 px-4 pb-28">
                {closed && (
                    <p role="status" className="rounded-xl bg-warning-soft p-3 text-body-strong text-warning">
                        {closed} You can look at the menu, but ordering is paused.
                    </p>
                )}
                {banner.slides.length > 0 && <BannerCarousel slides={banner.slides} options={banner} compact onGo={pickCat} />}
                {/* User request (25 Dec): QR menu search */}
                <div data-fidelity-hide>
                    {/* Enter or the phone's search key: the results are already shown, so close the keyboard. */}
                    <SearchBar value={query} onValueChange={setQuery} onSubmit={() => (document.activeElement as HTMLElement | null)?.blur()} placeholder="Search the menu" className="[&_button]:-mr-2.5 [&_button]:size-10" />
                </div>
                <div className="flex gap-2 overflow-x-auto pb-1" role="tablist" aria-label="Categories">
                    {[{ id: null, name: 'All' }, ...categories].map((c) => (
                        <button key={c.id ?? 'all'} role="tab" aria-selected={cat === c.id} onClick={() => pickCat(c.id)}
                            className={cn('shrink-0 rounded-xl px-4 py-2 text-body-strong transition-colors', cat === c.id ? 'bg-primary text-primary-foreground' : 'bg-card shadow-e1')}>
                            {c.name}
                        </button>
                    ))}
                </div>

                {term && shown.length === 0 && <div role="status"><EmptyState kind="no-results" title={`No menu matches “${term}”`} /></div>}
                {shown.map((c) => (
                    <section key={c.id} className="flex flex-col gap-3">
                        <h2 className="text-h4">{c.name}</h2>
                        <div className="grid grid-cols-2 gap-3">
                            {c.items.map((i) => {
                                const promo = promoFor(i.promos, i.price, 1);
                                return (
                                // The whole card adds, like the Add button (whose click bubbles here once).
                                <div key={i.id} onClick={() => !i.sold_out && !closed && setPicked(i)}
                                    className={cn('flex flex-col overflow-hidden rounded-xl bg-card shadow-e1', i.sold_out ? 'opacity-50 grayscale' : !closed && 'cursor-pointer transition-[translate,scale,box-shadow] duration-150 hover:-translate-y-0.5 hover:shadow-e2 active:scale-[0.98] motion-reduce:transition-none motion-reduce:hover:translate-y-0 motion-reduce:active:scale-100')}>
                                    <MenuPhoto src={i.photo_url} category={c.name} iconSize={44} className="aspect-[4/3] w-full" />
                                    {promo && <Badge tone="info" className="mx-3 mt-2 max-w-[calc(100%-1.5rem)] self-start"><span className="truncate">{promo.promo.name}</span></Badge>}
                                    <div className="flex flex-1 flex-col gap-1 p-3">
                                        <p className="text-body-strong">{i.name}</p>
                                        {i.description && <p className="line-clamp-2 text-body-sm text-muted-foreground">{i.description}</p>}
                                        <div className="mt-auto flex items-center justify-between gap-2 pt-2">
                                            {promo ? (
                                                <span className="flex flex-col leading-tight">
                                                    <s className="text-caption text-muted-foreground"><Money amount={i.price} /></s>
                                                    <Money amount={i.price - promo.amount} className="text-body-strong" />
                                                </span>
                                            ) : <Money amount={i.price} className="text-body-strong" />}
                                            <Button size="sm" disabled={i.sold_out || !!closed} aria-label={i.sold_out ? `${i.name} is sold out` : `Add ${i.name}`}>
                                                {i.sold_out ? 'Sold out' : 'Add'}
                                            </Button>
                                        </div>
                                    </div>
                                </div>
                                );
                            })}
                        </div>
                    </section>
                ))}

                <MyOrders orders={my_orders} pricesIncludeTax={prices_include_tax} />
            </div>

            <div data-test="cart-bar" className="fixed inset-x-0 bottom-0 z-40 mx-auto flex max-w-md gap-2 border-t bg-background p-3">
                <Button size="lg" className="flex-1" disabled={cart.length === 0 || !!closed} onClick={() => setCartOpen(true)}>
                    <BagIcon /> {count > 0 ? <>Cart · {count} · <Money amount={total} /></> : 'Cart is empty'}
                </Button>
            </div>

            {picked && <PickSheet key={picked.id} item={picked} onClose={() => setPicked(null)} onAdd={(l) => { change(addLine(cart, l)); setPicked(null); }} />}

            <Sheet open={cartOpen} onOpenChange={setCartOpen}>
                <SheetContent onOpenAutoFocus={focusSheet} side="bottom" className="mx-auto max-h-[90dvh] max-w-md overflow-y-auto rounded-t-2xl">
                    <SheetHeader>
                        <SheetTitle>Your order</SheetTitle>
                        <SheetDescription>The cashier confirms it before the kitchen starts.</SheetDescription>
                    </SheetHeader>
                    <div className="flex flex-col gap-3 px-4">
                        {cart.map((l, i) => {
                            const off = promoOff(l);
                            return (
                            <div key={i} className="flex items-start justify-between gap-3">
                                <div className="min-w-0 text-body">
                                    <p className="text-body-strong">{l.item.name}</p>
                                    {l.item.bundle && <PartList lines={partLines(l.item, l.picks ?? noPicks, l.qty)} />}
                                    <p className="text-body-sm text-muted-foreground">
                                        {l.item.option_groups.flatMap((g) => g.choices).filter((c) => l.choiceIds.includes(c.id)).map((c) => c.name).join(', ')}
                                    </p>
                                    {l.note && <p className="text-body-sm text-muted-foreground">Note: {l.note}</p>}
                                    <Money amount={unit(l) * l.qty - off} />
                                    {off > 0 && <s className="ml-2 text-body-sm text-muted-foreground"><Money amount={unit(l) * l.qty} /></s>}
                                    {/* No service charge on a takeaway line; the server prices it again. */}
                                    <span className="mt-1 block"><Switch size="sm" label="Takeaway" aria-label={`Takeaway ${l.item.name}`} checked={l.takeaway ?? false} onCheckedChange={(v) => (l.qty > 1 ? setAsk({ name: l.item.name, qty: l.qty, takeaway: v, apply: (n) => change(flipUnits(cart, i, n, v)) }) : change(flipUnits(cart, i, 1, v)))} /></span>
                                </div>
                                <QuantityStepper value={l.qty} min={0} max={20} itemLabel={l.item.name}
                                    onChange={(q) => change(q === 0 ? cart.filter((_, j) => j !== i) : cart.map((x, j) => (j === i ? { ...x, qty: q } : x)))} />
                            </div>
                        );
                        })}
                        <div className="flex justify-between border-t pt-3 text-body-strong">
                            <span>Subtotal</span>
                            <Money amount={total} />
                        </div>
                        {joining && <p className="text-body-sm text-muted-foreground">Adds to the open bill of {joining.name}</p>}
                        <Input size="lg" label="Your name" value={seated ? seated.name : name} disabled={!!seated} maxLength={40} autoComplete="name" onChange={(e) => setName(e.target.value)} />
                        {(!seated || seated.phone_masked) && <Input size="lg" label="Phone (optional)" type="tel" inputMode="tel" value={seated ? seated.phone_masked! : phone} disabled={!!seated} autoComplete="tel" placeholder="08… or +62…"
                            error={phoneBad ? 'Use 08… or +62…, 9 to 15 digits' : undefined} onChange={(e) => setPhone(e.target.value.replace(/\s/g, ''))} />}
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
            <TakeawayCount ask={ask} onClose={() => setAsk(null)} />

        </>
    );
}
