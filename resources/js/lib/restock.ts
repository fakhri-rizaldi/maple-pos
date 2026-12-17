import { dayMonth } from '@/lib/dates';
import { qty } from '@/lib/opname';

/** One row of the server's Restock service: what to buy and how long the stock lasts. Shown on Goods Receipt and on Insights. */
export type Suggestion = {
    id: number;
    name: string;
    // Absent for users without stock.history: the card then shows what to buy, never the stock on hand.
    days_left?: number;
    tone?: "danger" | "warning" | "success";
    stock?: number;
    daily_usage?: number;
    buy_units: number;
    unit_name: string;
    base_qty: number;
    base_unit: string;
    order_by: string;
    enough_until: string | null;
};

const MEASURE = /^(kg|g|l|ml|pcs)$/i;

/** What to buy, or until when the stock is enough. */
export function suggestionLine(s: Suggestion) {
    if (s.enough_until) return `Enough until ${dayMonth(s.enough_until)}`;
    const measure = MEASURE.test(s.unit_name);
    const name = s.unit_name.toLowerCase() + (s.buy_units !== 1 && !measure ? (/(s|x|ch|sh)$/i.test(s.unit_name) ? "es" : "s") : "");
    return `${qty(s.buy_units)} ${name}${measure ? "" : ` (${qty(s.base_qty)} ${s.base_unit})`}`;
}

export function daysLeft(s: Suggestion) {
    if (s.stock === undefined || s.days_left === undefined) return null;
    if (s.stock <= 0) return "Out of stock";
    const d = Math.floor(s.days_left);
    return d < 1 ? "Under a day" : `${d} ${d === 1 ? "day" : "days"} left`;
}

/** Stock as the kitchen says it: grams and millilitres switch to kg and L from 1000. */
export function stockText(amount: number, unit: string) {
    if (Math.abs(amount) >= 1000 && unit === 'g') return `${qty(amount / 1000)} kg`;
    if (Math.abs(amount) >= 1000 && unit === 'ml') return `${qty(amount / 1000)} L`;
    return `${qty(amount)} ${unit}`;
}
