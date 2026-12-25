export type MenuDiscount = {
    id: number;
    name: string;
    type: 'percent' | 'amount';
    value: number;
    /** ISO weekdays, 1 = Monday. */
    days: number[];
    starts_at: string | null;
    ends_at: string | null;
    starts_on: string | null;
    ends_on: string | null;
    is_active: boolean;
    /** Categories and all items reach items added later; items is the picked list. */
    scope: 'all' | 'categories' | 'items';
    category_ids: number[];
    category_names: string[];
    menu_item_ids: number[];
    item_names: string[];
};
