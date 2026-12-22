// Adapted from 21st.dev "Not Found Spotlight" (karaui): https://21st.dev/@my/components/not-found-spotlight
// Same structure and behavior (a cursor-following spotlight reveals the code out of a dim layer), in Maple's palette.
// The spotlight follows the cursor through CSS variables, so no animation library is needed.
import { useRef, useSyncExternalStore } from 'react';
import type { ReactNode } from 'react';
import { cn } from '@/lib/utils';

export type NotFoundProps = { className?: string; code?: string; title?: string; description?: string; actions?: ReactNode };

export const NOT_FOUND_DEFAULTS = {
    code: '404',
    title: 'Page not found',
    description: 'The page you are looking for moved, vanished, or never existed.',
};

const HOVER = '(hover: hover) and (pointer: fine)';
const REDUCE = '(prefers-reduced-motion: reduce)';
const subscribe = (cb: () => void) => {
    const qs = [matchMedia(HOVER), matchMedia(REDUCE)];
    qs.forEach((q) => q.addEventListener('change', cb));
    return () => qs.forEach((q) => q.removeEventListener('change', cb));
};
/** The spotlight runs only with a mouse and without reduced motion; touch screens get the bright code at once. */
const useSpotlight = () => useSyncExternalStore(subscribe, () => matchMedia(HOVER).matches && !matchMedia(REDUCE).matches, () => false);

export function NotFoundSpotlight({ className, code = NOT_FOUND_DEFAULTS.code, title = NOT_FOUND_DEFAULTS.title, description = NOT_FOUND_DEFAULTS.description, actions }: NotFoundProps) {
    const ref = useRef<HTMLDivElement>(null);
    const enabled = useSpotlight();

    const onMove = (e: React.MouseEvent<HTMLDivElement>) => {
        const el = ref.current;
        if (!el || !enabled) return;
        const r = el.getBoundingClientRect();
        el.style.setProperty('--mx', `${((e.clientX - r.left) / r.width) * 100}%`);
        el.style.setProperty('--my', `${((e.clientY - r.top) / r.height) * 100}%`);
    };
    const mask = 'radial-gradient(220px circle at var(--mx, 50%) var(--my, 50%), #000 25%, transparent 72%)';
    const digits = 'select-none font-bold leading-none tracking-tighter [font-size:clamp(5rem,22vw,10rem)]';

    return (
        <div className={cn('flex w-full max-w-xl flex-col items-center gap-6 text-center', className)}>
            <div ref={ref} onMouseMove={onMove} className="relative isolate flex aspect-[16/9] w-full items-center justify-center overflow-hidden rounded-3xl border border-maple-900 bg-maple-950">
                {/* Dim base layer. */}
                <span aria-hidden className={cn(digits, 'text-maple-50/10')}>{code}</span>
                {/* Bright layer, revealed only under the spotlight. */}
                <h1 aria-label={code} style={enabled ? { WebkitMaskImage: mask, maskImage: mask } : undefined} className={cn('absolute', digits, enabled ? 'text-maple-50' : 'text-maple-50/90')}>
                    <span aria-hidden>{code}</span>
                </h1>
            </div>
            <div className="flex flex-col items-center gap-2">
                <p className="text-h3 text-foreground">{title}</p>
                <p className="max-w-sm text-body text-muted-foreground">{description}</p>
            </div>
            {actions && <div className="flex flex-wrap items-center justify-center gap-3">{actions}</div>}
        </div>
    );
}

export default NotFoundSpotlight;
