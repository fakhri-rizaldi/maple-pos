import type { ReceiptData, ReceiptOptions, ReceiptOutlet } from '@/components/maple/receipt-paper';
import { toast } from 'sonner';
import { DRAWER, kitchenTicketCommands, receiptCommands } from '@/lib/escpos';
import type { TicketData } from '@/lib/escpos';

/** Printing choices of this device: each cashier computer has its own printer, so they are not outlet settings. */
export type PrinterPrefs = { connection: 'browser' | 'qz'; printer: string; autoPrint: boolean; drawer: boolean; kitchenTicket: boolean; testedAt: string | null };
export type ReceiptProps = { outlet: ReceiptOutlet; paper_width: number; footer: string; receipt: ReceiptData & { id: number }; options: ReceiptOptions };

const KEY = 'maple.printer';
const DEFAULTS: PrinterPrefs = { connection: 'browser', printer: '', autoPrint: true, drawer: true, kitchenTicket: false, testedAt: null };

export function printerPrefs(): PrinterPrefs {
    try {
        return { ...DEFAULTS, ...JSON.parse(localStorage.getItem(KEY) ?? '{}') };
    } catch {
        return DEFAULTS;
    }
}

export const savePrinterPrefs = (prefs: PrinterPrefs) => localStorage.setItem(KEY, JSON.stringify(prefs));

export const headers = () => ({ Accept: 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-XSRF-TOKEN': decodeURIComponent(document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] ?? '') });

async function load() {
    const { default: qz } = await import('qz-tray');
    // Signed requests let QZ Tray remember "Allow". Without a certificate on the server it asks every time.
    qz.security.setCertificatePromise((resolve) => {
        fetch('/qz/certificate', { headers: headers() }).then((r) => (r.ok ? r.text() : '')).then((c) => resolve(c || undefined), () => resolve());
    });
    qz.security.setSignatureAlgorithm('SHA512');
    qz.security.setSignaturePromise((toSign) => (resolve) => {
        fetch('/qz/sign', { method: 'POST', headers: headers(), body: JSON.stringify({ request: toSign }) }).then((r) => (r.ok ? r.text() : '')).then((s) => resolve(s), () => resolve(''));
    });
    return qz;
}

let connecting: Promise<void> | null = null;

/** QZ Tray on this computer, connected. Rejects when it is not running. */
async function connected() {
    const qz = await load();
    if (!connecting && qz.websocket.isActive()) return qz;
    // Two ports on localhost, not QZ's eight addresses: Windows takes about 2 s to refuse each, and a guest is waiting.
    connecting ??= qz.websocket.connect({ host: ['localhost'], port: { secure: [8181, 8282], insecure: [8182, 8283], portIndex: 0 } }).finally(() => (connecting = null));
    await connecting;
    return qz;
}

/** A permission window nobody answers would otherwise hold the receipt for ever. */
const within30s = <T>(job: Promise<T>): Promise<T> =>
    Promise.race([job, new Promise<never>((_, reject) => setTimeout(() => reject(new Error('QZ Tray did not answer, look for its permission window')), 30_000))]);

/** The printers of this computer and the one Windows or macOS uses by default. */
export async function listPrinters(): Promise<{ all: string[]; fallback: string | null }> {
    return within30s(connected().then(async (qz) => ({ all: await qz.printers.find(), fallback: await qz.printers.getDefault() })));
}

/** Sends raw ESC/POS to the chosen printer (or the computer's default). */
export function sendToPrinter(commands: string): Promise<void> {
    return within30s(
        connected().then(async (qz) => {
            const printer = printerPrefs().printer || (await qz.printers.getDefault());
            if (!printer) throw new Error('No printer is installed on this computer');
            await qz.print(qz.configs.create(printer), [commands]);
        }),
    );
}

const reason = (e: unknown) => (e instanceof Error ? e.message : 'QZ Tray did not answer');
const kickOf = (p: ReceiptProps, drawer: boolean) => (drawer && p.receipt.method !== 'QRIS' ? DRAWER : ''); // QRIS: nothing to put in the drawer
const commandsOf = (p: ReceiptProps) => receiptCommands({ outlet: p.outlet, paperWidth: p.paper_width, footer: p.footer, receipt: p.receipt, options: p.options, method: p.receipt.method });

/** The browser's print dialog, once the receipt's QR image is there: it is made after the first render. Without a QR at once; at the latest after 2 seconds. */
async function printPage(): Promise<void> {
    const end = Date.now() + 2000;
    const sleep = (ms: number) => new Promise((r) => setTimeout(r, ms));
    while (document.querySelector('article [data-qr-pending]') && Date.now() < end) await sleep(30);
    const imgs = [...document.querySelectorAll<HTMLImageElement>('article img[alt="QR code"]')];
    if (imgs.length) await Promise.race([Promise.all(imgs.map((i) => i.decode().catch(() => {}))), sleep(end - Date.now())]);
    window.print();
}

/** Prints from the receipt page. If QZ Tray fails the browser's print dialog opens, so a receipt can always be printed. */
export async function printReceipt(props: ReceiptProps, { paper = true, drawer = false } = {}): Promise<void> {
    if (printerPrefs().connection === 'browser') return paper ? printPage() : undefined;
    if (!paper && !drawer) return;
    try {
        const commands = kickOf(props, drawer) + (paper ? commandsOf(props) : '');
        if (commands) await sendToPrinter(commands);
    } catch (e) {
        toast.error(`Direct printing failed: ${reason(e)}`);
        if (paper) await printPage();
    }
}

/** Every receipt of a bill: one job each through QZ Tray; otherwise (or if it fails) one browser dialog for the whole page. */
export async function printReceipts(all: ReceiptProps[]): Promise<void> {
    if (printerPrefs().connection === 'browser') return printPage();
    try {
        for (const p of all) await sendToPrinter(commandsOf(p));
    } catch (e) {
        toast.error(`Direct printing failed: ${reason(e)}`);
        await printPage();
    }
}

/** A guest's receipt without leaving the POS: the browser prints it from a hidden frame (the split dialog stays open), QZ Tray directly. A tap asks for paper, so the drawer stays shut. */
export async function printReceiptInFrame(paymentId: number): Promise<void> {
    if (printerPrefs().connection !== 'browser') return printAfterPayment(paymentId, { autoPrint: true, drawer: false });
    document.querySelector('iframe[data-receipt-frame]')?.remove(); // the last one only: a frame cannot be removed while it prints
    const frame = document.createElement('iframe');
    frame.dataset.receiptFrame = '';
    frame.title = 'Receipt';
    frame.style.cssText = 'position:fixed;width:0;height:0;border:0';
    frame.src = `/payments/${paymentId}/receipt?print=1`;
    document.body.append(frame);
}

/**
 * Right after a payment that stays on the POS (takeaway, split): drawer and receipt through QZ Tray. Browser print needs the receipt page, so it does nothing here.
 */
export async function printAfterPayment(paymentId: number, override: Partial<PrinterPrefs> = {}): Promise<void> {
    const { connection, autoPrint, drawer } = { ...printerPrefs(), ...override };
    if (connection === 'browser' || (!autoPrint && !drawer)) return;
    try {
        const res = await fetch(`/payments/${paymentId}/receipt`, { headers: headers(), cache: 'no-store' });
        if (!res.ok) throw new Error('The receipt could not be loaded');
        const props: ReceiptProps = await res.json();
        await sendToPrinter(kickOf(props, drawer) + (autoPrint ? commandsOf(props) : ''));
    } catch (e) {
        toast.error(`Direct printing failed: ${reason(e)}. Try again, or print from the receipt page.`);
    }
}

const ticketsPrinted = new Set<number>();

/**
 * The kitchen ticket of each order, when this device has the option on (QZ Tray only), once per order. Called after this device accepted an order,
 * sent a dine-in order to the kitchen or paid a takeaway. It never blocks the order: a failure is a toast.
 */
export async function printKitchenTickets(orderIds: number[]): Promise<void> {
    const { connection, kitchenTicket } = printerPrefs();
    if (connection !== 'qz' || !kitchenTicket) return;
    for (const id of orderIds.filter((i) => !ticketsPrinted.has(i))) {
        ticketsPrinted.add(id);
        try {
            const res = await fetch(`/orders/${id}/ticket`, { headers: headers(), cache: 'no-store' });
            if (!res.ok) throw new Error('The ticket could not be loaded');
            const { paper_width, ...ticket } = (await res.json()) as TicketData & { paper_width: number };
            await sendToPrinter(kitchenTicketCommands(ticket, paper_width));
        } catch (e) {
            ticketsPrinted.delete(id);
            toast.error(`Kitchen ticket not printed: ${reason(e)}`);
        }
    }
}
