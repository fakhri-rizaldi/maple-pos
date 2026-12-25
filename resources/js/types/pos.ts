import type { BundleTag } from '@/lib/bundles';

export type OrderCardLine = BundleTag & { id: number; menu_item_id: number; payment_id: number | null; name: string; qty: number; unit_price: number; discount_type: 'percent' | 'amount' | null; discount_value: number; discount_amount: number; promo: string | null; note: string | null; options: string[]; paid?: boolean; takeaway?: boolean };

/** Paid already: by a payment, or as a share of a split. */
export const isPaid = (l: { paid?: boolean; payment_id: number | null }) => l.paid || l.payment_id !== null;

export type OrderCard = {
    id: number;
    number: string;
    status: 'waiting' | 'pending' | 'cooking' | 'ready' | 'served' | 'picked_up';
    source: 'qr' | 'cashier';
    type: 'dine_in' | 'takeaway';
    table: string | null;
    guest_name: string;
    /** Who placed this order: the guest's typed name (QR) or the cashier. Cashier screens only. */
    ordered_by: string;
    pickup_number: string | null;
    created_at: string;
    lines: OrderCardLine[];
    total: number;
    new_table?: boolean;
    /** Orders already on the bill when a QR order waits (incoming panel). */
    bill_orders?: number;
    /** A waiting QR order from a phone that has not ordered on this bill yet. */
    new_phone?: boolean;
};

/** A bill being paid in parts; mode, number of guests and who has paid are fixed by the server once the first part is in. */
export type BillSplit = { mode: 'guest' | 'equal'; parts: number; total: number | null; paid: { payment_id: number; guest: number; total: number; method?: string; name?: string | null }[] };

export type OpenBill = { id: number; type: 'dine_in' | 'takeaway'; table: string | null; table_id: number | null; guest_name: string; opened_at: string; orders: OrderCard[]; waiting_qr: number; total: number; split: BillSplit | null };

export type Rates = { tax: number; service: number; rounding: number; service_takeaway: boolean; service_takeaway_orders: boolean; tax_included: boolean; service_taxed: boolean };

/** `guest` and `phone`: from the bill holding the table, null when the table is free or no phone was given (last four digits only without master.customers). `paid`: that bill was paid early, so a new order starts a new bill. */
export type PosTable = { id: number; name: string; area: string; guest: string | null; phone: string | null; paid: boolean };

/** Where the order is: table name for dine-in, pickup name/number for takeaway. */
export const placeOf = (o: OrderCard) => (o.type === 'dine_in' ? (o.table ?? 'Table') : `Takeaway · ${o.guest_name}`);

/** Clock time in the outlet's timezone, whatever the device uses. */
export const timeOf = (iso: string) => new Date(iso).toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit', timeZone: 'Asia/Jakarta' });

export type PaidTakeaway = { payment_id: number; pickup_number: string; guest_name: string; total: number; status: 'pending' | 'cooking' | 'ready' };
