import { Logo } from '@/components/maple/logo';
import { QrCode } from '@/components/maple/qr-code';
import { lineRows } from '@/lib/bundles';
import type { BundleTag } from '@/lib/bundles';
import { formatRupiah, taxRows } from '@/lib/money';

export type ReceiptLine = BundleTag & { takeaway?: boolean; name: string; qty: number; unit_price: number; options: string[]; note?: string | null; discount: number; total: number };
export type ReceiptData = {
    bill_number: string;
    orders: string[];
    date: string;
    cashier: string | null;
    method?: string;
    table: string | null;
    guest_name: string;
    pickup_number: string | null;
    lines: ReceiptLine[];
    subtotal: number;
    bill_discount: number;
    service: number;
    tax: number;
    rounding: number;
    total: number;
    received: number;
    change: number;
    refunded: boolean;
    /** Menu prices held the tax (Settings > Tax & service charge at payment time): `tax` is inside the total, not added to it. */
    tax_included?: boolean;
    tax_rate?: number | null;
    /** With tax_included: the PPN on the service, the only tax added to the total (ReceiptProps derives it from the stored figures). */
    service_tax?: number;
};
/** What the receipt shows: the outlet's checks, the Wi-Fi (only when its check is on) and the bill's feedback link (only when its check is on). */
export type ReceiptOptions = { logo: boolean; address: boolean; contact: boolean; cashier: boolean; table: boolean; tax: boolean; wifi: { name: string; password: string } | null; feedback_url: string | null };
export const ALL_ON: ReceiptOptions = { logo: true, address: true, contact: true, cashier: true, table: true, tax: true, wifi: null, feedback_url: null };
export type ReceiptOutlet = { name: string; address: string; phone: string; whatsapp?: string; instagram: string; logo_url: string | null };

const n = (v: number) => v.toLocaleString('id-ID');

/** What the paper lists, on screen and in ESC/POS: a bundle with its price and discount once, its items as names only. */
export const receiptRows = (lines: ReceiptLine[]) =>
    lineRows(lines, (l) => l.qty * l.unit_price).map((r) => ({
        ...r,
        options: r.line?.options ?? [],
        note: r.line?.note,
        // A bundle shows it once, on its header; its items do not repeat it.
        takeaway: !r.child && r.lines.some((l) => l.takeaway),
        discount: r.child ? 0 : r.lines.reduce((sum, l) => sum + l.discount, 0),
        // Part of a split bundle may not divide into whole rupiah: then the quantity stands alone.
        count: r.amount !== null && r.amount % r.qty === 0 ? `${r.qty} x ${n(r.amount / r.qty)}` : `${r.qty} x`,
    }));

function Cols({ a, b, strong }: { a: string; b: string; strong?: boolean }) {
    return (
        <div className={`flex w-full justify-between gap-2 ${strong ? 'text-body-strong' : 'text-caption'}`}>
            <span>{a}</span>
            <span className="text-right tabular-nums [overflow-wrap:anywhere]">{b}</span>
        </div>
    );
}

// The design's dashed rule: 4 on, 3 off, 1px. Backgrounds are not printed by default, so force them or the separators vanish on paper.
const Rule = () => <div aria-hidden className="h-px w-full bg-[repeating-linear-gradient(90deg,currentColor_0_4px,transparent_4px_7px)] [-webkit-print-color-adjust:exact] [print-color-adjust:exact]" />;

/** The receipt's tax rows (paper and ESC/POS): "Tax 10%" (or the given label), or "PPN 11% included" plus "PPN on service" when the prices held the tax. */
export const receiptTaxRows = (r: ReceiptData, taxLabel: string) => taxRows(r.tax, r.service_tax ?? 0, r.tax_rate, r.tax_included, taxLabel);

/** The thermal receipt paper (58/80 mm), shared by the receipt page and the Settings preview. Ink is fixed dark on white in both themes. */
export function ReceiptPaper({ outlet, paperWidth, footer, receipt: r, options = ALL_ON, taxLabel = 'Tax', method = 'Cash' }: { outlet: ReceiptOutlet; paperWidth: number; footer: string; receipt: ReceiptData; options?: ReceiptOptions; taxLabel?: string; method?: string }) {
    const contact = options.contact ? [outlet.phone, outlet.whatsapp && `WA ${outlet.whatsapp}`, outlet.instagram].filter(Boolean).join(' · ') : '';

    return (
        <article style={{ width: paperWidth * 3.775 }} className="box-border flex flex-col items-center gap-2 bg-white px-[18px] pt-5 pb-6 font-sans text-neutral-950 shadow-e1 print:shadow-none">
            {options.logo && (outlet.logo_url ? <img src={outlet.logo_url} alt="" className="h-[34px] w-auto grayscale" /> : <Logo className="size-[34px] grayscale [&_img]:drop-shadow-none" />)}
            <strong className="text-center text-body-strong uppercase [overflow-wrap:anywhere]">{outlet.name}</strong>
            {options.address && outlet.address && <span className="text-center text-caption">{outlet.address}</span>}
            {contact && <span className="text-center text-caption [overflow-wrap:anywhere]">{contact}</span>}
            <Rule />
            <Cols a="Invoice" b={r.bill_number} />
            {r.orders.length > 0 && <Cols a={r.orders.length > 1 ? 'Orders' : 'Order'} b={r.orders.join(', ')} />}
            <Cols a="Date" b={r.date} />
            {options.cashier && r.cashier && <Cols a="Cashier" b={r.cashier} />}
            {r.table ? options.table && <Cols a="Table" b={`${r.table} · ${r.guest_name}`} /> : <Cols a="Takeaway" b={options.table ? `${r.pickup_number ?? ''} · ${r.guest_name}` : (r.pickup_number ?? '')} />}
            <Rule />
            {receiptRows(r.lines).map((l) => l.amount === null ? (
                <span key={l.key} className="-mt-1 w-full pl-3 text-caption">{l.qty} x {l.name}{l.options.length > 0 && ` · ${l.options.join(', ')}`}{l.note && <span className="block [overflow-wrap:anywhere]">Note: {l.note}</span>}</span>
            ) : (
                <div key={l.key} className="flex w-full flex-col">
                    <strong className="text-body-strong">{l.name}{l.takeaway && ' (Takeaway)'}</strong>
                    {l.options.length > 0 && <span className="text-caption">{l.options.join(', ')}</span>}
                    {l.note && <span className="text-caption [overflow-wrap:anywhere]">Note: {l.note}</span>}
                    <Cols a={l.count} b={n(l.amount)} />
                    {l.discount > 0 && <Cols a="Discount" b={`-${n(l.discount)}`} />}
                </div>
            ))}
            <Rule />
            <Cols a="Subtotal" b={n(r.subtotal)} />
            {r.bill_discount > 0 && <Cols a="Discount" b={`-${n(r.bill_discount)}`} />}
            {r.service > 0 && <Cols a="Service" b={n(r.service)} />}
            {options.tax && receiptTaxRows(r, taxLabel).map((t) => <Cols key={t.label} a={t.label} b={n(t.amount)} />)}
            {r.rounding !== 0 && <Cols a="Rounding" b={`${r.rounding > 0 ? '+' : '-'}${n(Math.abs(r.rounding))}`} />}
            <Cols a={options.tax ? 'TOTAL' : 'TOTAL (incl. tax)'} b={formatRupiah(r.total)} strong />
            <Cols a={method} b={n(r.received)} />
            <Cols a="Change" b={n(r.change)} />
            <p className="text-body-strong">{r.refunded ? 'REFUNDED' : 'PAID'}</p>
            <Rule />
            {options.wifi && (
                <div className="flex flex-col items-center text-caption [overflow-wrap:anywhere]">
                    <span>Wi-Fi: {options.wifi.name}</span>
                    {options.wifi.password && <span>Password: {options.wifi.password}</span>}
                </div>
            )}
            {options.feedback_url && (
                <div className="flex flex-col items-center gap-1">
                    <QrCode value={options.feedback_url} size={110} />
                    <span className="text-caption">Scan to rate your food</span>
                </div>
            )}
            {footer.split(' · ').map((t) => (
                <p key={t} className="text-center text-caption">
                    {t}
                </p>
            ))}
        </article>
    );
}
