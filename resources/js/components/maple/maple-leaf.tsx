/** Decorative maple leaf from the design kit (aria-hidden, never interactive): flat brand red, or the warm maple-leaf gradient. */
export function MapleLeaf({ className, gradient }: { className: string; gradient?: boolean }) {
    return (
        <svg viewBox="0 0 100 100" aria-hidden className={className + ' pointer-events-none'}>
            {gradient && (
                <linearGradient id="maple-leaf-gradient" x1="0" y1="0" x2="1" y2="1">
                    <stop offset="0" stopColor="#F0A040" />
                    <stop offset=".55" stopColor="#D4512B" />
                    <stop offset="1" stopColor="#932C15" />
                </linearGradient>
            )}
            <path fill={gradient ? 'url(#maple-leaf-gradient)' : '#D4512B'} d="M50 4 58 24 70 18 66 40 86 30 80 46 96 50 78 62 84 72 60 70 56 82 52 82 52 96 48 96 48 82 44 82 40 70 16 72 22 62 4 50 20 46 14 30 34 40 30 18 42 24Z" />
        </svg>
    );
}
