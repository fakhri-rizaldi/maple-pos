import { receiptRows, receiptTaxRows } from '@/components/maple/receipt-paper';
import { lineRows } from '@/lib/bundles';
import type { BundleTag } from '@/lib/bundles';
import { ALL_ON } from '@/components/maple/receipt-paper';
import type { ReceiptData, ReceiptOptions, ReceiptOutlet } from '@/components/maple/receipt-paper';
import { formatRupiah } from '@/lib/money';

const ESC = '\x1B';
const GS = '\x1D';
// GS L 0 0: some printers (iWare) keep an old left margin after ESC @, which pushes the receipt to the right.
const INIT = `${ESC}@${GS}L\x00\x00`;
const LEFT = `${ESC}a\x00`;
const CENTER = `${ESC}a\x01`;
const BOLD = `${ESC}E\x01`;
const PLAIN = `${ESC}E\x00${GS}!\x00`;
const TALL = `${GS}!\x01`;
const BIG = `${GS}!\x11`; // double width and height: half the columns
const CUT = `\n\n\n\n${GS}V\x01`;

/** Pulse to the drawer on the printer's RJ11 port (pin 2). Every byte stays under 0x80 so UTF-8 sends it unchanged. */
export const DRAWER = `${ESC}p\x00\x19\x78`;

const n = (v: number) => v.toLocaleString('id-ID');

/** Printer fonts are ASCII: accents lose their mark, typographic signs get a plain one, control characters (a name could hold a printer command) go. */
const ascii = (s: string) =>
    s.normalize('NFKD').replace(/[·•–—]/g, '-').replace(/[‘’]/g, "'").replace(/[“”]/g, '"').replace(/×/g, 'x').replace(/[̀-ͯ]/g, '').replace(/\s+/g, ' ').replace(/[^\x20-\x7e]/g, '');

/** False when the printer can draw none of it (emoji or CJK only): no bare label then. */
const hasText = (s: string | null | undefined) => !!s && ascii(s).trim() !== '';

function wrap(text: string, width: number): string[] {
    const out: string[] = [];
    let row = '';
    for (let word of ascii(text).trim().split(' ')) {
        if (row && row.length + 1 + word.length > width) {
            out.push(row);
            row = '';
        }
        for (; word.length > width; word = word.slice(width)) out.push(word.slice(0, width));
        row = row ? `${row} ${word}` : word;
    }
    return row ? [...out, row] : out;
}

/**
 * The printer's own QR (GS ( k, model 2). Every byte is below 0x80, so QZ Tray's UTF-8 text channel sends it unchanged;
 * a link too long for a one-byte length (over 124 characters) is printed as text instead.
 */
export function qr(url: string): string {
    const data = url.replace(/[^\x20-\x7e]/g, '');
    if (data.length > 124) return wrap(data, 48).map((l) => `${l}\n`).join('');
    const k = (body: string) => `${GS}(k${String.fromCharCode(body.length, 0)}${body}`;

    return `${k('1A2\x00')}${k('1C\x05')}${k('1E1')}${k(`1P0${data}`)}${k('1Q0')}\n`;
}

/** The receipt of ReceiptPaper as ESC/POS text (no logo): 48 columns on 80 mm paper, 32 on 58 mm. */
export function receiptCommands({ outlet, paperWidth, footer, receipt: r, options = ALL_ON, taxLabel = 'Tax', method = 'Cash' }: { outlet: ReceiptOutlet; paperWidth: number; footer: string; receipt: ReceiptData; options?: ReceiptOptions; taxLabel?: string; method?: string }): string {
    const width = paperWidth === 58 ? 32 : 48;
    const text = (s: string) => wrap(s, width).map((l) => `${l}\n`).join('');
    const rule = `${'-'.repeat(width)}\n`;
    const cols = (a: string, b: string) => {
        const right = ascii(b).trim();
        const gap = width - a.length - right.length;
        return gap > 0 ? `${a}${' '.repeat(gap)}${right}\n` : `${a}\n${wrap(right, width).map((l) => `${l.padStart(width)}\n`).join('')}`;
    };
    // A split guest named in emoji only would be left as a bare "(1/2)".
    const guest = ascii(r.guest_name).trim().replace(/^(?=\(\d+\/\d+\))/, 'Guest ');
    const contact = options.contact ? [outlet.phone, outlet.whatsapp && `WA ${outlet.whatsapp}`, outlet.instagram].filter(Boolean).join(' · ') : '';

    return [
        INIT, CENTER, BOLD, TALL, text(outlet.name.toUpperCase()), PLAIN, options.address ? text(outlet.address) : '', text(contact), LEFT, rule,
        cols('Invoice', r.bill_number),
        r.orders.length > 0 ? cols(r.orders.length > 1 ? 'Orders' : 'Order', r.orders.join(', ')) : '',
        cols('Date', r.date),
        options.cashier && r.cashier ? cols('Cashier', r.cashier) : '',
        r.table ? (options.table ? cols('Table', `${r.table} · ${guest}`) : '') : cols('Takeaway', options.table ? `${r.pickup_number ?? ''} · ${guest}` : (r.pickup_number ?? '')),
        rule,
        ...receiptRows(r.lines).map((l) => l.amount === null ? [`${l.qty} x ${l.name}${l.options.length > 0 ? ` - ${l.options.join(', ')}` : ''}`, hasText(l.note) ? `Note: ${l.note}` : ''].flatMap((s) => wrap(s, width - 2)).map((t) => `  ${t}\n`).join('') : [
            BOLD, text(l.takeaway ? `${l.name} (Takeaway)` : l.name), PLAIN, text(l.options.join(', ')), hasText(l.note) ? text(`Note: ${l.note}`) : '',
            cols(l.count, n(l.amount)),
            l.discount > 0 ? cols('Discount', `-${n(l.discount)}`) : '',
        ].join('')),
        rule,
        cols('Subtotal', n(r.subtotal)),
        r.bill_discount > 0 ? cols('Discount', `-${n(r.bill_discount)}`) : '',
        r.service > 0 ? cols('Service', n(r.service)) : '',
        options.tax ? receiptTaxRows(r, taxLabel).map((t) => cols(t.label, n(t.amount))).join('') : '',
        r.rounding !== 0 ? cols('Rounding', `${r.rounding > 0 ? '+' : '-'}${n(Math.abs(r.rounding))}`) : '',
        BOLD, TALL, cols(options.tax ? 'TOTAL' : 'TOTAL (incl. tax)', formatRupiah(r.total)), PLAIN,
        cols(method, n(r.received)),
        cols('Change', n(r.change)),
        CENTER, BOLD, r.refunded ? 'REFUNDED\n' : 'PAID\n', PLAIN, LEFT, rule, CENTER,
        options.wifi ? text(`Wi-Fi: ${options.wifi.name}`) + (options.wifi.password ? text(`Password: ${options.wifi.password}`) : '') : '',
        options.feedback_url ? qr(options.feedback_url) + text('Scan to rate your food') : '',
        ...footer.split(' · ').map(text),
        CUT,
    ].join('');
}

/** What the kitchen needs of one order (GET /orders/{id}/ticket): no prices. */
export type TicketData = { number: string; type: 'dine_in' | 'takeaway'; table: string | null; guest_name: string; pickup_number: string | null; time: string; lines: (BundleTag & { takeaway?: boolean; name: string; qty: number; note: string | null; options: string[] })[] };

/** The kitchen ticket as ESC/POS text: order and place, then the items in large type with options and notes, a bundle's name as a heading. */
export function kitchenTicketCommands(t: TicketData, paperWidth: number): string {
    const width = paperWidth === 58 ? 32 : 48;
    const text = (s: string, w = width, indent = '') => wrap(s, w - indent.length).map((l) => `${indent}${l}\n`).join('');
    const where = t.type === 'takeaway' ? `Takeaway ${t.pickup_number ?? ''}` : (t.table ?? '');

    return [
        INIT, CENTER, BOLD, TALL, text(`ORDER ${t.number}`), BIG, text(where, width / 2), PLAIN, BOLD, text(t.guest_name), PLAIN, text(t.time), LEFT, `${'-'.repeat(width)}\n`,
        ...lineRows(t.lines, () => 0).map((r) => r.line ? [
            BIG, text(`${r.qty}x ${r.name}`, width / 2, r.child ? '  ' : ''), PLAIN,
            r.line.options.length > 0 ? text(r.line.options.join(', ')) : '',
            r.line.takeaway && !r.child ? `${BOLD}${text('TAKEAWAY')}${PLAIN}` : '',
            hasText(r.line.note) ? `${BOLD}${text(`NOTE: ${r.line.note}`)}${PLAIN}` : '',
        ].join('') : `${BOLD}${text(`${r.qty}x ${r.name}`)}${PLAIN}${r.lines.some((l) => l.takeaway) ? `${BOLD}${text('TAKEAWAY')}${PLAIN}` : ''}`),
        `${'-'.repeat(width)}\n`, CUT,
    ].join('');
}
