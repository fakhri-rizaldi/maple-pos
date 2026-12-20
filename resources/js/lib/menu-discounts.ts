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
    menu_item_ids: number[];
    item_names: string[];
};
