import { Head, useForm, usePage } from '@inertiajs/react';
import { AlertIcon, CheckIcon, EditIcon, PlusIcon, UploadIcon } from '@/components/icons';
import { useMemo, useRef, useState } from 'react';
import { IconButton } from '@/components/maple/icon-button';
import { PinInput } from '@/components/maple/pin-input';
import { SearchBar } from '@/components/maple/search-bar';
import { SummaryCard } from '@/components/maple/summary-card';
import { PosDialog, PosSheet } from '@/components/pos/pos-panel';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Switch } from '@/components/ui/switch';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Tabs } from '@/components/ui/tabs';
import { cn } from '@/lib/utils';

type Row = {
    id: number;
    name: string;
    username: string;
    since: string;
    role: string | null;
    is_active: boolean;
    locked: boolean;
    locked_at: string | null;
    failed_pin_attempts: number;
    phone: string | null;
    photo_url: string | null;
    shift: string | null;
    days_off: number[];
    last_sign_in: string | null;
    inactive_since: string | null;
    pin_changed: string | null;
    must_change_pin: boolean;
};

const initials = (name: string) =>
    name
        .split(' ')
        .map((w) => w[0])
        .join('')
        .slice(0, 2)
        .toUpperCase();
const cell = 'px-0! first:pl-4! last:pr-4!';
const DAYS = ['Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa', 'Su'];
const DAY_NAMES = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
const roleTone = (role: string | null) => (role === 'Owner' ? 'primary' : role === 'Kasir' ? 'info' : 'neutral');

export default function Users({ users, roles, shifts, today, edit, on_shift }: { users: Row[]; roles: string[]; shifts: string[]; today: string; edit: number | null; on_shift: string[] }) {
    const [status, setStatus] = useState('all');
    const [query, setQuery] = useState('');
    const [roleFilter, setRoleFilter] = useState('all');
    // /users?edit=<id> (linked from Attendance) opens that user's sheet.
    const [editing, setEditing] = useState<Row | 'new' | null>(() => users.find((u) => u.id === edit) ?? null);
    const [resetting, setResetting] = useState<Row | null>(null);

    const active = users.filter((u) => u.is_active);
    const shown = users.filter(
        (u) =>
            (status === 'all' || u.is_active === (status === 'active')) &&
            (roleFilter === 'all' || u.role === roleFilter) &&
            `${u.name} ${u.username}`.toLowerCase().includes(query.toLowerCase()),
    );
    const count = (role: string) => active.filter((u) => u.role === role).length;
    const locked = users.filter((u) => u.locked).length;

    return (
        <>
            <Head title="Users" />
            <div className="pos-touch flex flex-1 flex-col gap-5 px-4 pb-4 md:px-0 md:pb-px">
                <div className="flex items-center gap-3 max-sm:flex-wrap">
                    <div className="flex min-w-0 flex-1 flex-col gap-1 max-sm:basis-full">
                        <h1 className="text-h1 text-foreground">Users</h1>
                        <p className="text-body text-muted-foreground">Staff accounts · sign in with username and 6-digit PIN</p>
                    </div>
                    <Button onClick={() => setEditing('new')}>
                        <PlusIcon /> Add user
                    </Button>
                </div>
                <div className="grid grid-cols-2 gap-4 xl:grid-cols-4">
                    <SummaryCard label="Active staff" value={active.length} caption={roles.map((r) => `${count(r)} ${r}`).join(' · ')} />
                    <SummaryCard label="On shift now" value={on_shift.length} caption={on_shift.length ? on_shift.join(', ') : 'Nobody clocked in'} />
                    <SummaryCard label="Locked" value={locked} caption="after 5 wrong PINs" tone="warning" />
                    <SummaryCard label="Inactive" value={users.length - active.length} caption="cannot sign in, history kept" tone="muted" />
                </div>

                <div className="flex flex-1 flex-col gap-4 rounded-xl bg-card p-5 shadow-e1">
                    <div className="flex flex-wrap items-center gap-3">
                        <Tabs
                            label="Status"
                            value={status}
                            onValueChange={setStatus}
                            items={[
                                { value: 'all', label: `All ${users.length}` },
                                { value: 'active', label: `Active ${active.length}` },
                                { value: 'inactive', label: `Inactive ${users.length - active.length}` },
                            ]}
                        />
                        <div className="ml-auto flex items-center gap-3 max-sm:w-full">
                            <SearchBar value={query} onValueChange={setQuery} placeholder="Name or username..." className="w-[240px] max-sm:w-auto max-sm:min-w-0 max-sm:flex-1" />
                            <Select value={roleFilter} onValueChange={setRoleFilter}>
                                <SelectTrigger className="w-auto" aria-label="Filter by role">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="all">All roles</SelectItem>
                                    {roles.map((r) => (
                                        <SelectItem key={r} value={r}>
                                            {r}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </div>
                    </div>

                    <div className="overflow-hidden rounded-md border border-border">
                        <Table className="table-fixed border-separate border-spacing-0">
                            <colgroup>
                                {[276, 110, 150, 140, 150, 175].map((w, i) => (
                                    <col key={i} style={{ width: w }} />
                                ))}
                                <col />
                            </colgroup>
                            <TableHeader>
                                <TableRow>
                                    <TableHead className={cell}>Name</TableHead>
                                    <TableHead className={cell}>Role</TableHead>
                                    <TableHead className={cell}>Phone</TableHead>
                                    <TableHead className={cell}>Default shift</TableHead>
                                    <TableHead className={cell}>Status</TableHead>
                                    <TableHead className={cell}>Last sign in</TableHead>
                                    <TableHead className={cell}>
                                        <span className="sr-only">Actions</span>
                                    </TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {shown.map((u) => (
                                    <TableRow key={u.id} onOpen={() => setEditing(u)} className={cn('h-[60px] border-t-0 hover:bg-secondary [&>td]:border-b [&>td]:border-border', !u.is_active && 'opacity-60')}>
                                        <TableCell className={cell}>
                                            <div className="flex items-center gap-2.5">
                                                <Avatar>
                                                    {u.photo_url && <AvatarImage src={u.photo_url} alt="" />}
                                                    <AvatarFallback>{initials(u.name)}</AvatarFallback>
                                                </Avatar>
                                                <div className="flex flex-col">
                                                    <span className="text-body-strong">{u.name}</span>
                                                    <span className="text-caption text-muted-foreground">@{u.username}</span>
                                                </div>
                                            </div>
                                        </TableCell>
                                        <TableCell className={cell}>
                                            <Badge tone={roleTone(u.role)}>{u.role ?? 'No role'}</Badge>
                                        </TableCell>
                                        <TableCell className={cell}>{u.phone ?? '—'}</TableCell>
                                        <TableCell className={cn(cell, 'text-subtle-foreground')}>{u.shift ?? '—'}</TableCell>
                                        <TableCell className={cell}>
                                            <div className="flex flex-col items-start gap-0.5">
                                                {u.locked ? (
                                                    <>
                                                        <Badge tone="warning">Locked</Badge>
                                                        <span className="text-caption text-muted-foreground">{u.failed_pin_attempts} wrong PINs</span>
                                                    </>
                                                ) : u.is_active ? (
                                                    <Badge tone="success">Active</Badge>
                                                ) : (
                                                    <>
                                                        <Badge>Inactive</Badge>
                                                        {u.inactive_since && <span className="text-caption text-muted-foreground">since {u.inactive_since}</span>}
                                                    </>
                                                )}
                                            </div>
                                        </TableCell>
                                        <TableCell className={cn(cell, 'text-subtle-foreground')}>{u.last_sign_in ?? '—'}</TableCell>
                                        <TableCell className={cell}>
                                            <div className="flex items-center justify-end gap-1">
                                                {u.locked && (
                                                    <Button variant="link" size="sm" onClick={() => setResetting(u)}>
                                                        Unlock
                                                    </Button>
                                                )}
                                                <IconButton variant="ghost" size="sm" className="text-muted-foreground" aria-label={`Edit ${u.name}`} icon={<EditIcon />} onClick={() => setEditing(u)} />
                                            </div>
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    </div>
                    <p className="text-caption text-muted-foreground">
                        Showing {shown.length} of {users.length} users
                    </p>
                </div>
            </div>

            {editing && (
                <UserSheet
                    key={editing === 'new' ? 'new' : editing.id}
                    user={editing === 'new' ? null : editing}
                    roles={roles}
                    shifts={shifts}
                    today={today}
                    onClose={() => setEditing(null)}
                    onResetPin={(u) => {
                        setEditing(null);
                        setResetting(u);
                    }}
                />
            )}
            {resetting && <ResetPinDialog user={resetting} onClose={() => setResetting(null)} />}
        </>
    );
}

function UserSheet({
    user,
    roles,
    shifts,
    today,
    onClose,
    onResetPin,
}: {
    user: Row | null;
    roles: string[];
    shifts: string[];
    today: string;
    onClose: () => void;
    onResetPin: (u: Row) => void;
}) {
    // The schedule fields belong to staff.shifts; without it they are neither shown as editable nor sent.
    const canSchedule = usePage().props.auth.user.permissions.includes('staff.shifts');
    const file = useRef<HTMLInputElement>(null);
    const form = useForm({
        name: user?.name ?? '',
        username: user?.username ?? '',
        phone: user?.phone ?? '',
        role: user?.role ?? roles[0] ?? '',
        is_active: user?.is_active ?? true,
        pin: '',
        photo: null as File | null,
        remove_photo: false,
        shift: user?.shift ?? '',
        days_off: user?.days_off ?? ([] as number[]),
        effective_from: today,
    });
    const options = { preserveScroll: true, onSuccess: onClose };
    const err = form.errors as Record<string, string>;
    const preview = useMemo(() => (form.data.photo ? URL.createObjectURL(form.data.photo) : form.data.remove_photo ? undefined : (user?.photo_url ?? undefined)), [form.data.photo, form.data.remove_photo, user]);
    // A shift whose template was deleted stays pickable for the user who has it.
    const shiftOptions = user?.shift && !shifts.includes(user.shift) ? [...shifts, user.shift] : shifts;

    const pickPhoto = (f?: File) => {
        if (!f) return;
        if (!/^image\/(jpeg|png|webp)$/.test(f.type) || f.size > 2 * 1024 * 1024) return form.setError('photo', 'Use a JPG, PNG or WebP image up to 2 MB.');
        form.clearErrors('photo');
        form.setData((d) => ({ ...d, photo: f, remove_photo: false }));
    };

    return (
        <PosSheet open onOpenChange={(o) => !o && onClose()} width={520} title={user ? 'Edit user' : 'Add user'} subtitle={user ? `${user.name} · ${user.role} · since ${user.since}` : 'Username, role and a 6-digit PIN'}>
            <form
                className="flex flex-1 flex-col gap-4"
                onSubmit={(e) => {
                    e.preventDefault();
                    // A file needs multipart, and PHP only reads multipart on POST; _method turns it into the PUT route.
                    form.transform((d) => ({
                        name: d.name,
                        username: d.username,
                        phone: d.phone,
                        role: d.role,
                        is_active: d.is_active,
                        photo: d.photo,
                        remove_photo: d.remove_photo,
                        ...(user ? { _method: 'put' } : { pin: d.pin }),
                        ...(user && canSchedule && { shift: d.shift || null, days_off: d.days_off, effective_from: d.effective_from }),
                    }));
                    form.post(user ? `/users/${user.id}` : '/users', { ...options, forceFormData: !!form.data.photo });
                }}
            >
                <div className="flex items-center gap-3">
                    <Avatar size="lg">
                        {preview && <AvatarImage src={preview} alt="" />}
                        <AvatarFallback>{initials(form.data.name) || '?'}</AvatarFallback>
                    </Avatar>
                    <div className="flex flex-1 flex-col">
                        <span className="text-body-strong">{form.data.name || 'New user'}</span>
                        <span className="text-caption text-muted-foreground">{err.photo ? <span className="text-destructive">{err.photo}</span> : 'Initials are used when there is no photo'}</span>
                    </div>
                    <input ref={file} type="file" accept="image/png,image/jpeg,image/webp" className="sr-only" aria-label="Photo file" tabIndex={-1} onChange={(e) => pickPhoto(e.target.files?.[0])} />
                    {preview && (
                        <Button type="button" variant="ghost" size="sm" onClick={() => form.setData((d) => ({ ...d, photo: null, remove_photo: true }))}>
                            Remove
                        </Button>
                    )}
                    <Button type="button" variant="outline" size="sm" onClick={() => file.current?.click()}>
                        <UploadIcon /> {preview ? 'Change photo' : 'Upload photo'}
                    </Button>
                </div>
                <Input label="Full name" value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} error={form.errors.name} />
                <div className="grid grid-cols-2 gap-x-3 gap-y-4">
                    <Input label="Username" value={form.data.username} onChange={(e) => form.setData('username', e.target.value)} error={form.errors.username} />
                    <Input label="Phone (optional)" type="tel" inputMode="tel" value={form.data.phone} onChange={(e) => form.setData('phone', e.target.value)} error={err.phone} />
                    <div className="flex flex-col gap-1.5">
                        <span className="text-body-strong">Role</span>
                        <Select value={form.data.role} onValueChange={(v) => form.setData('role', v)}>
                            <SelectTrigger aria-label="Role">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                {roles.map((r) => (
                                    <SelectItem key={r} value={r}>
                                        {r}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        {form.errors.role && <span className="text-caption text-destructive">{form.errors.role}</span>}
                    </div>
                    {user && (
                        <div className="flex flex-col gap-1.5">
                            <span className="text-body-strong">Default shift</span>
                            <Select value={form.data.shift || 'none'} onValueChange={(v) => form.setData('shift', v === 'none' ? '' : v)} disabled={!canSchedule}>
                                <SelectTrigger aria-label="Default shift">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="none">No default shift</SelectItem>
                                    {shiftOptions.map((x) => (
                                        <SelectItem key={x} value={x}>
                                            {x}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            {err.shift && <span className="text-caption text-destructive">{err.shift}</span>}
                        </div>
                    )}
                </div>
                {user && (
                    <div className="flex gap-3">
                        <div className="w-[170px] shrink-0">
                            <Input label="Effective from" type="date" min={today} value={form.data.effective_from} disabled={!canSchedule} onChange={(e) => e.target.value && form.setData('effective_from', e.target.value)} error={err.effective_from} />
                        </div>
                        <div className="flex flex-col gap-1.5">
                            <span className="text-body-strong" id="days-off">
                                Days off
                            </span>
                            <div role="group" aria-labelledby="days-off" className="flex gap-1">
                                {DAYS.map((d, i) => {
                                    const on = form.data.days_off.includes(i + 1);

                                    return (
                                        <button
                                            key={d}
                                            type="button"
                                            aria-pressed={on}
                                            aria-label={`${DAY_NAMES[i]} off`}
                                            disabled={!canSchedule || !form.data.shift}
                                            onClick={() => form.setData('days_off', on ? form.data.days_off.filter((x) => x !== i + 1) : [...form.data.days_off, i + 1])}
                                            className={cn(
                                                'h-11 w-8 rounded-xl text-body-strong outline-hidden focus-visible:ring-3 focus-visible:ring-ring/30 disabled:cursor-not-allowed disabled:opacity-50',
                                                on ? 'bg-primary text-primary-foreground' : 'border border-input bg-card text-subtle-foreground',
                                            )}
                                        >
                                            {d}
                                        </button>
                                    );
                                })}
                            </div>
                        </div>
                    </div>
                )}
                <p className="min-h-[45px] text-caption text-muted-foreground">
                    {user
                        ? 'Permissions come from the role in User Access. Shift and days off apply from the effective date; past attendance keeps the shift it was recorded with. For a one-day change, use Attendance > Change shift.'
                        : 'Permissions come from the role in User Access.'}
                </p>
                {user ? (
                    <>
                        <div className="flex items-center gap-3 rounded-xl border border-border px-4 py-3">
                            <div className="flex flex-1 flex-col">
                                <span className="text-body-strong">6-digit PIN</span>
                                <span className="text-caption text-muted-foreground">
                                    {user.must_change_pin ? 'Temporary · the user must choose a new PIN at next sign-in.' : `Set${user.pin_changed ? ` · last changed ${user.pin_changed}` : ''}. Only the user knows it.`}
                                </span>
                            </div>
                            <Button type="button" variant="outline" size="sm" onClick={() => onResetPin(user)}>
                                Reset PIN
                            </Button>
                        </div>
                        <div className="flex items-center gap-3 rounded-xl border border-border px-4 py-3">
                            <div className="flex flex-1 flex-col">
                                <span className="text-body-strong">Active</span>
                                <span className="text-caption text-muted-foreground">Off: cannot sign in; orders, shifts and attendance stay in history</span>
                            </div>
                            <Switch aria-label="Active" checked={form.data.is_active} onCheckedChange={(v) => form.setData('is_active', v)} />
                        </div>
                    </>
                ) : (
                    <PinInput label="6-digit PIN" value={form.data.pin} onChange={(v) => form.setData('pin', v)} error={!!form.errors.pin} helper={form.errors.pin} />
                )}
                <div className="mt-auto flex items-center justify-end gap-2.5">
                    <Button type="button" variant="secondary" onClick={onClose}>
                        Cancel
                    </Button>
                    <Button type="submit" loading={form.processing}>
                        <CheckIcon /> {user ? 'Save changes' : 'Add user'}
                    </Button>
                </div>
            </form>
        </PosSheet>
    );
}

function ResetPinDialog({ user, onClose }: { user: Row; onClose: () => void }) {
    const form = useForm({ pin: '', must_change: true });

    return (
        <PosDialog onOpenChange={(o) => !o && onClose()} width={480} title="Reset PIN" subtitle={`${user.name} · @${user.username} · ${user.role}`}>
            {user.locked && (
                <Alert className="rounded-xl border-0 bg-warning-soft p-3.5 has-[>svg]:grid-cols-[18px_1fr] has-[>svg]:gap-x-3">
                    <AlertIcon className="size-[18px]" />
                    <AlertTitle className="text-body-strong text-warning">Account locked</AlertTitle>
                    <AlertDescription className="text-body-sm text-subtle-foreground">
                        Locked after {user.failed_pin_attempts} wrong PINs {user.locked_at}. Setting a new PIN unlocks it.
                    </AlertDescription>
                </Alert>
            )}
            <PinInput
                label={
                    <span className="flex items-center justify-between">
                        New temporary PIN <span className="text-caption font-normal text-muted-foreground">6 digits</span>
                    </span>
                }
                value={form.data.pin}
                onChange={(v) => form.setData('pin', v)}
                error={!!form.errors.pin}
                helper={form.errors.pin}
                autoFocus
            />
            <Checkbox
                label={`Ask ${user.name.split(' ')[0]} to choose their own PIN at next sign in`}
                checked={form.data.must_change}
                onCheckedChange={(v) => form.setData('must_change', v === true)}
            />
            <p className="text-caption text-muted-foreground">
                Give the temporary PIN to {user.name} in person. It is not shown again and is written to the audit log.
            </p>
            <div className="flex items-center justify-end gap-2.5">
                <Button variant="secondary" onClick={onClose}>
                    Cancel
                </Button>
                <Button
                    loading={form.processing}
                    disabled={form.data.pin.length !== 6}
                    onClick={() => form.post(`/users/${user.id}/reset-pin`, { preserveScroll: true, onSuccess: onClose })}
                >
                    <CheckIcon /> Reset PIN and unlock
                </Button>
            </div>
        </PosDialog>
    );
}
