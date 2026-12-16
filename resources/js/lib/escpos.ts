import { receiptRows } from '@/components/maple/receipt-paper';
import type { ReceiptData, ReceiptOutlet } from '@/components/maple/receipt-paper';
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
const CUT = `\n\n\n\n${GS}V\x01`;

/** Pulse to the drawer on the printer's RJ11 port (pin 2). Every byte stays under 0x80 so UTF-8 sends it unchanged. */
export const DRAWER = `${ESC}p\x00\x19\x78`;

const n = (v: number) => v.toLocaleString('id-ID');

/** Printer fonts are ASCII: accents lose their mark, typographic signs get a plain one, control characters (a name could hold a printer command) go. */
const ascii = (s: string) =>
    s.normalize('NFKD').replace(/[·•–—]/g, '-').replace(/[‘’]/g, "'").replace(/[“”]/g, '"').replace(/×/g, 'x').replace(/[̀-ͯ]/g, '').replace(/\s+/g, ' ').replace(/[^\x20-\x7e]/g, '');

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

/** The receipt of ReceiptPaper as ESC/POS text (no logo): 48 columns on 80 mm paper, 32 on 58 mm. */
export function receiptCommands({ outlet, paperWidth, footer, receipt: r, taxLabel = 'Tax', method = 'Cash' }: { outlet: ReceiptOutlet; paperWidth: number; footer: string; receipt: ReceiptData; taxLabel?: string; method?: string }): string {
    const width = paperWidth === 58 ? 32 : 48;
    const text = (s: string) => wrap(s, width).map((l) => `${l}\n`).join('');
    const rule = `${'-'.repeat(width)}\n`;
    const cols = (a: string, b: string) => {
        const right = ascii(b).trim();
        const gap = width - a.length - right.length;
        return gap > 0 ? `${a}${' '.repeat(gap)}${right}\n` : `${a}\n${wrap(right, width).map((l) => `${l.padStart(width)}\n`).join('')}`;
    };
    const contact = [outlet.phone, outlet.whatsapp && `WA ${outlet.whatsapp}`, outlet.instagram].filter(Boolean).join(' · ');

    return [
        INIT, CENTER, BOLD, TALL, text(outlet.name.toUpperCase()), PLAIN, text(outlet.address), text(contact), LEFT, rule,
        cols('Invoice', r.bill_number),
        r.orders.length > 0 ? cols(r.orders.length > 1 ? 'Orders' : 'Order', r.orders.join(', ')) : '',
        cols('Date', r.date),
        r.cashier ? cols('Cashier', r.cashier) : '',
        r.table ? cols('Table', `${r.table} · ${r.guest_name}`) : cols('Takeaway', `${r.pickup_number ?? ''} · ${r.guest_name}`),
        rule,
        ...receiptRows(r.lines).map((l) => l.amount === null ? wrap(`${l.qty} x ${l.name}${l.options.length > 0 ? ` - ${l.options.join(', ')}` : ''}`, width - 2).map((t) => `  ${t}\n`).join('') : [
            BOLD, text(l.name), PLAIN, text(l.options.join(', ')),
            cols(l.count, n(l.amount)),
            l.discount > 0 ? cols('Discount', `-${n(l.discount)}`) : '',
        ].join('')),
        rule,
        cols('Subtotal', n(r.subtotal)),
        r.bill_discount > 0 ? cols('Discount', `-${n(r.bill_discount)}`) : '',
        r.service > 0 ? cols('Service', n(r.service)) : '',
        cols(taxLabel, n(r.tax)),
        r.rounding !== 0 ? cols('Rounding', `${r.rounding > 0 ? '+' : '-'}${n(Math.abs(r.rounding))}`) : '',
        BOLD, TALL, cols('TOTAL', formatRupiah(r.total)), PLAIN,
        cols(method, n(r.received)),
        cols('Change', n(r.change)),
        CENTER, BOLD, r.refunded ? 'REFUNDED\n' : 'PAID\n', PLAIN, LEFT, rule, CENTER,
        ...footer.split(' · ').map(text),
        CUT,
    ].join('');
}
