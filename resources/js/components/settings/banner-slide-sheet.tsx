import { router, useForm } from '@inertiajs/react';
import { useMemo, useState } from 'react';
import { CheckIcon, TrashIcon } from '@/components/icons';
import { ImageUpload } from '@/components/maple/image-upload';
import { PosSheet } from '@/components/pos/pos-panel';
import { Button } from '@/components/ui/button';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Switch } from '@/components/ui/switch';
import { cn } from '@/lib/utils';

export type AdminSlide = {
    id: number;
    builtin: string | null;
    image_url: string;
    title: string;
    text: string | null;
    button_label: string | null;
    target_type: 'pos' | 'category' | 'bundles' | 'none';
    target_id: number | null;
    starts_on: string | null;
    ends_on: string | null;
    is_active: boolean;
    status: 'Active' | 'Scheduled' | 'Ended' | 'Off';
};
export type BannerData = {
    slides: AdminSlide[];
    options: { rotate: boolean; pause: boolean; interval: number };
    categories: { id: number; name: string }[];
    bundles: { id: number; name: string }[];
    builtins: { name: string; label: string; url: string }[];
    limit: number;
    intervals: number[];
    default_title: string;
};

/** A target as the select holds it: "pos", "category:3", "bundles", "bundles:7" or "none". */
export const targetValue = (s: Pick<AdminSlide, 'target_type' | 'target_id'>) => (s.target_id ? `${s.target_type}:${s.target_id}` : s.target_type);

export function targetLabel(s: Pick<AdminSlide, 'target_type' | 'target_id'>, data: Pick<BannerData, 'categories' | 'bundles'>) {
    if (s.target_type === 'none') return 'No button';
    if (s.target_type === 'pos') return 'POS Menu';
    if (s.target_type === 'bundles') return s.target_id ? `Bundles · ${data.bundles.find((b) => b.id === s.target_id)?.name ?? 'unavailable'}` : 'Bundles';
    const name = data.categories.find((c) => c.id === s.target_id)?.name;

    return name ? `POS Menu · ${name}` : 'POS Menu';
}

/** Side panel to add or edit one slide. The graphic is a ready-made one or an upload; the words are drawn by the dashboard, never part of the image. */
export function BannerSlideSheet({ slide, data, position, onClose }: { slide: AdminSlide | null; data: BannerData; position: number; onClose: () => void }) {
    const form = useForm({
        title: slide?.title ?? '',
        text: slide?.text ?? '',
        button_label: slide?.button_label ?? '',
        target: slide ? targetValue(slide) : 'pos',
        starts_on: slide?.starts_on ?? '',
        ends_on: slide?.ends_on ?? '',
        is_active: slide?.is_active ?? true,
        builtin: null as string | null,
        image: null as File | null,
    });
    const { data: v, setData } = form;
    const err = form.errors as Record<string, string>;
    const [cleared, setCleared] = useState(false);
    const [deleting, setDeleting] = useState(false);
    const fileUrl = useMemo(() => (v.image ? URL.createObjectURL(v.image) : null), [v.image]);
    const preview = fileUrl ?? data.builtins.find((b) => b.name === v.builtin)?.url ?? (cleared ? undefined : slide?.image_url);
    const targets = [
        { value: 'pos', label: 'POS Menu' },
        ...data.categories.map((c) => ({ value: `category:${c.id}`, label: `POS Menu · ${c.name}` })),
        { value: 'bundles', label: 'Bundles' },
        ...data.bundles.map((b) => ({ value: `bundles:${b.id}`, label: `Bundles · ${b.name}` })),
        { value: 'none', label: 'No button' },
    ];
    // A target that is no longer on offer stays selectable so the slide can be saved as it is; the dashboard sends that button to the POS.
    slide && !targets.some((t) => t.value === form.data.target) && targets.push({ value: v.target, label: `${targetLabel(slide, data)} (unavailable)` });

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        if (!v.image && !v.builtin && (!slide || cleared)) return form.setError('image', 'Choose a ready-made graphic or upload an image.');
        const [type, id] = v.target.split(':');
        form.transform(({ target, ...d }) => ({
            ...d,
            ...(slide && { _method: 'put' }),
            target_type: type,
            target_id: id ? Number(id) : null,
            button_label: type === 'none' ? null : d.button_label,
        }));
        form.post(slide ? `/settings/banner/slides/${slide.id}` : '/settings/banner/slides', { preserveScroll: true, forceFormData: !!v.image, onSuccess: onClose });
    };

    return (
        <PosSheet open onOpenChange={(o) => !o && onClose()} width={520} title={slide ? 'Edit slide' : 'Add slide'} subtitle={slide ? `Slide ${position} · ${slide.title}` : 'A promo or reminder on the Dashboard'}>
            <form className="flex flex-1 flex-col gap-4" onSubmit={submit}>
                <div className="flex flex-col gap-4">
                    <span className="text-body-strong">Image</span>
                    <ImageUpload
                        zoneClassName="h-[150px]"
                        hint="JPG, PNG or WebP, 1600 × 520 px or larger"
                        value={preview}
                        error={err.image ?? err.builtin}
                        onFile={(image) => setData((d) => ({ ...d, image, builtin: null }))}
                        onRemove={() => {
                            setData((d) => ({ ...d, image: null, builtin: null }));
                            setCleared(true);
                        }}
                    />
                </div>
                <Input label="Title" maxLength={24} value={v.title} onChange={(e) => setData('title', e.target.value)} error={err.title} />
                <Input label="Text" maxLength={70} value={v.text} onChange={(e) => setData('text', e.target.value)} error={err.text} />
                <div className="grid grid-cols-2 items-start gap-3">
                    <Input label="Button label" maxLength={16} disabled={v.target === 'none'} value={v.target === 'none' ? '' : v.button_label} onChange={(e) => setData('button_label', e.target.value)} error={err.button_label} />
                    <Field id="banner-target" label="Opens" error={err.target_id}>
                        <Select value={v.target} onValueChange={(t) => setData('target', t)}>
                            <SelectTrigger id="banner-target">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                {targets.map((t) => (
                                    <SelectItem key={t.value} value={t.value}>
                                        {t.label}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </Field>
                </div>
                <div className="grid grid-cols-2 items-start gap-3">
                    <Input label="Show from" type="date" value={v.starts_on} onChange={(e) => setData('starts_on', e.target.value)} error={err.starts_on} />
                    <Input label="Until" type="date" min={v.starts_on || undefined} value={v.ends_on} onChange={(e) => setData('ends_on', e.target.value)} error={err.ends_on && 'Choose a day after the first day'} />
                </div>
                <div className="flex items-center gap-3 rounded-lg border border-border px-4 py-3">
                    <div className="flex min-w-0 flex-1 flex-col">
                        <label htmlFor="banner-active" className="text-body-strong">
                            Active
                        </label>
                        <span className="text-caption text-muted-foreground">Off: kept in the list but never shown</span>
                    </div>
                    <Switch id="banner-active" checked={v.is_active} onCheckedChange={(c) => setData('is_active', c)} />
                </div>
                <div role="group" aria-label="Ready-made graphics" className="flex flex-col gap-2">
                    <span className="text-body-strong">Or use a ready-made graphic</span>
                    <div className="flex flex-wrap gap-2">
                        {data.builtins.map((b) => (
                            <button
                                key={b.name}
                                type="button"
                                aria-label={b.label}
                                aria-pressed={v.builtin === b.name}
                                onClick={() => setData((d) => ({ ...d, builtin: b.name, image: null }))}
                                className={cn('h-[36px] w-[110px] overflow-hidden rounded-md outline-none focus-visible:ring-3 focus-visible:ring-ring/30', v.builtin === b.name ? 'ring-2 ring-primary' : 'ring-1 ring-border hover:ring-maple-200')}
                            >
                                <img src={b.url} alt="" className="size-full object-cover object-right" />
                            </button>
                        ))}
                    </div>
                </div>
                <div className="mt-auto flex flex-wrap items-center gap-2.5 pt-3">
                    {slide && (
                        <Button
                            type="button"
                            variant="ghost"
                            loading={deleting}
                            onClick={() => confirm(`Delete the slide "${slide.title}"?`) && router.delete(`/settings/banner/slides/${slide.id}`, { preserveScroll: true, onStart: () => setDeleting(true), onFinish: () => setDeleting(false), onSuccess: onClose })}
                        >
                            <TrashIcon /> Delete slide
                        </Button>
                    )}
                    <span className="flex-1" />
                    <Button type="button" variant="secondary" onClick={onClose}>
                        Cancel
                    </Button>
                    <Button type="submit" loading={form.processing}>
                        <CheckIcon /> Save slide
                    </Button>
                </div>
            </form>
        </PosSheet>
    );
}
