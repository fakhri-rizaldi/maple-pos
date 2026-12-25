import type { CartLine, Category, Group, Item } from '@/components/item-sheet';

type Part = { menu_item_id: number; name: string; price: number; allow_notes: boolean; option_groups: Group[] };
type BundleOption = Part & { id: number; upcharge: number; sold_out: boolean };
export type BundleGroup = { id: number; name: string; pick: number; options: BundleOption[] };
export type Bundle = {
    id: number;
    name: string;
    price: number;
    photo_url: string | null;
    /** ISO weekdays, 1 = Monday. */
    days: number[];
    starts_at: string | null;
    ends_at: string | null;
    starts_on: string | null;
    ends_on: string | null;
    show_pos: boolean;
    show_qr: boolean;
    is_active: boolean;
    sold_out: boolean;
    /** Only in the Menu List. */
    referenced?: boolean;
    items: (Part & { id: number; qty: number })[];
    groups: BundleGroup[];
};
export type Pick = { option_id: number; choice_ids: number[] };
/** What the order request calls `picks`: one entry per pick of a group, and the option choices of each fixed item. */
export type Picks = { groups: Record<number, Pick[]>; choices: Record<number, number[]> };

/** Required options are asked inside a bundle straight away; the optional ones (extras) wait under "Add extras". */
export const required = (p: Part) => p.option_groups.filter((g) => g.min_select > 0);
export const optional = (p: Part) => p.option_groups.filter((g) => g.min_select === 0);

/** "1 Margherita Pizza · 1 French Fries · pick 2 drinks" */
export const contents = (b: { items: { qty: number | string; name: string }[]; groups: { name: string; pick: number }[] }) =>
    [...b.items.map((i) => `${i.qty} ${i.name}`), ...b.groups.map((g) => `pick ${g.pick} ${g.name.toLowerCase()}`)].join(' · ');

/** The "Bundles" category in front of the menu, or nothing when no bundle can be sold now. Item ids are negative so they never meet a menu item's id. */
export const bundleCategory = (bundles: Bundle[]): Category[] =>
    bundles.some((b) => !b.sold_out)
        ? [{ id: 0, name: 'Bundles', items: bundles.map((b) => ({ id: -b.id, name: b.name, description: contents(b), price: b.price, photo_url: b.photo_url, category: 'Bundles', allow_notes: b.items.some((i) => i.allow_notes), sold_out: b.sold_out, option_groups: [], bundle: b })) }]
        : [];

/** Nothing to choose, not even an extra: the bundle can go straight into the cart. */
export const isPlain = (b: Bundle) => b.groups.length === 0 && b.items.every((i) => i.option_groups.length === 0);

export const noPicks: Picks = { groups: {}, choices: {} };

/** Every part of one bundle as chosen: the fixed items, then the picks in group order. */
function parts(b: Bundle, picks: Picks) {
    const part = (p: Part, qty: number, ids: number[] = [], upcharge = 0) => {
        const chosen = p.option_groups.flatMap((g) => g.choices).filter((c) => ids.includes(c.id));
        return { name: p.name, qty, options: chosen.map((c) => c.name), extra: upcharge + chosen.reduce((n, c) => n + c.price_delta, 0), allow_notes: p.allow_notes };
    };
    return [
        ...b.items.map((i) => part(i, i.qty, picks.choices[i.id])),
        ...b.groups.flatMap((g) => (picks.groups[g.id] ?? []).map((e) => { const o = g.options.find((x) => x.id === e.option_id)!; return part(o, 1, e.choice_ids, o.upcharge); })),
    ];
}

/** Price of one bundle with these picks: its price, the upcharges and the deltas of every chosen option, extras included. The server recomputes it, this is only for display. */
export const bundleUnit = (b: Bundle, picks: Picks) => Math.max(0, b.price + parts(b, picks).reduce((n, p) => n + p.extra * p.qty, 0));
export const takesNote = (b: Bundle, picks: Picks) => parts(b, picks).some((p) => p.allow_notes);
/** "2x Iced Orange · Less ice" under a bundle in the cart; the same item twice is one row. */
export function partLines(item: Item, picks: Picks, qty: number) {
    const counts = new Map<string, number>();
    for (const p of parts(item.bundle!, picks)) {
        const text = [p.name, p.options.join(', ')].filter(Boolean).join(' · ');
        counts.set(text, (counts.get(text) ?? 0) + p.qty * qty);
    }
    return [...counts].map(([text, n]) => `${n}x ${text}`);
}

/** The picks with every fixed item in them, chosen or not: the server compares the ids to see that the bundle was not changed since. */
const sentPicks = ({ item, picks = noPicks }: CartLine): Picks => ({ ...picks, choices: Object.fromEntries(item.bundle!.items.map((i) => [i.id, picks.choices[i.id] ?? []])) });

/** The order request's `lines` and `bundles` for a cart. */
export function orderPayload(cart: CartLine[]) {
    const note = (l: CartLine) => (l.item.allow_notes && l.note.trim() ? l.note.trim() : null);
    return {
        lines: cart.filter((l) => !l.item.bundle).map((l) => ({ menu_item_id: l.item.id, qty: l.qty, choice_ids: l.choiceIds, note: note(l), takeaway: l.takeaway ?? false })),
        bundles: cart.filter((l) => l.item.bundle).map((l) => ({ bundle_id: l.item.bundle!.id, qty: l.qty, picks: sentPicks(l), note: note(l), takeaway: l.takeaway ?? false })),
    };
}

/** Error texts of a refused order. A bundle that changed or left the menu after it went into the cart says what to do about it. */
export function orderErrors(errors: Record<string, string>, cart: CartLine[]) {
    const bundles = cart.filter((l) => l.item.bundle);
    return Object.entries(errors).map(([key, text]) => {
        if (!/^bundles(\.|$)/.test(key)) return text;
        const name = bundles[Number(key.split('.')[1])]?.item.name;
        return `${/bundles\.\d/.test(text) ? `${name ?? 'This bundle'} is not available right now` : text.replace(/\.$/, '')}. Remove ${name ?? 'the bundle'} from the order, then add it again if it is still on the menu.`;
    });
}

export type BundleTag = { bundle_group?: string | null; bundle_name?: string | null; /** Units in one bundle. */ bundle_units?: number | null };
/** One row to show: an ordinary line, a bundle (`bundle`, its total once) or an item under it (`child`, no amount). `lines` holds the order lines behind the row. */
export type LineRow<T> = { key: string; name: string; qty: number; amount: number | null; bundle: boolean; child: boolean; lines: T[]; line?: T; /** Of a bundle: "1x Margherita Pizza, 2x French Fries". */ contents?: string };

const count = (lines: { qty: number }[]) => lines.reduce((n, l) => n + l.qty, 0);

/**
 * Order lines as rows, the lines of one bundle gathered under its name. The total is that of the lines given, so part of a split bundle shows what that
 * part costs. A split cuts a line in two, hence the count from bundle_units. The same item twice is one row, unless one was paid and the other not.
 */
export function lineRows<T extends BundleTag & { name: string; qty: number; options?: unknown; note?: string | null; paid?: boolean }>(lines: T[], amount: (l: T) => number): LineRow<T>[] {
    return lines.flatMap((l, i): LineRow<T>[] => {
        if (!l.bundle_group) return [{ key: `${i}`, name: l.name, qty: l.qty, amount: amount(l), bundle: false, child: false, lines: [l], line: l }];
        const group = lines.filter((x) => x.bundle_group === l.bundle_group);
        if (group[0] !== l) return []; // already under its bundle
        const same: Record<string, T[]> = {};
        group.forEach((x) => (same[JSON.stringify([x.name, x.options, x.note, x.paid])] ??= []).push(x));
        const children = Object.values(same).map((xs, j) => ({ key: `${l.bundle_group}-${j}`, name: xs[0].name, qty: count(xs), amount: null, bundle: false, child: true, lines: xs, line: xs[0] }));
        return [
            { key: l.bundle_group, name: l.bundle_name ?? 'Bundle', qty: Math.ceil(count(group) / (l.bundle_units ?? group.length)), amount: group.reduce((n, x) => n + amount(x), 0), bundle: true, child: false, lines: group, contents: children.map((c) => `${c.qty}x ${c.name}`).join(', ') },
            ...children,
        ];
    });
}
