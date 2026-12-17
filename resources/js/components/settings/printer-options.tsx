import { useCallback, useEffect, useState, useSyncExternalStore, type ReactNode } from 'react';
import { toast } from 'sonner';
import { CheckCircleIcon, InfoIcon } from '@/components/icons';
import { Button } from '@/components/ui/button';
import { Field } from '@/components/ui/field';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Switch } from '@/components/ui/switch';
import { DRAWER, receiptCommands } from '@/lib/escpos';
import { listPrinters, printerPrefs, savePrinterPrefs, sendToPrinter, type PrinterPrefs } from '@/lib/printer';
import { cn } from '@/lib/utils';

const DEFAULT = 'default'; // Select cannot hold an empty value
const CHANGED = 'maple:printer';

const update = (patch: Partial<PrinterPrefs>) => {
    savePrinterPrefs({ ...printerPrefs(), ...patch });
    window.dispatchEvent(new Event(CHANGED));
};
const subscribe = (f: () => void) => {
    window.addEventListener(CHANGED, f);
    return () => window.removeEventListener(CHANGED, f);
};

/** Prints the sample receipt the way this device prints real ones, drawer included. */
export async function testPrint(sample: Parameters<typeof receiptCommands>[0]): Promise<void> {
    const prefs = printerPrefs();
    if (prefs.connection === 'browser') return window.print();
    try {
        await sendToPrinter((prefs.drawer ? DRAWER : '') + receiptCommands(sample));
        update({ testedAt: new Date().toISOString() });
        toast.success('Test receipt sent to the printer');
    } catch (e) {
        toast.error(`Test print failed: ${e instanceof Error ? e.message : 'QZ Tray did not answer'}`);
    }
}

function testedText(iso: string | null) {
    if (!iso) return 'No test print yet';
    const at = new Date(iso);
    const day = at.toDateString() === new Date().toDateString() ? 'today' : at.toLocaleDateString('en-GB', { day: '2-digit', month: 'short' });
    return `Last test print ${day} ${at.toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit' })}`;
}

/** Printer connection and printing options of this device. They save at once; `children` is the paper width, an outlet setting. */
export function PrinterOptions({ children }: { children: ReactNode }) {
    const prefs = JSON.parse(useSyncExternalStore(subscribe, () => JSON.stringify(printerPrefs()))) as PrinterPrefs;
    const qz = prefs.connection === 'qz';
    const [printers, setPrinters] = useState<{ all: string[]; fallback: string | null } | null>(null);
    const [error, setError] = useState<string | null>(null);

    const check = useCallback(() => {
        setError(null);
        setPrinters(null);
        listPrinters().then(setPrinters, (e) => setError(e instanceof Error ? e.message : 'QZ Tray did not answer'));
    }, []);
    useEffect(() => {
        if (qz) check();
    }, [qz, check]);

    const name = prefs.printer || printers?.fallback;
    const missing = printers && (!name || !printers.all.includes(name));
    const ready = qz && printers && !missing;
    const [title, detail] = !qz
        ? ['Browser print', "Opens this device's print dialog"]
        : error
          ? ['QZ Tray is not connected', `${error}. Start QZ Tray on this computer, then check again.`]
          : !printers
            ? ['Connecting to QZ Tray…', 'Choose Allow if QZ Tray asks for permission']
            : missing
              ? [name ? `${name} was not found` : 'No default printer', 'Choose a printer below']
              : [`${name} · connected`, testedText(prefs.testedAt)];

    return (
        <>
            {/* Browser test print: only the sample receipt reaches the paper. */}
            <style>{`@media print { @page { margin: 0 } html, body { height: 100%; overflow: hidden } body * { visibility: hidden } [data-print-area], [data-print-area] * { visibility: visible } [data-print-area] { position: fixed; top: 0; left: 0 } }`}</style>
            <section className="flex flex-col gap-3 border-t border-border pt-4">
                <div className="flex items-baseline justify-between gap-3">
                    <h3 className="text-body-strong">Printer</h3>
                    <span className="text-caption text-muted-foreground">Printer and printing options: this device only</span>
                </div>
                <div role="status" className={cn('flex items-center gap-3 rounded-md px-4 py-2.5', ready ? 'bg-success-soft text-success' : qz && (error || missing) ? 'bg-destructive/10 text-destructive' : 'bg-secondary text-muted-foreground')}>
                    {ready ? <CheckCircleIcon size={18} className="shrink-0" /> : <InfoIcon size={18} className="shrink-0" />}
                    <div className="flex min-w-0 flex-1 flex-col">
                        <span className="text-body-strong text-foreground">{title}</span>
                        <span className="text-caption text-muted-foreground">{detail}</span>
                    </div>
                    {qz && (error || missing) && (
                        <Button type="button" variant="outline" size="sm" onClick={check}>
                            Check again
                        </Button>
                    )}
                </div>
                <div className="flex flex-wrap gap-3">
                    <Field id="connection" label="Connection" className="w-[257px]">
                        <Select value={prefs.connection} onValueChange={(v) => update({ connection: v as PrinterPrefs['connection'] })}>
                            <SelectTrigger id="connection">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="browser">Browser print</SelectItem>
                                <SelectItem value="qz">QZ Tray (direct print)</SelectItem>
                            </SelectContent>
                        </Select>
                    </Field>
                    {children}
                </div>
                {qz && printers && (
                    <Field id="printer" label="Printer on this computer">
                        <Select value={prefs.printer || DEFAULT} onValueChange={(v) => update({ printer: v === DEFAULT ? '' : v, testedAt: null })}>
                            <SelectTrigger id="printer">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value={DEFAULT}>Default printer{printers.fallback && ` (${printers.fallback})`}</SelectItem>
                                {[...new Set([...printers.all, ...(prefs.printer ? [prefs.printer] : [])])].map((p) => (
                                    <SelectItem key={p} value={p}>
                                        {p}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </Field>
                )}
            </section>
            <section className="flex flex-col gap-[11px] border-t border-border pt-[13px] pb-px">
                <h3 className="text-body-strong">Printing</h3>
                <Switch label={<span className="text-body-strong">Print receipt after payment</span>} description="One copy, right after the bill is paid" className="mr-[11px]" checked={prefs.autoPrint} onCheckedChange={(v) => update({ autoPrint: v })} />
                <Switch
                    label={<span className="text-body-strong">Open the cash drawer on cash payment</span>}
                    description={qz ? 'Drawer connected to the printer' : 'Needs the QZ Tray connection'}
                    disabled={!qz}
                    className="mr-[11px]"
                    checked={qz && prefs.drawer}
                    onCheckedChange={(v) => update({ drawer: v })}
                />
                <Switch
                    label={<span className="text-body-strong">Print a kitchen ticket when an order is accepted</span>}
                    description={qz ? 'Only if the kitchen has no Kitchen Display' : 'Needs the QZ Tray connection'}
                    disabled={!qz}
                    className="mr-[11px]"
                    checked={qz && prefs.kitchenTicket}
                    onCheckedChange={(v) => update({ kitchenTicket: v })}
                />
            </section>
        </>
    );
}
