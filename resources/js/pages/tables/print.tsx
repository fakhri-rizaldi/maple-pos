import { Head, Link } from "@inertiajs/react";
import { PrinterIcon } from "@/components/icons";
import { Logo } from "@/components/maple/logo";
import { QrCode } from "@/components/maple/qr-code";
import { Button } from "@/components/ui/button";

type Row = {
    id: number;
    name: string;
    area: string;
    seats: number;
    qr_url: string;
};

// A6 tents, four per A4 sheet (2 x 2). Screen shows the same sheet so the preview matches the print.
export default function PrintTables({ tables, large, wifi }: { tables: Row[]; large: boolean; wifi: { name: string; password: string } | null }) {
    return (
        <>
            <Head title="Print QR codes" />
            <style>{`@page { size: A4; margin: 0 } @media print { .no-print, [data-slot=sidebar] { display: none !important } [data-slot=sidebar-inset] { margin: 0 !important; padding: 0 !important; background: #fff !important } body { background: #fff } }`}</style>
            <div className="no-print flex items-center gap-3 p-4">
                <Button variant="outline" asChild>
                    <Link href="/tables">Back to tables</Link>
                </Button>
                <span className="text-body-sm text-muted-foreground">
                    {tables.length} table tents · A6, 4 per A4 page · cut along
                    the dashed lines
                </span>
                <Button className="ml-auto" onClick={() => window.print()}>
                    <PrinterIcon /> Print
                </Button>
            </div>
            {/* One A4 sheet = 2 x 2 A6 tents (105 x 148.5 mm, border-box so padding and border stay inside); a page break follows every sheet. */}
            {Array.from({ length: Math.ceil(tables.length / 4) }, (_, i) =>
                tables.slice(i * 4, i * 4 + 4),
            ).map((sheet, i) => (
                <div
                    key={i}
                    className="mx-auto grid h-[297mm] w-[210mm] grid-cols-2 grid-rows-2 break-after-page overflow-hidden bg-white text-black"
                >
                    {sheet.map((t) => (
                        <section
                            key={t.id}
                            className="box-border flex h-[148.5mm] w-[105mm] break-inside-avoid flex-col items-center justify-center gap-3 border border-dashed border-neutral-400 p-[8mm] text-center"
                        >
                            <Logo variant="full" className={wifi ? "[&_img]:h-12" : "[&_img]:h-16"} />
                            <h1 className={large ? "text-4xl font-bold" : "text-xl font-semibold"}>
                                Table {t.name}
                            </h1>
                            <QrCode value={t.qr_url} size={wifi ? 160 : 190} />
                            <p className="text-lg font-semibold">
                                Scan to see the menu and order
                            </p>
                            <ol className="list-inside list-decimal text-left text-sm">
                                <li>Scan the QR code with your phone camera</li>
                                <li>Pick your food and send the order</li>
                                <li>Pay at the cashier when you are done</li>
                            </ol>
                            {wifi && (
                                <div className="w-full break-words rounded-md border border-neutral-400 px-3 py-1.5 text-sm [overflow-wrap:anywhere]">
                                    <p>
                                        <span className="font-semibold">Wi-Fi</span> {wifi.name}
                                    </p>
                                    {wifi.password && (
                                        <p>
                                            <span className="font-semibold">Password</span> {wifi.password}
                                        </p>
                                    )}
                                </div>
                            )}
                        </section>
                    ))}
                </div>
            ))}
        </>
    );
}
