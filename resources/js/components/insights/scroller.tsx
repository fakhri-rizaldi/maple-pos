import { useEffect, useRef, useState } from 'react';
import { ArrowRightIcon } from '@/components/icons';
import { cn } from '@/lib/utils';

/** A wide figure on a narrow screen: scrolls inside its card, says so, and can be scrolled with the keyboard. */
export function Scroller({ label, minWidth, className, children }: { label: string; minWidth: number; className?: string; children: React.ReactNode }) {
    const box = useRef<HTMLDivElement>(null);
    const [scrolls, setScrolls] = useState(false);
    useEffect(() => {
        const el = box.current!;
        const watch = new ResizeObserver(() => setScrolls(el.scrollWidth > el.clientWidth + 8));
        watch.observe(el);
        return () => watch.disconnect();
    }, []);

    return (
        <div className={cn('flex min-w-0 flex-col gap-2', className)}>
            {scrolls && (
                <p className="flex items-center gap-1 text-caption text-muted-foreground">
                    Swipe sideways to see the rest <ArrowRightIcon size={12} aria-hidden="true" />
                </p>
            )}
            <div ref={box} {...(scrolls && { role: 'region', 'aria-label': label, tabIndex: 0 })} className="relative flex min-h-0 flex-1 flex-col overflow-x-auto rounded-md outline-none focus-visible:ring-3 focus-visible:ring-ring/30">
                <div className="flex min-h-0 flex-1 flex-col" style={{ minWidth }}>
                    {children}
                </div>
            </div>
        </div>
    );
}
