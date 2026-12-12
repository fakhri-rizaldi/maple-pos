import QRCode from 'qrcode';
import { useEffect, useState } from 'react';

/** Renders `value` as a QR image client-side (no server round trip, nothing leaves the browser). */
export function QrCode({ value, size, className }: { value: string; size: number; className?: string }) {
    const [src, setSrc] = useState('');
    useEffect(() => {
        // 2x for crisp printing; high error correction survives scuffed table tents.
        QRCode.toDataURL(value, { width: size * 2, margin: 1, errorCorrectionLevel: 'H' }).then(setSrc);
    }, [value, size]);

    return src ? <img src={src} width={size} height={size} alt="QR code" className={className} /> : <div style={{ width: size, height: size }} className={className} />;
}
