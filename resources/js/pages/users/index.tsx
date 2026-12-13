import { Head, useForm } from '@inertiajs/react';
import { AlertIcon, CheckIcon, EditIcon, PlusIcon } from '@/components/icons';
import { useState } from 'react';
import { IconButton } from '@/components/maple/icon-button';
import { PinInput } from '@/components/maple/pin-input';
import { SearchBar } from '@/components/maple/search-bar';
import { SummaryCard } from '@/components/maple/summary-card';
import { PosDialog, PosSheet } from '@/components/pos/pos-panel';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Avatar, AvatarFallback } from '@/components/ui/avatar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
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
};

const initials = (name: string) =>
    name
        .split(' ')
        .map((w) => w[0])
        .join('')
        .slice(0, 2)
        .toUpperCase();
const cell = 'px-0! first:pl-4! last:pr-4!';
const roleTone = (role: string | null) => (role === 'Owner' ? 'primary' : role === 'Kasir' ? 'info' : 'neutral');

export default function Users({ users, roles }: { users: Row[]; roles: string[] }) {
    const [status, setStatus] = useState('all');
    const [query, setQuery] = useState('');
    const [roleFilter, setRoleFilter] = useState('all');
    const [editing, setEditing] = useState<Row | 'new' | null>(null);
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
            <div className="flex flex-1 flex-col gap-5 px-4 pb-4 md:px-0 md:pb-px">
                <div className="flex items-center gap-3">
                    <div className="flex min-w-0 flex-1 flex-col gap-1">
                        <h1 className="text-h1 text-foreground">Users</h1>
                        <p className="text-body text-muted-foreground">Staff accounts · sign in with username and 6-digit PIN</p>
                    </div>
                    <Button onClick={() => setEditing('new')}>
                        <PlusIcon /> Add user
                    </Button>
                </div>
                <div className="grid grid-cols-2 gap-4 xl:grid-cols-4">
                    <SummaryCard label="Active staff" value={active.length} caption={roles.map((r) => `${count(r)} ${r}`).join(' · ')} />
                    <div aria-hidden />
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
                        <div className="ml-auto flex items-center gap-3">
                            <SearchBar value={query} onValueChange={setQuery} placeholder="Name or username..." className="w-[240px]" />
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
                                    {/* Phone, default shift and last sign-in are not built yet: their slots stay empty so the other columns keep the design positions. */}
                                    <TableHead className={cell} />
                                    <TableHead className={cell} />
                                    <TableHead className={cell}>Status</TableHead>
                                    <TableHead className={cell} />
                                    <TableHead className={cell}>
                                        <span className="sr-only">Actions</span>
                                    </TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {shown.map((u) => (
                                    <TableRow key={u.id} className={cn('h-[60px] border-t-0 hover:bg-secondary [&>td]:border-b [&>td]:border-border', !u.is_active && 'opacity-60')}>
                                        <TableCell className={cell}>
                                            <div className="flex items-center gap-2.5">
                                                <Avatar>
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
                                        <TableCell className={cell} />
                                        <TableCell className={cell} />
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
                                                    <Badge>Inactive</Badge>
                                                )}
                                            </div>
                                        </TableCell>
                                        <TableCell className={cell} />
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
    onClose,
    onResetPin,
}: {
    user: Row | null;
    roles: string[];
    onClose: () => void;
    onResetPin: (u: Row) => void;
}) {
    const form = useForm({
        name: user?.name ?? '',
        username: user?.username ?? '',
        role: user?.role ?? roles[0] ?? '',
        is_active: user?.is_active ?? true,
        pin: '',
    });
    const options = { preserveScroll: true, onSuccess: onClose };

    return (
        <PosSheet open onOpenChange={(o) => !o && onClose()} width={520} title={user ? 'Edit user' : 'Add user'} subtitle={user ? `${user.name} · ${user.role} · since ${user.since}` : 'Username, role and a 6-digit PIN'}>
            <form
                className="flex flex-1 flex-col gap-4"
                onSubmit={(e) => {
                    e.preventDefault();
                    if (user) form.put(`/users/${user.id}`, options);
                    else form.post('/users', options);
                }}
            >
                <div className="flex items-center gap-3">
                    <Avatar size="lg">
                        <AvatarFallback>{initials(form.data.name) || '?'}</AvatarFallback>
                    </Avatar>
                    <div className="flex flex-1 flex-col">
                        <span className="text-body-strong">{form.data.name || 'New user'}</span>
                        <span className="text-caption text-muted-foreground">Initials are used when there is no photo</span>
                    </div>
                </div>
                <Input label="Full name" value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} error={form.errors.name} />
                <div className="grid grid-cols-2 gap-3">
                    <Input label="Username" value={form.data.username} onChange={(e) => form.setData('username', e.target.value)} error={form.errors.username} />
                    <div aria-hidden />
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
                </div>
                {/* Default shift, effective-from date and days off are not built yet; the slot stays empty. */}
                <div aria-hidden className="h-[66px]" />
                <p className="min-h-[45px] text-caption text-muted-foreground">Permissions come from the role in User Access.</p>
                {user ? (
                    <>
                        <div className="flex items-center gap-3 rounded-xl border border-border px-4 py-3">
                            <div className="flex flex-1 flex-col">
                                <span className="text-body-strong">6-digit PIN</span>
                                <span className="text-caption text-muted-foreground">Only the user knows it.</span>
                            </div>
                            <Button type="button" variant="outline" size="sm" onClick={() => onResetPin(user)}>
                                Reset PIN
                            </Button>
                        </div>
                        <div className="flex items-center gap-3 rounded-xl border border-border px-4 py-3">
                            <div className="flex flex-1 flex-col">
                                <span className="text-body-strong">Active</span>
                                <span className="text-caption text-muted-foreground">Off: cannot sign in; orders and shifts stay in history</span>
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
    const form = useForm({ pin: '' });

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
            {/* "Choose own PIN at next sign in" is not built yet; the slot stays empty. */}
            <div aria-hidden className="h-5" />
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
