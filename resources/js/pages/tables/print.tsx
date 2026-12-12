import { Head, Link } from '@inertiajs/react';
import { Printer } from 'lucide-react';
import { Logo } from '@/components/maple/logo';
import { QrCode } from '@/components/maple/qr-code';
import { Button } from '@/components/ui/button';

type Row = { id: number; name: string; area: string; seats: number; qr_url: string };

// A6 tents, four per A4 sheet (2 x 2). Screen shows the same sheet so the preview matches the print.
export default function PrintTables({ tables }: { tables: Row[] }) {
    return (
        <>
            <Head title="Print QR codes" />
            <style>{`@page { size: A4; margin: 0 } @media print { .no-print { display: none !important } body { background: #fff } }`}</style>
            <div className="no-print flex items-center gap-3 p-4">
                <Button variant="outline" asChild>
                    <Link href="/tables">Back to tables</Link>
                </Button>
                <span className="text-body-sm text-muted-foreground">{tables.length} table tents · A6, 4 per A4 page · cut along the dashed lines</span>
                <Button className="ml-auto" onClick={() => window.print()}>
                    <Printer /> Print
                </Button>
            </div>
            <div className="mx-auto grid w-[210mm] grid-cols-2 bg-white text-black">
                {tables.map((t) => (
                    <section key={t.id} className="flex h-[148.5mm] w-[105mm] break-inside-avoid flex-col items-center justify-center gap-3 border border-dashed border-neutral-400 p-[8mm] text-center">
                        <Logo variant="full" className="[&_img]:h-16" />
                        <h1 className="text-4xl font-bold">Table {t.name}</h1>
                        <QrCode value={t.qr_url} size={190} />
                        <p className="text-lg font-semibold">Scan to see the menu and order</p>
                        <ol className="list-inside list-decimal text-left text-sm">
                            <li>Scan the QR code with your phone camera</li>
                            <li>Pick your food and send the order</li>
                            <li>Pay at the cashier when you are done</li>
                        </ol>
                    </section>
                ))}
            </div>
        </>
    );
}
