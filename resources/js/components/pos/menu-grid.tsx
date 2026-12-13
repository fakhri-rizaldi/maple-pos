import { PlusIcon, UtensilsIcon } from '@/components/icons';
import { useState } from 'react';
import type { ReactNode } from 'react';
import type { Category, Item } from '@/components/item-sheet';
import { EmptyState } from '@/components/maple/empty-state';
import { Money } from '@/components/maple/money';
import { SearchBar } from '@/components/maple/search-bar';
import { Button } from '@/components/ui/button';
import { cn } from '@/lib/utils';

/** Category tiles, search and product cards; Add hands the item up (the page opens the option sheet when it has groups). */
export function MenuGrid({ categories, onAdd, toolbar }: { categories: Category[]; onAdd: (item: Item) => void; toolbar: ReactNode }) {
    const [cat, setCat] = useState<number | null>(null);
    const [query, setQuery] = useState('');
    const q = query.trim().toLowerCase();
    const items = categories.filter((c) => cat === null || c.id === cat).flatMap((c) => c.items).filter((i) => !q || i.name.toLowerCase().includes(q));

    return (
        <div className="flex min-w-0 flex-1 flex-col gap-4">
            <div className="flex flex-wrap items-center gap-2">
                <SearchBar value={query} onValueChange={setQuery} placeholder="Search menu..." shortcut="⌘ K" className="min-w-48 flex-1" />
                {toolbar}
            </div>

            <div className="flex gap-2 overflow-x-auto pb-1" role="tablist" aria-label="Categories">
                {[{ id: null, name: 'All items' }, ...categories].map((c) => (
                    <button key={c.id ?? 'all'} role="tab" aria-selected={cat === c.id} onClick={() => setCat(c.id)}
                        className={cn('flex size-24 shrink-0 flex-col items-center justify-center gap-1 rounded-xl text-body-sm font-semibold transition-colors',
                            cat === c.id ? 'bg-primary text-primary-foreground shadow-glow' : 'bg-card shadow-e1 hover:bg-accent')}>
                        <UtensilsIcon className="size-6" aria-hidden />
                        {c.name}
                    </button>
                ))}
            </div>

            <div className="flex items-baseline justify-between">
                <h2 className="text-h4">{cat === null ? 'All menu' : categories.find((c) => c.id === cat)?.name}</h2>
                <span className="text-body-sm text-muted-foreground">{items.length} items</span>
            </div>

            {items.length === 0 ? (
                <EmptyState kind="no-results" title="No menu items match" description="Try another name or category." />
            ) : (
                <div className="grid grid-cols-2 gap-3 lg:grid-cols-3 2xl:grid-cols-4">
                    {items.map((i) => (
                        <div key={i.id} className={cn('flex flex-col overflow-hidden rounded-xl bg-card shadow-e1', i.sold_out && 'opacity-50 grayscale')}>
                            {i.photo_url ? <img src={i.photo_url} alt="" className="aspect-[4/3] w-full object-cover" /> : <div className="aspect-[4/3] w-full bg-secondary" />}
                            <div className="flex flex-1 flex-col gap-1 p-3">
                                <p className="text-body-strong">{i.name}</p>
                                {i.description && <p className="line-clamp-1 text-body-sm text-muted-foreground">{i.description}</p>}
                                <div className="mt-auto flex items-center justify-between gap-2 pt-2">
                                    <Money amount={i.price} className="text-body-strong" />
                                    <Button size="sm" disabled={i.sold_out} onClick={() => onAdd(i)} aria-label={i.sold_out ? `${i.name} is sold out` : `Add ${i.name}`}>
                                        {i.sold_out ? 'Sold out' : <>Add <PlusIcon /></>}
                                    </Button>
                                </div>
                            </div>
                        </div>
                    ))}
                </div>
            )}
        </div>
    );
}
