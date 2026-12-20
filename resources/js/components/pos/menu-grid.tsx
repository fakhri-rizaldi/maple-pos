import { HeartIcon, PlusIcon, SoupIcon, StarIcon } from '@/components/icons';
import { useState } from 'react';
import type { ReactNode } from 'react';
import type { Category, Item } from '@/components/item-sheet';
import { EmptyState } from '@/components/maple/empty-state';
import { CategoryIcon, MenuPhoto } from '@/components/maple/menu-photo';
import { Money } from '@/components/maple/money';
import { SearchBar } from '@/components/maple/search-bar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { promoFor } from '@/lib/money';
import { cn } from '@/lib/utils';

/** Category tiles, search and product cards; Add hands the item up (the page opens the option sheet when it has groups). */
export function MenuGrid({ categories: menu, favourites, onFavourite, onAdd, toolbar, initialCategory = null, inCart = {} }: { categories: Category[]; favourites: number[]; onFavourite: (item: Item, on: boolean) => void; onAdd: (item: Item) => void; toolbar: ReactNode; initialCategory?: number | null; /** Quantity in the new cart by item id (bundles have negative ids). */ inCart?: Record<number, number> }) {
    // The signed-in user's hearts as the first tile (id -1, only while there is one); kept out of All Items so nothing shows twice.
    const hearted = menu.flatMap((c) => c.items).filter((i) => !i.bundle && favourites.includes(i.id));
    const categories = hearted.length ? [{ id: -1, name: 'Favourites', items: hearted }, ...menu] : menu;
    const [tab, setCat] = useState<number | null>(initialCategory);
    const cat = categories.some((c) => c.id === tab) ? tab : null; // Bundles comes and goes with its hours
    const [query, setQuery] = useState('');
    const [taps, setTaps] = useState(0); // keys the card, so a second quick tap restarts the pulse
    const [pulse, setPulse] = useState<number | null>(null); // the card just tapped, until its 150 ms pulse ends
    const q = query.trim().toLowerCase();
    const items = (cat === null ? menu : categories.filter((c) => c.id === cat)).flatMap((c) => c.items).filter((i) => !q || i.name.toLowerCase().includes(q));

    return (
        <div className="flex min-w-0 flex-1 flex-col gap-4">
            <div className="flex flex-wrap items-center gap-3">
                <SearchBar value={query} onValueChange={setQuery} placeholder="Search menu..." shortcut="⌘ K" className="min-w-48 flex-1" />
                {toolbar}
            </div>

            <div className="flex gap-3 overflow-x-auto [scrollbar-width:none]" role="tablist" aria-label="Categories">
                {[{ id: null, name: 'All Items', photo_url: null as string | null | undefined }, ...categories].map((c) => (
                    <button key={c.id ?? 'all'} role="tab" aria-selected={cat === c.id} onClick={() => setCat(c.id)}
                        className={cn('flex h-[105px] w-[95px] shrink-0 flex-col items-center justify-end gap-1.5 rounded-lg pb-3 text-[13px] font-medium outline-none transition-colors focus-visible:ring-3 focus-visible:ring-ring/30',
                            cat === c.id ? 'bg-primary text-primary-foreground shadow-glow' : 'border border-border bg-secondary text-foreground hover:border-maple-200 hover:bg-accent')}>
                        {c.photo_url ? <img src={c.photo_url} alt="" className="h-[62px] w-[72px] object-contain" /> : c.id === -1 ? <HeartIcon size={40} filled className={cn(cat === c.id ? 'text-primary-foreground' : 'text-link')} /> : c.id === null ? <SoupIcon size={44} className={cn('stroke-[1.6]', cat === c.id ? 'text-primary-foreground' : 'text-link')} />
                            : <CategoryIcon name={c.name} size={40} className={cn('mb-0.5 stroke-[1.5]', cat === c.id ? 'text-primary-foreground' : 'text-link')} />}
                        {c.name}
                    </button>
                ))}
            </div>

            <div className="flex items-center justify-between">
                <h2 className="text-h3">{cat === null ? 'All menu' : categories.find((c) => c.id === cat)?.name}</h2>
                <span className="text-body text-muted-foreground">{items.length} {items.length === 1 ? 'item' : 'items'}</span>
            </div>

            {items.length === 0 ? (
                <EmptyState kind="no-results" title="No menu items match" description="Try another name or category." />
            ) : (
                <div className="flex flex-wrap gap-3 lg:gap-5">
                    {items.map((i) => {
                        const promo = promoFor(i.promos, i.price, 1);
                        return (
                        <div key={pulse === i.id ? `${i.id}-${taps}` : i.id} onClick={() => { if (!i.sold_out) { setPulse(i.id); setTaps((n) => n + 1); onAdd(i); } }} onAnimationEnd={(e) => { e.target === e.currentTarget && setPulse(null); }}
                            className={cn(pulse === i.id && 'motion-safe:animate-[card-pulse_150ms_ease-out]', 'relative flex h-[234px] max-xl:h-[246px] w-[156px] flex-col lg:w-[182px] overflow-hidden rounded-lg bg-card shadow-e1', !i.sold_out && 'cursor-pointer transition-[translate,scale,box-shadow] duration-150 hover:-translate-y-0.5 hover:shadow-e2 active:scale-[0.98] motion-reduce:transition-none motion-reduce:hover:translate-y-0 motion-reduce:active:scale-100')}>
                            <MenuPhoto src={i.photo_url} category={i.category} iconSize={44} className={cn('h-32 w-full', i.sold_out && 'opacity-50')} />
                            {promo && <Badge tone="info" className="absolute top-2.5 left-2 max-w-[calc(100%-3.5rem)] max-xl:top-1.5"><span className="truncate">{promo.promo.name}</span></Badge>}
                            {inCart[i.id] > 0 && <Badge tone="info" data-fidelity-hide className="absolute top-[6.25rem] left-2">{inCart[i.id]}×<span className="sr-only"> in order</span></Badge>}
                            {!i.bundle && (
                                <button type="button" aria-pressed={favourites.includes(i.id)} aria-label={`Favourite ${i.name}`} onClick={(e) => { e.stopPropagation(); onFavourite(i, !favourites.includes(i.id)); }}
                                    className="absolute top-2.5 right-[9px] grid size-6 place-items-center rounded-full outline-none max-xl:top-0.5 max-xl:right-px max-xl:size-10 focus-visible:ring-3 focus-visible:ring-ring/30">
                                    <span className="grid size-6 place-items-center rounded-full bg-card"><HeartIcon size={14} filled={favourites.includes(i.id)} className={favourites.includes(i.id) ? 'text-crimson-600' : 'text-foreground'} /></span>
                                </button>
                            )}
                            <div className="flex flex-1 flex-col gap-0.5 px-2.5 pt-2 pb-1.5">
                                <p className="truncate text-body-strong">{i.name}</p>
                                <p className="truncate text-caption text-muted-foreground">{i.description}</p>
                                {i.rating && !promo && ( // the promo's struck price needs that line
                                    <p className="flex items-center gap-1 pt-1.5 text-caption text-subtle-foreground" aria-label={`Rated ${i.rating.avg.toFixed(1)} from ${i.rating.count} ratings`}>
                                        <StarIcon size={12} filled className="text-warning-400" /> {i.rating.avg.toFixed(1)} ({i.rating.count})
                                    </p>
                                )}
                                {/* Pinned to the bottom, so a missing description or rating never moves the price. */}
                                <div className="mt-auto flex items-center justify-between">
                                    {promo ? (
                                        <span className="flex flex-col leading-tight">
                                            <s className="text-caption text-muted-foreground max-lg:hidden"><Money amount={i.price} /></s>
                                            <Money amount={i.price - promo.amount} className="text-price" />
                                        </span>
                                    ) : <Money amount={i.price} className="text-price" />}
                                    {i.sold_out ? (
                                        <Badge aria-label={`${i.name} is sold out`}>Sold out</Badge>
                                    ) : (
                                        <Button size="sm" aria-label={`Add ${i.name}`}>
                                            {/* The compact card keeps the price on one line: + only (the name stays in aria-label). */}
                                            <span className="max-lg:hidden">Add</span> <PlusIcon />
                                        </Button>
                                    )}
                                </div>
                            </div>
                        </div>
                        );
                    })}
                </div>
            )}
        </div>
    );
}
