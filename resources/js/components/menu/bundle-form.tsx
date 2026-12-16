import { router, useForm } from '@inertiajs/react';
import { useMemo, useState } from 'react';
import { CheckIcon, EditIcon, PlusIcon, TrashIcon } from '@/components/icons';
import { IconButton } from '@/components/maple/icon-button';
import { ImageUpload } from '@/components/maple/image-upload';
import { QuantityStepper } from '@/components/maple/quantity-stepper';
import { figures, pickPrice } from '@/components/menu/bundle-list';
import type { CatalogItem } from '@/components/menu/bundle-list';
import { PosSheet } from '@/components/pos/pos-panel';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import type { Bundle } from '@/lib/bundles';
import { formatRupiah } from '@/lib/money';
import { cn } from '@/lib/utils';

type Fixed = { menu_item_id: number; qty: number | string };
/** `category` (whose items are offered) and `open` (name, pick and upcharges showing) are for the form only. */
type Group = { name: string; pick: number; options: { menu_item_id: number; upcharge: number | string }[]; category: number; open: boolean };

const DAYS = [['Mo', 'Monday'], ['Tu', 'Tuesday'], ['We', 'Wednesday'], ['Th', 'Thursday'], ['Fr', 'Friday'], ['Sa', 'Saturday'], ['Su', 'Sunday']];
const digits = (s: string) => s.replace(/\D/g, '');

/** Side panel to add or edit a bundle: fixed items, choice groups, the live figures, when and where it is sold. */
export function BundleForm({ bundle, catalog, categories, onClose, onDelete }: { bundle: Bundle | null; catalog: CatalogItem[]; categories: { id: number; name: string }[]; onClose: () => void; onDelete: (b: Bundle) => void }) {
    const item = (id: number) => catalog.find((i) => i.id === id);
    const form = useForm({
        name: bundle?.name ?? '',
        price: bundle?.price ?? ('' as number | string),
        photo: null as File | null,
        remove_photo: false,
        days: bundle?.days ?? [1, 2, 3, 4, 5, 6, 7],
        all_day: !bundle?.starts_at,
        starts_at: bundle?.starts_at?.slice(0, 5) ?? '',
        ends_at: bundle?.ends_at?.slice(0, 5) ?? '',
        starts_on: bundle?.starts_on ?? '',
        ends_on: bundle?.ends_on ?? '',
        show_pos: bundle?.show_pos ?? true,
        show_qr: bundle?.show_qr ?? true,
        show_banner: bundle?.show_banner ?? false,
        is_active: bundle?.is_active ?? true,
        items: (bundle?.items ?? []).map((i): Fixed => ({ menu_item_id: i.menu_item_id, qty: i.qty })),
        groups: (bundle?.groups ?? []).map((g): Group => ({
            name: g.name, pick: g.pick, options: g.options.map((o) => ({ menu_item_id: o.menu_item_id, upcharge: o.upcharge })),
            category: item(g.options[0]?.menu_item_id)?.menu_category_id ?? categories[0]?.id, open: false,
        })),
    });
    const { data, setData } = form;
    const err = form.errors as Record<string, string>;
    const [adding, setAdding] = useState(false);
    const [toggling, setToggling] = useState(false);
    const preview = useMemo(() => (data.photo ? URL.createObjectURL(data.photo) : data.remove_photo ? undefined : bundle?.photo_url ?? undefined), [data.photo, data.remove_photo, bundle]);
    const price = Number(data.price) || 0;
    const f = figures(data, price, catalog);
    const setItem = (n: number, patch: Partial<Fixed>) => setData('items', data.items.map((x, i) => (i === n ? { ...x, ...patch } : x)));
    const setGroup = (n: number, patch: Partial<Group>) => setData('groups', data.groups.map((x, i) => (i === n ? { ...x, ...patch } : x)));
    const free = catalog.filter((i) => !i.archived && !data.items.some((x) => x.menu_item_id === i.id));
    // Errors of a part without its own place below still show, above the buttons.
    const rest = Object.entries(err).filter(([k]) => !['name', 'price', 'photo', 'starts_at', 'ends_at', 'starts_on', 'ends_on', 'days', 'items'].includes(k) && !/^groups\.\d+\.(name|options)$/.test(k));

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        // Multipart drops empty lists, so they travel as ''; a file needs POST with _method=put.
        form.transform(({ all_day, ...d }) => ({
            ...d,
            ...(bundle && { _method: 'put' }),
            starts_at: all_day ? null : d.starts_at,
            ends_at: all_day ? null : d.ends_at,
            items: d.items.length ? d.items : '',
            groups: d.groups.length ? d.groups.map((g) => ({ name: g.name, pick: g.pick, options: g.options.length ? g.options : '' })) : '',
        }));
        form.post(bundle ? `/bundles/${bundle.id}` : '/bundles', {
            preserveScroll: true, forceFormData: !!data.photo, onSuccess: onClose,
            // Open the groups with a problem, so the message has its field next to it.
            onError: (e) => setData('groups', data.groups.map((g, i) => ({ ...g, open: g.open || Object.keys(e).some((k) => k.startsWith(`groups.${i}.`)) }))),
        });
    };

    return (
        <PosSheet open onOpenChange={(o) => !o && onClose()} width={600} title={bundle ? 'Edit bundle' : 'Add bundle'} subtitle={bundle ? `${bundle.name} · Bundles` : 'Items sold together at one price'}>
            <form className="flex flex-1 flex-col gap-3.5" onSubmit={submit}>
                <div className="grid grid-cols-[1fr_150px] items-start gap-3">
                    <Input label="Bundle name" placeholder="e.g. Game Night for 2" maxLength={255} value={data.name} onChange={(e) => setData('name', e.target.value)} error={err.name} />
                    <Input label="Bundle price" inputMode="numeric" placeholder="Rp 0" value={price ? formatRupiah(price) : ''} onChange={(e) => setData('price', digits(e.target.value))} error={err.price} />
                </div>

                <span className="text-body-strong">Fixed items</span>
                {data.items.length > 0 && (
                    <ul className="flex flex-col rounded-md border border-border px-3.5">
                        {data.items.map((x, n) => {
                            const i = item(x.menu_item_id);
                            return (
                                <li key={x.menu_item_id} className="flex items-center gap-2.5 border-t border-border py-2.5 first:border-t-0">
                                    <label className="flex shrink-0 items-center text-body-strong text-link">
                                        <input aria-label={`Quantity of ${i?.name}`} inputMode="numeric" value={x.qty} size={2} onFocus={(e) => e.target.select()}
                                            onChange={(e) => setItem(n, { qty: digits(e.target.value).slice(0, 2) })} onBlur={() => setItem(n, { qty: Math.min(20, Number(x.qty) || 1) })}
                                            className="field-sizing-content min-w-[0.6ch] rounded-xs bg-transparent text-right outline-none hover:bg-accent focus-visible:ring-3 focus-visible:ring-ring/30" />x
                                    </label>
                                    <span className="min-w-0 flex-1 truncate text-body">{i?.name}{i?.archived && <span className="text-destructive"> · archived, remove it</span>}</span>
                                    <span className="text-caption text-muted-foreground tabular-nums">{formatRupiah(i?.price ?? 0)}</span>
                                    <button type="button" aria-label={`Remove ${i?.name}`} onClick={() => setData('items', data.items.filter((_, k) => k !== n))} className="-m-3 grid place-items-center rounded-sm p-3 text-muted-foreground outline-none hover:text-destructive focus-visible:ring-3 focus-visible:ring-ring/30"><TrashIcon size={14} /></button>
                                </li>
                            );
                        })}
                    </ul>
                )}
                {adding && (
                    <Select open onOpenChange={(o) => !o && setAdding(false)} value="" onValueChange={(v) => { setData('items', [...data.items, { menu_item_id: Number(v), qty: 1 }]); setAdding(false); }}>
                        <SelectTrigger aria-label="Item to add"><SelectValue placeholder="Choose an item" /></SelectTrigger>
                        <SelectContent>{free.map((i) => <SelectItem key={i.id} value={String(i.id)}>{i.name}</SelectItem>)}</SelectContent>
                    </Select>
                )}
                {err.items && <span role="alert" className="text-caption text-destructive">{err.items}</span>}
                <Button type="button" variant="ghost" size="sm" className="self-start" disabled={free.length === 0} onClick={() => setAdding(true)}><PlusIcon /> Add item</Button>

                {data.groups.map((g, n) => {
                    const offered = [...g.options.map((o) => item(o.menu_item_id)!), ...catalog.filter((i) => !i.archived && i.menu_category_id === g.category && !g.options.some((o) => o.menu_item_id === i.id))];
                    return (
                        <section key={n} aria-label={`Choice group ${g.name}`} className="flex flex-col gap-2.5 rounded-md bg-secondary p-3.5">
                            <div className="flex flex-wrap items-center gap-x-2">
                                <span className="flex min-w-0 flex-1 items-center gap-1.5 text-body-strong max-sm:basis-full">
                                    <span className="truncate">Choice: {g.name || 'new group'} · guest picks {g.pick}</span>
                                    <IconButton variant="ghost" size="sm" className="-my-1 text-muted-foreground [&_svg]:size-3.5" aria-expanded={g.open} aria-label={`Edit choice group ${g.name}`} icon={<EditIcon />} onClick={() => setGroup(n, { open: !g.open })} />
                                </span>
                                {g.options.length > 0 && <span className="text-right text-caption text-muted-foreground">normal price counted as {formatRupiah(pickPrice(g, catalog))} each</span>}
                            </div>
                            {g.open && (
                                <div className="flex flex-wrap items-end gap-3">
                                    <div className="min-w-[140px] flex-1"><Input label="Group name" placeholder="e.g. Drinks" maxLength={100} value={g.name} onChange={(e) => setGroup(n, { name: e.target.value })} error={err[`groups.${n}.name`] && 'Name the group'} /></div>
                                    <div className="flex flex-col gap-1.5">
                                        <span className="text-body-strong">Guest picks</span>
                                        <QuantityStepper size="md" className="bg-card" value={g.pick} min={1} max={10} itemLabel="pick" onChange={(pick) => setGroup(n, { pick })} />
                                    </div>
                                    <div className="flex w-[140px] flex-col gap-1.5">
                                        <span className="text-body-strong">Show items of</span>
                                        <Select value={String(g.category)} onValueChange={(v) => setGroup(n, { category: Number(v) })}>
                                            <SelectTrigger aria-label="Show items of"><SelectValue /></SelectTrigger>
                                            <SelectContent>{categories.map((c) => <SelectItem key={c.id} value={String(c.id)}>{c.name}</SelectItem>)}</SelectContent>
                                        </Select>
                                    </div>
                                </div>
                            )}
                            <div className="flex flex-wrap gap-x-1.5 gap-y-2.5">
                                {offered.map((i) => {
                                    const o = g.options.find((x) => x.menu_item_id === i.id);
                                    return (
                                        <button key={i.id} type="button" aria-pressed={!!o}
                                            onClick={() => setGroup(n, { options: o ? g.options.filter((x) => x !== o) : [...g.options, { menu_item_id: i.id, upcharge: 0 }] })}
                                            className={cn('flex h-8 items-center gap-1.5 rounded-full border px-3 text-body-sm outline-none focus-visible:ring-3 focus-visible:ring-ring/30', o ? 'border-primary bg-accent text-link' : 'border-border bg-card hover:bg-accent')}>
                                            {o && <CheckIcon size={12} />}{i.name}{!!Number(o?.upcharge) && ` +${formatRupiah(Number(o!.upcharge))}`}{i.archived && ' · archived'}
                                        </button>
                                    );
                                })}
                            </div>
                            {err[`groups.${n}.options`] && <span role="alert" className="text-caption text-destructive">Choose at least one option</span>}
                            {g.open && (
                                <>
                                    {g.options.length > 0 && <span className="text-body-strong">Upcharge per option</span>}
                                    {g.options.map((o) => (
                                        <label key={o.menu_item_id} className="flex items-center gap-3 text-body">
                                            <span className="min-w-0 flex-1 truncate">{item(o.menu_item_id)?.name}</span>
                                            <Input size="sm" className="w-[120px]" aria-label={`Upcharge for ${item(o.menu_item_id)?.name}`} inputMode="numeric" placeholder="Rp 0" value={Number(o.upcharge) ? formatRupiah(Number(o.upcharge)) : ''}
                                                onChange={(e) => setGroup(n, { options: g.options.map((x) => (x === o ? { ...x, upcharge: Number(digits(e.target.value)) } : x)) })} />
                                        </label>
                                    ))}
                                    <Button type="button" variant="ghost" size="sm" className="self-start" onClick={() => setData('groups', data.groups.filter((_, k) => k !== n))}><TrashIcon /> Remove group</Button>
                                </>
                            )}
                        </section>
                    );
                })}
                <Button type="button" variant="ghost" size="sm" className="self-start" onClick={() => setData('groups', [...data.groups, { name: '', pick: 1, options: [], category: categories[0]?.id, open: true }])}><PlusIcon /> Add choice group</Button>

                <dl className="grid grid-cols-2 gap-2.5 rounded-md border border-border p-3.5 sm:grid-cols-4">
                    <Figure label="Normal price" value={formatRupiah(f.normal)} />
                    <Figure label="Guest saves" value={f.saves > 0 ? `${formatRupiah(f.saves)} · ${Math.round((f.saves / f.normal) * 100)}%` : '—'} className={f.saves > 0 ? 'text-success' : undefined} />
                    <Figure label="Cost (HPP)" value={f.cost === null ? '—' : formatRupiah(f.cost)} />
                    <Figure label="Margin" value={f.margin === null ? '—' : `${f.margin}%`} className={f.margin === null ? undefined : f.margin < 0 ? 'text-destructive' : 'text-success'} />
                </dl>

                <div className="flex flex-wrap items-end justify-between gap-3">
                    <div role="group" aria-label="Available on" className="flex flex-col gap-1.5">
                        <span className="text-body-strong">Available on</span>
                        <div className="flex gap-1">
                            {DAYS.map(([short, long], i) => {
                                const on = data.days.includes(i + 1);
                                return (
                                    <button key={short} type="button" aria-pressed={on} aria-label={long} onClick={() => setData('days', on ? data.days.filter((d) => d !== i + 1) : [...data.days, i + 1].sort())}
                                        className={cn('h-10 w-[34px] rounded-[10px] text-body-strong outline-none focus-visible:ring-3 focus-visible:ring-ring/30', on ? 'bg-primary text-primary-foreground' : 'border border-input bg-card text-subtle-foreground hover:bg-accent')}>{short}</button>
                                );
                            })}
                        </div>
                    </div>
                    <div className="flex w-[150px] flex-col gap-1.5">
                        <span className="text-body-strong">Hours</span>
                        <Select value={data.all_day ? 'all' : 'range'} onValueChange={(v) => setData('all_day', v === 'all')}>
                            <SelectTrigger aria-label="Hours"><SelectValue /></SelectTrigger>
                            <SelectContent><SelectItem value="all">All day</SelectItem><SelectItem value="range">From – to</SelectItem></SelectContent>
                        </Select>
                    </div>
                </div>
                {err.days && <span role="alert" className="text-caption text-destructive">Choose at least one day</span>}
                {!data.all_day && (
                    <div className="grid grid-cols-2 items-start gap-3">
                        <Input label="From" type="time" value={data.starts_at} onChange={(e) => setData('starts_at', e.target.value)} error={err.starts_at && 'Set both times'} />
                        <Input label="To" type="time" value={data.ends_at} onChange={(e) => setData('ends_at', e.target.value)} error={err.ends_at && 'Set both times'} helper={data.ends_at && data.ends_at <= data.starts_at ? 'Ends the next day' : undefined} />
                    </div>
                )}
                <div role="group" aria-label="Show in" className="flex flex-wrap gap-x-5 gap-y-2">
                    {([['show_pos', 'POS'], ['show_qr', 'QR menu'], ['show_banner', 'Dashboard banner']] as const).map(([k, label]) => (
                        <Checkbox key={k} checked={data[k]} onCheckedChange={(v) => setData(k, v === true)} label={label} />
                    ))}
                </div>
                <div className="grid grid-cols-2 items-start gap-3">
                    <Input label="First day (optional)" type="date" value={data.starts_on} onChange={(e) => setData('starts_on', e.target.value)} error={err.starts_on} />
                    <Input label="Last day (optional)" type="date" min={data.starts_on || undefined} value={data.ends_on} onChange={(e) => setData('ends_on', e.target.value)} error={err.ends_on && 'Choose a day after the first day'} />
                </div>
                <span className="text-body-strong">Photo</span>
                <ImageUpload zoneClassName="h-40" value={preview} error={err.photo} onFile={(photo) => setData((d) => ({ ...d, photo, remove_photo: false }))} onRemove={() => setData((d) => ({ ...d, photo: null, remove_photo: true }))} />

                {rest.map(([k, e]) => <p key={k} role="alert" className="text-body-sm text-destructive">{e}</p>)}
                <div className="sticky -bottom-7 z-10 -mx-7 mt-auto -mb-7 flex flex-wrap items-center gap-2.5 bg-card px-7 py-7 pt-3.5">
                    {bundle && (
                        <Button type="button" variant="ghost" loading={toggling}
                            onClick={() => router.post(`/bundles/${bundle.id}/toggle`, {}, { preserveScroll: true, onStart: () => setToggling(true), onFinish: () => setToggling(false), onSuccess: onClose })}>
                            {bundle.is_active ? 'Deactivate' : 'Activate'}
                        </Button>
                    )}
                    {bundle && !bundle.referenced && <Button type="button" variant="ghost" onClick={() => onDelete(bundle)}><TrashIcon /> Delete</Button>}
                    <span className="flex-1" />
                    <Button type="button" variant="secondary" onClick={onClose}>Cancel</Button>
                    <Button type="submit" loading={form.processing}><CheckIcon /> {bundle ? 'Save bundle' : 'Add bundle'}</Button>
                </div>
            </form>
        </PosSheet>
    );
}

function Figure({ label, value, className }: { label: string; value: string; className?: string }) {
    return (
        <div>
            <dt className="text-caption text-muted-foreground">{label}</dt>
            <dd className={cn('text-body-strong whitespace-nowrap tabular-nums', className)}>{value}</dd>
        </div>
    );
}
