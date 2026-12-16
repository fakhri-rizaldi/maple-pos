import { qrDataUrl } from '@/components/maple/qr-code';

const W = 1240; // A6 at 300 dpi
const H = 1748;

/** One table's tent as a PNG (A6, 300 dpi), drawn in the browser from the same QR image the tables page shows. */
export async function downloadTent(name: string, qrUrl: string): Promise<void> {
    await document.fonts.ready;
    const font = getComputedStyle(document.body).fontFamily;
    const qr = new Image();
    qr.src = await qrDataUrl(qrUrl, 760);
    await qr.decode();

    const canvas = Object.assign(document.createElement('canvas'), { width: W, height: H });
    const ctx = canvas.getContext('2d')!;
    ctx.fillStyle = '#fff';
    ctx.fillRect(0, 0, W, H);
    ctx.strokeStyle = '#a3a3a3';
    ctx.lineWidth = 4;
    ctx.setLineDash([24, 16]);
    ctx.strokeRect(2, 2, W - 4, H - 4);
    ctx.setLineDash([]);
    ctx.fillStyle = '#000';
    ctx.textAlign = 'center';
    ctx.textBaseline = 'alphabetic';

    let size = 150; // a long table name shrinks to fit
    ctx.font = `700 ${size}px ${font}`;
    while (ctx.measureText(`Table ${name}`).width > W - 200 && size > 40) ctx.font = `700 ${--size}px ${font}`;
    ctx.fillText(`Table ${name}`, W / 2, 330);
    ctx.drawImage(qr, (W - 760) / 2, 430, 760, 760);
    ctx.font = `600 62px ${font}`;
    ctx.fillText('Scan to see the menu and order', W / 2, 1330);
    ctx.font = `400 44px ${font}`;
    ctx.textAlign = 'left';
    ['1. Scan the QR code with your phone camera', '2. Pick your food and send the order', '3. Pay at the cashier when you are done'].forEach((t, i) => ctx.fillText(t, 120, 1460 + i * 72));

    const blob = await new Promise<Blob | null>((resolve) => canvas.toBlob(resolve, 'image/png'));
    if (!blob) throw new Error('The picture could not be made');
    const a = Object.assign(document.createElement('a'), { href: URL.createObjectURL(blob), download: `table-${name.replace(/[^\w-]+/g, '_')}-qr.png` });
    a.click();
    setTimeout(() => URL.revokeObjectURL(a.href), 10_000);
}
