import QRCode from 'qrcode';
import { useEffect, useState } from 'react';

/** The QR image of `value`, `width` px wide. High error correction survives scuffed table tents. */
export const qrDataUrl = (value: string, width: number) => QRCode.toDataURL(value, { width, margin: 1, errorCorrectionLevel: 'H' });

/** Renders `value` as a QR image client-side (no server round trip, nothing leaves the browser). */
export function QrCode({ value, size, className }: { value: string; size: number; className?: string }) {
    const [src, setSrc] = useState<string | null>(''); // '' = being made, null = could not be made
    useEffect(() => {
        qrDataUrl(value, size * 2).then(setSrc, () => setSrc(null)); // 2x for crisp printing
    }, [value, size]);

    return src ? <img src={src} width={size} height={size} alt="QR code" className={className} /> : <div data-qr-pending={src === '' || undefined} style={{ width: size, height: size }} className={className} />;
}
