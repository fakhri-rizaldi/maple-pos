import { PlusIcon, SoupIcon } from '@/components/icons';
import { useState } from 'react';
import type { ReactNode } from 'react';
import type { Category, Item } from '@/components/item-sheet';
import { EmptyState } from '@/components/maple/empty-state';
import { CategoryIcon, MenuPhoto } from '@/components/maple/menu-photo';
import { Money } from '@/components/maple/money';
import { SearchBar } from '@/components/maple/search-bar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { cn } from '@/lib/utils';

/** Category tiles, search and product cards; Add hands the item up (the page opens the option sheet when it has groups). */
export function MenuGrid({ categories, onAdd, toolbar, initialCategory = null }: { categories: Category[]; onAdd: (item: Item) => void; toolbar: ReactNode; initialCategory?: number | null }) {
    const [tab, setCat] = useState<number | null>(initialCategory);
    const cat = categories.some((c) => c.id === tab) ? tab : null; // Bundles comes and goes with its hours
    const [query, setQuery] = useState('');
    const q = query.trim().toLowerCase();
    const items = categories.filter((c) => cat === null || c.id === cat).flatMap((c) => c.items).filter((i) => !q || i.name.toLowerCase().includes(q));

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
                        {c.photo_url ? <img src={c.photo_url} alt="" className="h-[62px] w-[72px] object-contain" /> : c.id === null ? <SoupIcon size={44} className={cn('stroke-[1.6]', cat === c.id ? 'text-primary-foreground' : 'text-link')} />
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
                <div className="flex flex-wrap gap-5">
                    {items.map((i) => (
                        <div key={i.id} className="flex h-[234px] w-[182px] flex-col overflow-hidden rounded-lg bg-card shadow-e1">
                            <MenuPhoto src={i.photo_url} category={i.category} iconSize={44} className={cn('h-32 w-full', i.sold_out && 'opacity-50')} />
                            <div className="flex flex-1 flex-col gap-0.5 px-2.5 pt-2 pb-1.5">
                                <p className="truncate text-body-strong">{i.name}</p>
                                <p className="truncate text-caption text-muted-foreground">{i.description}</p>
                                {/* Pinned to the bottom, so a missing description (or rating, Phase 4) never moves the price. */}
                                <div className="mt-auto flex items-center justify-between">
                                    <Money amount={i.price} className="text-price" />
                                    {i.sold_out ? (
                                        <Badge aria-label={`${i.name} is sold out`}>Sold out</Badge>
                                    ) : (
                                        <Button size="sm" onClick={() => onAdd(i)} aria-label={`Add ${i.name}`}>
                                            Add <PlusIcon />
                                        </Button>
                                    )}
                                </div>
                            </div>
                        </div>
                    ))}
                </div>
            )}
        </div>
    );
}
