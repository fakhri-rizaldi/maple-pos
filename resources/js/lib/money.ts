/** Integer rupiah as "Rp 162.800" (dot thousands separator, no decimals). */
export function formatRupiah(n: number): string {
    return `Rp ${Math.round(n).toLocaleString('id-ID')}`
}

/** Rounded for summaries: "Rp 11,8 jt"; small amounts stay whole rupiah. */
export const jt = (n: number) => (Math.abs(n) >= 100_000 ? `Rp ${(n / 1e6).toFixed(1).replace('.', ',')} jt` : formatRupiah(n))

/** "10%" -> percent 10, "7.000" -> amount 7000; anything else (or <= 0) is null. */
export function parseDiscount(input: string): { type: 'percent' | 'amount'; value: number } | null {
    const text = input.trim()
    const percent = text.match(/^(\d+(?:[.,]\d+)?)\s*%$/)
    if (percent) {
        const value = Number(percent[1].replace(',', '.'))
        return value > 0 ? { type: 'percent', value } : null
    }
    // Amounts are whole rupiah; "." groups thousands, so strip it.
    if (/^\d{1,3}(\.\d{3})*$|^\d+$/.test(text)) {
        const value = Number(text.replaceAll('.', ''))
        return value > 0 ? { type: 'amount', value } : null
    }
    return null
}

export type Promo = { id: number; name: string; type: 'percent' | 'amount'; value: number }

/** Mirror of MenuDiscounts::apply for one line: largest rupiah wins, a tie goes to the lowest id; an Rp promo is per unit, capped at the unit price. */
export function promoFor(promos: Promo[] | undefined, unit: number, qty: number): { promo: Promo; amount: number } | null {
    let best: { promo: Promo; amount: number } | null = null
    for (const p of [...(promos ?? [])].sort((a, b) => a.id - b.id)) {
        const amount = p.type === 'percent' ? Math.floor((unit * qty * p.value) / 100) : Math.min(p.value, unit) * qty
        if (!best || amount > best.amount) best = { promo: p, amount }
    }
    return best
}

export type Discount = { type: 'percent' | 'amount'; value: number } | null

/** Preview mirror of App\Services\BillMath (the server recomputes; this is display only). Null when a discount is over its limit. */
export function lineDiscount(amount: number, d: Discount): number | null {
    if (!d) return 0
    if (d.type === 'percent') return Number.isInteger(d.value) && d.value <= 100 ? Math.floor((amount * d.value) / 100) : null
    return d.value <= amount ? d.value : null
}

export function quote(lines: { amount: number; discount: number; takeaway?: boolean }[], bill: Discount, rates: { tax: number; service: number; rounding: number; service_takeaway?: boolean }) {
    const subtotal = lines.reduce((n, l) => n + l.amount - l.discount, 0)
    const billDiscount = lineDiscount(subtotal, bill)
    const after = subtotal - (billDiscount ?? 0)
    // Takeaway lines carry no service (setting service_on_takeaway off); the bill discount is spread pro rata over the service base.
    const dineSub = lines.reduce((n, l) => n + (l.takeaway && !rates.service_takeaway ? 0 : l.amount - l.discount), 0)
    // BigInt: after × dineSub can pass 2^53 on large bills; truncation equals PHP intdiv here (both non-negative).
    const serviceBase = subtotal > 0 ? Number((BigInt(after) * BigInt(dineSub)) / BigInt(subtotal)) : 0
    const service = Math.floor((serviceBase * rates.service) / 100)
    const tax = Math.floor(((after + service) * rates.tax) / 100)
    const raw = after + service + tax
    const total = Math.max(0, rates.rounding > 1 ? Math.floor((raw + Math.floor(rates.rounding / 2)) / rates.rounding) * rates.rounding : raw)
    return { subtotal, billDiscount, service, tax, rounding: total - raw, total }
}
