import { Link } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { ArrowRightIcon } from '@/components/icons';
import { Button } from '@/components/ui/button';
import { cn } from '@/lib/utils';

export type SlideView = { id: number; image_url: string; builtin: boolean; title: string; text: string | null; button_label: string | null; href: string | null; target?: number | null };
export type BannerOptions = { rotate: boolean; pause: boolean; interval: number };

const DEFAULT_TITLE = 'Good Food, Good Mood!';

/** Today's banner, shown when no slide is visible: its words on the first graphic. */
export const fallbackSlide = (href: string | null): SlideView => ({ id: 0, image_url: '/images/banners/good-food.png', builtin: true, title: DEFAULT_TITLE, text: 'Delicious meals, delivered with love.', button_label: 'View Menu', href });

/**
 * One slide: the graphic on the right, the words drawn here on the left. The banner keeps its light face in dark mode too, because the graphics are light only,
 * so colours are the palette's, not the theme's. An uploaded picture gets the cream gradient behind the words, so any photo keeps a calm left side.
 */
export function SlideFace({ slide, preview = false, compact = false, onGo }: { slide: SlideView; preview?: boolean; compact?: boolean; onGo?: (target: number) => void }) {
    const accent = slide.title === DEFAULT_TITLE;
    const button = slide.button_label && (
        <>
            {slide.button_label} <ArrowRightIcon />
        </>
    );

    return (
        <div className={cn('relative flex flex-col items-start justify-start overflow-hidden bg-[#FCEFE3] bg-[image:linear-gradient(101deg,#FCEFE2_0%,#FBF1E6_45%,#F7E5D3_100%)] text-neutral-950', compact ? 'h-[148px] gap-2 pt-4 pl-4 md:h-[200px] md:gap-3 md:pt-8 md:pl-8' : 'h-[253px] gap-3 pt-10 pl-8')}>
            {slide.image_url && <img src={slide.image_url} alt="" className={cn('absolute inset-0 size-full object-cover object-right', !compact && 'hidden md:block')} />}
            {/* Guest QR menu on a phone: the picture shows too, faded under the words so the title stays readable. */}
            {compact && slide.image_url && <div className="absolute inset-y-0 left-0 w-4/5 md:hidden" style={{ backgroundImage: 'linear-gradient(to right, #FCEFE3 0, #FCEFE3 45%, rgb(252 239 227 / .7) 70%, rgb(252 239 227 / 0) 100%)' }} />}
            {/* Solid under the words (a 400px title plus the padding), then fading out: any photo keeps a calm left side. */}
            {!slide.builtin && <div className="absolute inset-y-0 left-0 hidden w-[600px] md:block" style={{ backgroundImage: 'linear-gradient(to right, #FCEFE3 0, #FCEFE3 440px, rgb(252 239 227 / .75) 500px, rgb(252 239 227 / 0) 600px)' }} />}
            <h2 className={cn('relative line-clamp-2 max-w-[400px] pr-8 break-words md:pr-0', compact ? 'text-h3' : 'text-display max-md:text-[32px]/[38px]')}>
                {accent ? (
                    <>
                        Good Food,
                        <br />
                        Good <span className="text-maple-700">Mood!</span>
                    </>
                ) : (
                    slide.title
                )}
            </h2>
            {slide.text && <p className="relative line-clamp-2 max-w-[420px] pr-8 text-body-lg md:pr-0">{slide.text}</p>}
            {button &&
                (onGo ? (
                    slide.target != null && (
                        <Button type="button" className="relative max-md:min-h-10" onClick={() => onGo(slide.target!)}>
                            {button}
                        </Button>
                    )
                ) : preview || !slide.href ? (
                    <Button type="button" tabIndex={-1} className="relative">
                        {button}
                    </Button>
                ) : (
                    <Button asChild className="relative">
                        <Link href={slide.href}>{button}</Link>
                    </Button>
                ))}
        </div>
    );
}

/** The guest menu banner. Slides share one grid cell, so the height never changes between them. */
export function BannerCarousel({ slides, options, compact = false, onGo }: { slides: SlideView[]; options: BannerOptions; compact?: boolean; onGo?: (target: number) => void }) {
    const swipe = useRef(0);
    const [current, setCurrent] = useState(0);
    const [hovered, setHovered] = useState(false);
    const [focused, setFocused] = useState(false);
    const [hidden, setHidden] = useState(() => document.hidden);
    const [reduced, setReduced] = useState(() => window.matchMedia('(prefers-reduced-motion: reduce)').matches);
    const n = slides.length;
    const at = Math.min(current, n - 1);
    const paused = (options.pause && hovered) || focused;
    const auto = options.rotate && n > 1 && !reduced && !hidden && !paused;

    useEffect(() => {
        const media = window.matchMedia('(prefers-reduced-motion: reduce)');
        const motion = () => setReduced(media.matches);
        const visible = () => setHidden(document.hidden);
        media.addEventListener('change', motion);
        document.addEventListener('visibilitychange', visible);

        return () => {
            media.removeEventListener('change', motion);
            document.removeEventListener('visibilitychange', visible);
        };
    }, []);
    // Keyed on the slide too, so choosing a dot starts a full interval.
    useEffect(() => {
        if (!auto) return;
        const t = setTimeout(() => setCurrent((at + 1) % n), options.interval * 1000);

        return () => clearTimeout(t);
    }, [auto, at, n, options.interval]);

    return (
        <section
            aria-roledescription="carousel"
            aria-label="Promotions"
            data-slot="banner"
            className="relative touch-pan-y overflow-hidden rounded-xl"
            onTouchStart={(e) => (swipe.current = e.touches[0].clientX)}
            onTouchEnd={(e) => {
                const dx = e.changedTouches[0].clientX - swipe.current;
                if (n > 1 && Math.abs(dx) > 40) setCurrent((at + (dx < 0 ? 1 : n - 1)) % n);
            }}
            onMouseEnter={() => setHovered(true)}
            onMouseLeave={() => setHovered(false)}
            onFocus={(e) => e.target.matches(':focus-visible') && setFocused(true)} // keyboard focus holds the slide; a mouse click on a dot does not
            onBlur={(e) => !e.currentTarget.contains(e.relatedTarget) && setFocused(false)}
        >
            <div className="grid" aria-live={auto ? 'off' : 'polite'}>
                {slides.map((s, k) => (
                    <div
                        key={s.id}
                        role="group"
                        aria-roledescription="slide"
                        aria-label={`${k + 1} of ${n}`}
                        aria-hidden={k !== at}
                        inert={k !== at}
                        className={cn('col-start-1 row-start-1 transition-opacity duration-500 motion-reduce:transition-none', k === at ? 'opacity-100' : 'pointer-events-none opacity-0')}
                    >
                        <SlideFace slide={s} compact={compact} onGo={onGo} />
                    </div>
                ))}
            </div>
            {n > 1 && (
                <div className="absolute right-3 bottom-1.5 z-10 flex md:right-auto md:bottom-3 md:left-[calc(2rem+208px)]">
                    {slides.map((s, k) => (
                        <button
                            key={s.id}
                            type="button"
                            aria-label={`Show slide ${k + 1}: ${s.title}`}
                            aria-current={k === at}
                            onClick={() => setCurrent(k)}
                            className="group grid size-6 place-items-center rounded-full outline-none focus-visible:ring-3 focus-visible:ring-ring/30"
                        >
                            <span className={cn('size-2 rounded-full transition-colors', k === at ? 'bg-maple-700' : 'bg-maple-700/30 group-hover:bg-maple-700/60')} />
                        </button>
                    ))}
                </div>
            )}
        </section>
    );
}
