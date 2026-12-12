/** Integer rupiah as "Rp 162.800" (dot thousands separator, no decimals). */
export function formatRupiah(n: number): string {
    return `Rp ${Math.round(n).toLocaleString('id-ID')}`
}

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
