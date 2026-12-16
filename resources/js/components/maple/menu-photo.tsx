import { CakeSlice, Coffee, CupSoda, Package, Pizza, Popcorn, Sandwich } from 'lucide-react';
import type { ComponentType } from 'react';
import { UtensilsIcon } from '@/components/icons';
import { cn } from '@/lib/utils';

type Icon = ComponentType<{ size?: number; className?: string }>;

// Categories are free text (Parameters), so the icon follows the words in the name, in English and Indonesian; the first match wins.
const ICONS: [RegExp, Icon][] = [
    [/bundle|\bpaket\b/i, Package],
    [/coffee|kopi|espresso/i, Coffee],
    [/drink|beverage|minum|juice|\bjus\b|\btea\b|\bteh\b|mocktail/i, CupSoda],
    [/dessert|cake|\bkue\b|sweet|manis|ice cream|es krim|pastry|bakery/i, CakeSlice],
    [/snack|cemil|camil|fries|\bside|gorengan|appeti[sz]er|pembuka/i, Popcorn],
    [/pizza/i, Pizza],
    [/burger|sandwich|roti/i, Sandwich],
];

/** The icon of a menu category; cutlery for food and for any name it does not know. */
export function CategoryIcon({ name, size, className }: { name?: string | null; size?: number; className?: string }) {
    const Match = ICONS.find(([words]) => words.test(name ?? ''))?.[1] ?? UtensilsIcon;

    return <Match size={size} className={className} />;
}

/** A menu item's photo, or its category icon on a soft tile when there is none. `className` sizes and rounds both. */
export function MenuPhoto({ src, category, className, iconSize = 20 }: { src?: string | null; category?: string | null; className?: string; iconSize?: number }) {
    return src ? (
        <img src={src} alt="" className={cn('shrink-0 object-cover', className)} />
    ) : (
        <span aria-hidden data-test="no-photo" className={cn('grid shrink-0 place-items-center bg-secondary text-maple-300', className)}>
            <CategoryIcon name={category} size={iconSize} className="stroke-[1.5]" />
        </span>
    );
}
