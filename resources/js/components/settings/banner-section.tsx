import { router } from '@inertiajs/react';
import { useEffect, useLayoutEffect, useRef, useState } from 'react';
import { EditIcon, MenuIcon, PlusIcon } from '@/components/icons';
import { fallbackSlide, SlideFace, type SlideView } from '@/components/banner/banner-view';
import { IconButton } from '@/components/maple/icon-button';
import { BannerSlideSheet, targetLabel, type AdminSlide, type BannerData } from '@/components/settings/banner-slide-sheet';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Field } from '@/components/ui/field';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Switch } from '@/components/ui/switch';
import { cn } from '@/lib/utils';

const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
const day = (iso: string) => `${Number(iso.slice(8))} ${MONTHS[Number(iso.slice(5, 7)) - 1]}`;

/** "Always", "24 Dec", "7–13 Dec", "28 Dec – 3 Jan", "From 7 Dec" or "Until 13 Dec". */
function shown(s: AdminSlide) {
    const [a, b] = [s.starts_on, s.ends_on];
    if (!a && !b) return 'Always';
    if (!a || !b) return a ? `From ${day(a)}` : `Until ${day(b!)}`;
    if (a === b) return day(a);

    return a.slice(0, 7) === b.slice(0, 7) ? `${Number(a.slice(8))}–${day(b)}` : `${day(a)} – ${day(b)}`;
}

const TONE = { Active: 'success', Scheduled: 'info', Ended: 'neutral', Off: 'neutral' } as const;
const PREVIEW_W = 727; // the banner's width the preview is drawn at, then scaled down to fit its box

/** The first visible slide as the QR menu draws it, scaled to the box it sits in. */
function Preview({ slide }: { slide: SlideView }) {
    const box = useRef<HTMLDivElement>(null);
    const [scale, setScale] = useState(0.715);
    useLayoutEffect(() => {
        const el = box.current!;
        const fit = () => setScale(el.clientWidth / PREVIEW_W);
        fit();
        const ro = new ResizeObserver(fit);
        ro.observe(el);

        return () => ro.disconnect();
    }, []);

    return (
        <div ref={box} aria-hidden="true" className="w-full shrink-0 overflow-hidden rounded-xl lg:w-[520px]" style={{ height: 253 * scale }}>
            <div className="origin-top-left" style={{ width: PREVIEW_W, transform: `scale(${scale})` }}>
                <SlideFace slide={slide} preview />
            </div>
        </div>
    );
}

/** Promotions > Banner: live preview with its switches, the sortable slide list and the edit panel. */
export function BannerSection({ data }: { data: BannerData }) {
    const [slides, setSlides] = useState(data.slides);
    const [editing, setEditing] = useState<AdminSlide | 'new' | null>(null);
    const [dragging, setDragging] = useState<number | null>(null);
    const [focusId, setFocusId] = useState<number | null>(null);
    const [said, setSaid] = useState('');
    useEffect(() => setSlides(data.slides), [data.slides]);
    // After a keyboard move the handle must keep focus; it is the same element, but a browser may drop focus on a moved node.
    useEffect(() => {
        focusId !== null && document.querySelector<HTMLElement>(`[data-handle="${focusId}"]`)?.focus();
    }, [focusId, slides]);

    const visible = slides.filter((s) => s.status === 'Active');
    const first = visible[0];
    const toView = (s: AdminSlide): SlideView => ({ id: s.id, image_url: s.image_url, builtin: !!s.builtin, title: s.title, text: s.text, button_label: s.target_type === 'none' ? null : s.button_label, href: null });
    const { options } = data;
    const save = (patch: Partial<typeof options>) => router.put('/settings/banner/options', patch, { preserveScroll: true, preserveState: true });

    const move = (from: number, to: number) => {
        if (to < 0 || to >= slides.length || from === to) return;
        const next = [...slides];
        next.splice(to, 0, next.splice(from, 1)[0]);
        setSlides(next);
        setSaid(`Moved ${next[to].title} to position ${to + 1} of ${next.length}`);
        router.put('/settings/banner/slides/order', { ids: next.map((s) => s.id) }, { preserveScroll: true, preserveState: true, onError: () => setSlides(data.slides) });
    };

    return (
        <div className="flex min-w-0 flex-1 flex-col gap-5 rounded-xl bg-card p-6 shadow-e1">
            <div className="flex items-center gap-3">
                <div className="flex min-w-0 flex-1 flex-col gap-0.5">
                    <h2 className="text-h3">Menu banner</h2>
                    <p className="max-w-[34rem] text-caption text-muted-foreground">Shown on top of the QR menu: promos and reminders for guests. Up to {data.limit} slides.</p>
                </div>
                <Button type="button" disabled={slides.length >= data.limit} onClick={() => setEditing('new')}>
                    <PlusIcon /> Add slide
                </Button>
            </div>

            <div className="flex flex-col items-center gap-5 rounded-2xl bg-secondary p-4 lg:flex-row">
                <Preview slide={first ? toView(first) : fallbackSlide(null)} />
                <div className="flex w-full min-w-0 flex-1 flex-col gap-3">
                    <span className="mb-[3px] text-caption text-muted-foreground">{first ? `Live preview · slide 1 of ${visible.length} active` : 'Live preview · no slide is active, the QR menu shows none'}</span>
                    <Switch size="sm" className="mr-[11px]" label="Rotate automatically" description={`Next slide every ${options.interval} seconds`} checked={options.rotate} onCheckedChange={(rotate) => save({ rotate })} />
                    <Switch size="sm" className="mr-[11px]" label="Pause on hover" description="Stops while the pointer is on the banner" checked={options.pause} onCheckedChange={(pause) => save({ pause })} />
                    <Field id="banner-interval" label="Interval">
                        <Select value={String(options.interval)} onValueChange={(v) => save({ interval: Number(v) })}>
                            <SelectTrigger id="banner-interval">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                {data.intervals.map((n) => (
                                    <SelectItem key={n} value={String(n)}>
                                        {n} seconds
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </Field>
                </div>
            </div>

            <div className="overflow-x-auto rounded-xl border border-border">
                <ul aria-label="Slides" className={cn('text-body', slides.length > 0 && 'min-w-[760px]')}>
                    {slides.length > 0 && (
                        <li aria-hidden="true" className="grid h-[39px] grid-cols-[56px_1fr_190px_150px_100px_40px] xl:grid-cols-[36px_1fr_190px_150px_100px_40px] items-center bg-muted px-4 text-overline font-medium text-muted-foreground">
                            <span />
                            <span>Slide</span>
                            <span>Button</span>
                            <span>Shown</span>
                            <span>Status</span>
                            <span />
                        </li>
                    )}
                    {slides.map((s, k) => {
                        const label = targetLabel(s, data);
                        return (
                            <li
                                key={s.id}
                                onDragOver={(e) => dragging !== null && e.preventDefault()}
                                onDrop={(e) => {
                                    e.preventDefault();
                                    dragging !== null && move(slides.findIndex((x) => x.id === dragging), k);
                                    setDragging(null);
                                }}
                                className={cn('grid h-16 grid-cols-[56px_1fr_190px_150px_100px_40px] xl:grid-cols-[36px_1fr_190px_150px_100px_40px] items-center border-t border-border bg-card px-4 pb-0.5 hover:bg-secondary', dragging === s.id && 'opacity-50')}
                            >
                                <span className="flex items-center gap-1 text-caption text-muted-foreground">
                                    <button
                                        type="button"
                                        draggable
                                        data-handle={s.id}
                                        aria-label={`Move ${s.title}, position ${k + 1} of ${slides.length}. Press arrow up or down to move.`}
                                        onFocus={() => setFocusId(s.id)}
                                        onBlur={() => setFocusId(null)}
                                        onDragStart={(e) => {
                                            setDragging(s.id);
                                            e.dataTransfer.setData('text/plain', String(s.id));
                                            e.dataTransfer.setDragImage(e.currentTarget.closest('li')!, 0, 0);
                                        }}
                                        onDragEnd={() => setDragging(null)}
                                        onKeyDown={(e) => {
                                            if (e.key !== 'ArrowUp' && e.key !== 'ArrowDown') return;
                                            e.preventDefault();
                                            move(k, k + (e.key === 'ArrowUp' ? -1 : 1));
                                        }}
                                        className="relative cursor-grab rounded-xs text-subtle-foreground outline-none focus-visible:ring-3 focus-visible:ring-ring/30 active:cursor-grabbing"
                                    >
                                        <MenuIcon size={14} />
                                    </button>
                                    {k + 1}
                                </span>
                                <div className="flex min-w-0 items-center gap-3">
                                    <img src={s.image_url} alt="" className="h-11 w-[72px] shrink-0 rounded-md object-cover object-right" />
                                    <div className="flex min-w-0 flex-col">
                                        <span className="truncate text-body-strong">{s.title}</span>
                                        <span className="line-clamp-2 text-caption text-muted-foreground">{s.text}</span>
                                    </div>
                                </div>
                                <span className="truncate pr-3 text-subtle-foreground">{s.target_type === 'none' || !s.button_label ? 'No button' : `${s.button_label} → ${label.replace(/^(POS Menu|Bundles) · /, '')}`}</span>
                                <span>{shown(s)}</span>
                                <span>
                                    <Badge tone={TONE[s.status]}>{s.status}</Badge>
                                </span>
                                <span className="flex justify-end">
                                    <IconButton variant="ghost" size="sm" className="text-muted-foreground" aria-label={`Edit ${s.title}`} icon={<EditIcon />} onClick={() => setEditing(s)} />
                                </span>
                            </li>
                        );
                    })}
                    {slides.length === 0 && <li className="border-t border-border px-4 py-6 text-center text-body text-muted-foreground">No slides yet. The QR menu shows no banner until you add a slide.</li>}
                </ul>
            </div>
            <span role="status" className="sr-only">
                {said}
            </span>
            <p className="text-caption text-muted-foreground">Slides outside their dates hide themselves. Image 1600 × 520 px or larger; the left side stays clear for the text.</p>

            {editing && <BannerSlideSheet key={editing === 'new' ? 'new' : editing.id} slide={editing === 'new' ? null : editing} data={data} position={editing === 'new' ? slides.length + 1 : slides.findIndex((s) => s.id === editing.id) + 1} onClose={() => setEditing(null)} />}
        </div>
    );
}
