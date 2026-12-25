import { Head, Link, router } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { PrinterIcon } from '@/components/icons';
import { ReceiptPaper } from '@/components/maple/receipt-paper';
import { Button } from '@/components/ui/button';
import { printReceipts, type ReceiptProps } from '@/lib/printer';

/** Every receipt of one bill, a page each. ?print=1 prints them once. */
export default function BillReceipts({ bill_number, receipts }: { bill_number: string; receipts: ReceiptProps[] }) {
    const [printing, setPrinting] = useState(false);
    const printed = useRef(false);
    const print = () => {
        setPrinting(true);
        void printReceipts(receipts).finally(() => setPrinting(false));
    };
    useEffect(() => {
        if (!new URLSearchParams(window.location.search).get('print') || printed.current) return;
        printed.current = true;
        // Drop ?print=1 so Back or a reload does not print again.
        router.replace({ url: window.location.pathname, preserveScroll: true, preserveState: true });
        print();
    }, []);
    const width = receipts[0]?.paper_width ?? 80;

    return (
        <>
            <Head title={`Receipts ${bill_number}`} />
            <style>{`@page { size: ${width}mm auto; margin: 0 } @media print { .no-print { display: none !important } body { background: #fff } }`}</style>
            <div className="no-print pos-touch flex flex-wrap items-center gap-3 p-4">
                <Button variant="outline" asChild>
                    <Link href="/pos">Back to POS</Link>
                </Button>
                <Button className="ml-auto" loading={printing} onClick={print}>
                    <PrinterIcon /> Print all
                </Button>
            </div>
            {receipts.map((p) => (
                <div key={p.receipt.id} className="mb-4 flex justify-center break-after-page last:mb-0 last:break-after-auto print:mb-0">
                    <ReceiptPaper outlet={p.outlet} paperWidth={p.paper_width} footer={p.footer} receipt={p.receipt} options={p.options} method={p.receipt.method} />
                </div>
            ))}
        </>
    );
}
