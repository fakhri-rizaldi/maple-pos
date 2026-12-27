import { Head, Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { CheckIcon, ChevronLeftIcon, ChevronRightIcon, EditIcon, PlusIcon, TrashIcon } from '@/components/icons';
import { EmptyState } from '@/components/maple/empty-state';
import { IconButton } from '@/components/maple/icon-button';
import { SummaryCard } from '@/components/maple/summary-card';
import { PosSheet } from '@/components/pos/pos-panel';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { RadioGroup } from '@/components/ui/radio-group';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { formatRupiah } from '@/lib/money';

type Kind = 'fixed' | 'variable' | 'salary' | 'depreciation';
type Category = { id: number; name: string; kind: Kind; total: number };
type Staff = { id: number; name: string; role: string | null };
type Cost = {
    id: number;
    name: string;
    category: number;
    user_id: number | null;
    role_label: string | null;
    monthly_amount: number;
    month_amount: number;
    entry: number | null;
    previous: number | null;
    asset_value: number | null;
    life_months: number | null;
    active_from: string;
    active_until: string | null;
};
type Props = { month: string; today: string; total: number; categories: Category[]; costs: Cost[]; staff: Staff[] };

const cell = 'px-3! whitespace-nowrap first:pl-4! last:pr-4!';
const kinds: Record<Kind, string> = { fixed: 'Fixed', variable: 'Variable', salary: 'Salary', depreciation: 'Depreciation' };
const monthName = (m: string) => new Date(`${m}-01T00:00:00`).toLocaleDateString('en-US', { month: 'long', year: 'numeric' });
const shift = (m: string, by: number) => new Date(Date.UTC(Number(m.slice(0, 4)), Number(m.slice(5, 7)) - 1 + by, 1)).toISOString().slice(0, 7);
const digits = (v: string) => (v.replace(/\D/g, '') === '' ? null : Number(v.replace(/\D/g, '')));
const rupiah = (v: number | null) => (v === null ? '' : formatRupiah(v));
const dayName = (d: string) => new Date(`${d}T00:00:00`).toLocaleDateString('en-GB', { day: 'numeric', month: 'long', year: 'numeric' });

export default function Costs({ month, today, total, categories, costs, staff }: Props) {
    const [editing, setEditing] = useState<Cost | { category: number } | null>(null);
    const [category, setCategory] = useState<Category | 'new' | null>(null);
    const [deleting, setDeleting] = useState<{ cost: Cost; end: boolean } | null>(null);
    const go = (m: string) => router.get('/operating-costs', { month: m }, { preserveScroll: true });
    const add = (c?: Category) => setEditing({ category: (c ?? categories[0]).id });

    return (
        <>
            <Head title="Operating costs" />
            <div className="pos-touch flex flex-1 flex-col gap-5 px-4 pb-4 md:px-0 md:pb-px">
                <div className="flex flex-wrap items-center gap-3">
                    <div className="flex min-w-56 flex-1 flex-col gap-1">
                        <h1 className="text-h1 text-foreground">Operating costs</h1>
                        <p className="text-body text-muted-foreground">Monthly costs outside recipes · rent, salaries, electricity, equipment</p>
                    </div>
                    <Button variant="outline" asChild><Link href="/operating-costs/shared">Shared ingredients</Link></Button>
                    <Button variant="outline" onClick={() => setCategory('new')}>
                        <PlusIcon /> Add category
                    </Button>
                    <Button disabled={!categories.length} onClick={() => add()}>
                        <PlusIcon /> Add cost
                    </Button>
                </div>
                <div className="flex items-center gap-2">
                    <IconButton variant="outline" aria-label="Previous month" icon={<ChevronLeftIcon />} onClick={() => go(shift(month, -1))} />
                    <span className="min-w-36 text-center text-body-strong">{monthName(month)}</span>
                    <IconButton variant="outline" aria-label="Next month" icon={<ChevronRightIcon />} onClick={() => go(shift(month, 1))} />
                </div>
                <div className="grid grid-cols-2 gap-4 xl:grid-cols-4">
                    <SummaryCard label="Total this month" value={formatRupiah(total)} caption={`${costs.length} ${costs.length === 1 ? 'cost' : 'costs'} · prorated by days`} />
                </div>
                {costs.length === 0 && (
                    <div className="rounded-xl bg-card p-5 shadow-e1">
                        <EmptyState kind="no-data" title="No operating costs this month" description="Add rent, salaries and other monthly costs." />
                    </div>
                )}
                {categories.map((k) => {
                    const rows = costs.filter((c) => c.category === k.id);

                    return (
                        <section key={k.id} aria-label={k.name} className="flex flex-col gap-3 rounded-xl bg-card p-5 shadow-e1">
                            <div className="flex flex-wrap items-center gap-2">
                                <h2 className="text-h4 text-foreground">{k.name}</h2>
                                <span className="text-caption text-muted-foreground">{kinds[k.kind]}</span>
                                <IconButton variant="ghost" size="sm" className="text-muted-foreground" aria-label={`Edit category ${k.name}`} icon={<EditIcon />} onClick={() => setCategory(k)} />
                                {k.kind === 'salary' && (
                                    <Button variant="outline" className="ml-auto" onClick={() => add(k)}>
                                        <PlusIcon /> Add employee
                                    </Button>
                                )}
                            </div>
                            {rows.length > 0 && (
                                <div className="overflow-hidden rounded-md border border-border">
                                    <Table className="border-separate border-spacing-0">
                                        <TableHeader>
                                            <TableRow>
                                                {[k.kind === 'salary' ? 'Employee' : 'Cost', 'Per month', 'From', 'Until'].map((h) => (
                                                    <TableHead key={h} className={cell}>
                                                        {h}
                                                    </TableHead>
                                                ))}
                                                <TableHead className={cell}>
                                                    <span className="sr-only">Actions</span>
                                                </TableHead>
                                            </TableRow>
                                        </TableHeader>
                                        <TableBody>
                                            {rows.map((c) => (
                                                <TableRow key={c.id} onOpen={() => setEditing(c)} className="h-14 border-t-0 hover:bg-secondary [&>td]:border-b [&>td]:border-border">
                                                    <TableCell className={cell}>
                                                        <span className="text-body-strong">{c.name}</span>
                                                        {c.role_label && <span className="block text-caption text-muted-foreground">{c.role_label}</span>}
                                                    </TableCell>
                                                    <TableCell className={`${cell} tabular-nums`}>
                                                        {k.kind === 'depreciation' ? `${formatRupiah(c.month_amount)} a month` : formatRupiah(c.month_amount)}
                                                        {k.kind === 'variable' && c.entry === null && <span className="block text-caption text-muted-foreground">Last amount</span>}
                                                    </TableCell>
                                                    <TableCell className={`${cell} tabular-nums`}>{c.active_from}</TableCell>
                                                    <TableCell className={`${cell} tabular-nums text-subtle-foreground`}>
                                                        {k.kind === 'depreciation' && !c.active_until ? `${c.life_months} months` : (c.active_until ?? 'Ongoing')}
                                                    </TableCell>
                                                    <TableCell className={`${cell} text-right`}>
                                                        <IconButton variant="ghost" size="sm" className="text-muted-foreground" aria-label={`Edit ${c.name}`} icon={<EditIcon />} onClick={() => setEditing(c)} />
                                                    </TableCell>
                                                </TableRow>
                                            ))}
                                        </TableBody>
                                    </Table>
                                </div>
                            )}
                            {k.kind === 'salary' && (
                                <p className="flex justify-between text-body-strong">
                                    <span>
                                        Total salaries
                                        <span className="block text-caption font-normal text-muted-foreground">Prorated by days this month</span>
                                    </span>
                                    <span className="tabular-nums">{formatRupiah(k.total)}</span>
                                </p>
                            )}
                            {rows.length === 0 && k.kind !== 'salary' && <p className="text-body text-muted-foreground">Nothing this month.</p>}
                        </section>
                    );
                })}
            </div>
            {deleting && (
                <RemoveDialog
                    cost={deleting.cost}
                    end={deleting.end}
                    ran={deleting.cost.active_from < today}
                    depreciates={!today.endsWith('-01') && categories.find((c) => c.id === deleting.cost.category)?.kind === 'depreciation'}
                    onClose={() => setDeleting(null)}
                />
            )}
            {editing && (
                <CostSheet
                    key={'id' in editing ? editing.id : 'new'}
                    cost={'id' in editing ? editing : null}
                    initial={editing.category}
                    month={month}
                    today={today}
                    categories={categories}
                    staff={staff}
                    onDelete={(c, end) => (setEditing(null), setDeleting({ cost: c, end }))}
                    onClose={() => setEditing(null)}
                />
            )}
            {category && <CategorySheet category={category === 'new' ? null : category} onClose={() => setCategory(null)} />}
        </>
    );
}

/** End keeps past months and stops the cost from today; Delete removes it for good, past months included. */
function RemoveDialog({ cost, end, ran, depreciates, onClose }: { cost: Cost; end: boolean; ran: boolean; depreciates: boolean; onClose: () => void }) {
    const [busy, setBusy] = useState(false);
    const description = end
        ? depreciates
            ? 'It stays in past months; this month still counts in full.'
            : 'It stays in past months and stops from today.'
        : ran
          ? 'It is removed from every month, so past totals and profit change. To keep past months, end it instead.'
          : 'It has not started yet, so it will be deleted for good.';

    return (
        <Dialog open onOpenChange={(o) => !o && onClose()}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{end ? 'End this cost' : `Delete ${cost.name}?`}</DialogTitle>
                    <DialogDescription>{description}</DialogDescription>
                </DialogHeader>
                <DialogFooter>
                    <Button variant="outline" onClick={onClose}>
                        Cancel
                    </Button>
                    <Button
                        variant="destructive"
                        loading={busy}
                        onClick={() => router.delete(`/operating-costs/${cost.id}${end ? '?end=1' : ''}`, { preserveScroll: true, onStart: () => setBusy(true), onFinish: () => setBusy(false), onSuccess: onClose })}
                    >
                        {end ? 'End cost' : 'Delete'}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

function Picker({ label, value, onChange, options, error, disabled }: { label: string; value: string; onChange: (v: string) => void; options: [string, string][]; error?: string; disabled?: boolean }) {
    return (
        <div className="flex flex-col gap-1.5">
            <span className="text-body-strong">{label}</span>
            <Select value={value} onValueChange={onChange} disabled={disabled}>
                <SelectTrigger aria-label={label}>
                    <SelectValue placeholder="Choose" />
                </SelectTrigger>
                <SelectContent>
                    {options.map(([v, text]) => (
                        <SelectItem key={v} value={v}>
                            {text}
                        </SelectItem>
                    ))}
                </SelectContent>
            </Select>
            {error && <span className="text-caption text-destructive">{error}</span>}
        </div>
    );
}

type SheetProps = { cost: Cost | null; initial: number; month: string; today: string; categories: Category[]; staff: Staff[]; onDelete: (c: Cost, end: boolean) => void; onClose: () => void };

function CostSheet({ cost, initial, month, today, categories, staff, onDelete, onClose }: SheetProps) {
    const form = useForm({
        category: initial,
        name: cost?.name ?? '',
        user_id: cost?.user_id ?? (null as number | null),
        role_label: cost?.user_id ? '' : (cost?.role_label ?? ''),
        monthly_amount: cost ? cost.monthly_amount : (null as number | null),
        month_entry: cost?.entry ?? (null as number | null),
        asset_value: cost?.asset_value ?? (null as number | null),
        life_months: cost?.life_months ?? (null as number | null),
        active_from: cost?.active_from ?? today,
        active_until: cost?.active_until ?? '',
    });
    const [fromStaff, setFromStaff] = useState(cost ? cost.user_id !== null : true);
    const kind = categories.find((c) => c.id === form.data.category)!.kind;
    const options = categories.filter((c) => !cost || c.kind === categories.find((k) => k.id === initial)!.kind);
    // A new variable cost gets its first amount in the month it starts; an edit writes the month on screen.
    const amountMonth = cost ? month : (form.data.active_from || today).slice(0, 7);
    const people: [string, string][] = staff.map((s) => [String(s.id), s.role ? `${s.name} · ${s.role}` : s.name]);
    if (cost?.user_id && !staff.some((s) => s.id === cost.user_id)) people.push([String(cost.user_id), cost.name]);
    const started = cost !== null && cost.active_from < today;
    const ended = !!cost?.active_until && cost.active_until < today;
    const corrects = started ? 'Changing this corrects past months too.' : undefined;
    // The day a new fixed or salary amount counts from, as the server dates it.
    const from = form.data.active_from || today;
    const applies = started && from < today ? today : from;
    const appliesFrom = applies === today ? 'today' : dayName(applies);
    const amountHelper = ended ? 'This cost has ended; its amount stays.' : `A new amount applies from ${appliesFrom}${started ? '; earlier days keep the old one' : ''}.`;
    const a = form.data.asset_value;
    const life = form.data.life_months;

    return (
        <PosSheet open onOpenChange={(o) => !o && onClose()} width={480} title={cost ? 'Edit operating cost' : 'Add operating cost'} subtitle="Spread over the month in the cost breakdown">
            <form
                className="flex flex-1 flex-col gap-5"
                onSubmit={(e) => {
                    e.preventDefault();
                    const visit = { preserveScroll: true, onSuccess: onClose };
                    form.transform(({ month_entry, ...d }) => ({
                        ...d,
                        user_id: kind === 'salary' && fromStaff ? d.user_id : null,
                        name: kind === 'salary' && fromStaff ? (staff.find((s) => s.id === d.user_id)?.name ?? cost?.name ?? '') : d.name,
                        monthly_amount: kind === 'variable' && cost ? month_entry : d.monthly_amount,
                        month: amountMonth,
                        active_until: d.active_until || null,
                        ...(kind === 'depreciation' ? { active_until: cost?.active_until ?? null } : {}),
                    }));
                    if (cost) form.put(`/operating-costs/${cost.id}`, visit);
                    else form.post('/operating-costs', visit);
                }}
            >
                <div className="flex flex-col gap-4">
                    <Picker label="Category" value={String(form.data.category)} onChange={(v) => form.setData('category', Number(v))} options={options.map((c) => [String(c.id), c.name])} error={form.errors.category} />
                    {kind === 'salary' && (
                        <RadioGroup
                            value={fromStaff ? 'staff' : 'other'}
                            onValueChange={(v) => setFromStaff(v === 'staff')}
                            options={[
                                { value: 'staff', label: 'Pick a staff member' },
                                { value: 'other', label: 'Someone without a POS account' },
                            ]}
                        />
                    )}
                    {kind === 'salary' && fromStaff ? (
                        <Picker label="Staff member" value={form.data.user_id ? String(form.data.user_id) : ''} onChange={(v) => form.setData('user_id', Number(v))} options={people} error={form.errors.name ? 'Choose a staff member.' : form.errors.user_id} />
                    ) : (
                        <Input label="Name" value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} error={form.errors.name} />
                    )}
                    {kind === 'salary' && !fromStaff && <Input label="Job title" maxLength={40} value={form.data.role_label} onChange={(e) => form.setData('role_label', e.target.value)} error={form.errors.role_label} />}
                    {(kind === 'fixed' || kind === 'salary' || (kind === 'variable' && !cost)) && (
                        <Input
                            label={kind === 'variable' ? `Amount for ${monthName(amountMonth)}` : 'Monthly amount'}
                            inputMode="numeric"
                            placeholder="Rp 0"
                            value={rupiah(form.data.monthly_amount)}
                            onChange={(e) => form.setData('monthly_amount', digits(e.target.value))}
                            error={form.errors.monthly_amount}
                            helper={cost && kind !== 'variable' ? amountHelper : undefined}
                        />
                    )}
                    {kind === 'variable' && cost && (
                        <Input
                            label={`Amount for ${monthName(month)}`}
                            inputMode="numeric"
                            placeholder={formatRupiah(cost.previous ?? 0)}
                            value={rupiah(form.data.month_entry)}
                            onChange={(e) => form.setData('month_entry', digits(e.target.value))}
                            error={form.errors.monthly_amount}
                            helper="Left empty, the last amount is used."
                        />
                    )}
                    {kind === 'depreciation' && (
                        <>
                            <Input label="Asset value" inputMode="numeric" placeholder="Rp 0" value={rupiah(a)} onChange={(e) => form.setData('asset_value', digits(e.target.value))} error={form.errors.asset_value} helper={corrects} />
                            <Input label="Useful life (months)" inputMode="numeric" value={life ?? ''} onChange={(e) => form.setData('life_months', digits(e.target.value))} error={form.errors.life_months} helper={corrects} />
                            {a !== null && !!life && <p className="text-body-strong">{formatRupiah(Math.floor(a / life))} a month</p>}
                        </>
                    )}
                    <div className="flex gap-3">
                        <div className="flex-1">
                            <Input label="Active from" type="date" value={form.data.active_from} onChange={(e) => form.setData('active_from', e.target.value)} error={form.errors.active_from} helper={corrects} />
                        </div>
                        {kind !== 'depreciation' && (
                            <div className="flex-1">
                                <Input label="Active until (optional)" type="date" min={form.data.active_from || undefined} value={form.data.active_until} onChange={(e) => form.setData('active_until', e.target.value)} error={form.errors.active_until} helper={corrects} />
                            </div>
                        )}
                    </div>
                </div>
                <div className="mt-auto flex items-center justify-end gap-2.5">
                    {cost && (
                        <div className="mr-auto flex flex-wrap gap-1">
                            {started && !ended && (
                                <Button type="button" variant="ghost" onClick={() => onDelete(cost, true)}>
                                    End this cost
                                </Button>
                            )}
                            <Button type="button" variant="ghost" onClick={() => onDelete(cost, false)}>
                                <TrashIcon /> Delete
                            </Button>
                        </div>
                    )}
                    <Button type="button" variant="secondary" onClick={onClose}>
                        Cancel
                    </Button>
                    <Button type="submit" loading={form.processing}>
                        <CheckIcon /> {cost ? 'Save changes' : 'Add cost'}
                    </Button>
                </div>
            </form>
        </PosSheet>
    );
}

function CategorySheet({ category, onClose }: { category: Category | null; onClose: () => void }) {
    const form = useForm({ name: category?.name ?? '', kind: category?.kind ?? ('fixed' as Kind) });
    const errors: Record<string, string | undefined> = form.errors;
    const visit = { preserveScroll: true, onSuccess: onClose };

    return (
        <PosSheet open onOpenChange={(o) => !o && onClose()} width={480} title={category ? 'Edit category' : 'Add category'} subtitle="The kind decides how its costs are entered">
            <form
                className="flex flex-1 flex-col gap-5"
                onSubmit={(e) => {
                    e.preventDefault();
                    if (category) form.put(`/operating-costs/categories/${category.id}`, visit);
                    else form.post('/operating-costs/categories', visit);
                }}
            >
                <div className="flex flex-col gap-4">
                    <Input label="Category name" maxLength={60} value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} error={form.errors.name} />
                    <Picker label="Kind" value={form.data.kind} onChange={(v) => form.setData('kind', v as Kind)} options={Object.entries(kinds)} error={form.errors.kind} />
                    {errors.category && <span role="alert" className="text-caption text-destructive">{errors.category}</span>}
                </div>
                <div className="mt-auto flex items-center justify-end gap-2.5">
                    {category && (
                        <Button type="button" variant="ghost" className="mr-auto" onClick={() => form.delete(`/operating-costs/categories/${category.id}`, visit)}>
                            <TrashIcon /> Delete
                        </Button>
                    )}
                    <Button type="button" variant="secondary" onClick={onClose}>
                        Cancel
                    </Button>
                    <Button type="submit" loading={form.processing}>
                        <CheckIcon /> {category ? 'Save changes' : 'Add category'}
                    </Button>
                </div>
            </form>
        </PosSheet>
    );
}
