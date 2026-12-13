import { Head, useForm } from '@inertiajs/react';
import { EditIcon, PlusIcon } from '@/components/icons';
import { useState } from 'react';
import { PageHeader } from '@/components/maple/page-header';
import { PinInput } from '@/components/maple/pin-input';
import { SearchBar } from '@/components/maple/search-bar';
import { StatCard } from '@/components/maple/stat-card';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Avatar, AvatarFallback } from '@/components/ui/avatar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
import { Switch } from '@/components/ui/switch';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { Tabs } from '@/components/ui/tabs';

type Row = {
    id: number;
    name: string;
    username: string;
    role: string | null;
    is_active: boolean;
    locked: boolean;
    failed_pin_attempts: number;
};

const initials = (name: string) =>
    name
        .split(' ')
        .map((w) => w[0])
        .join('')
        .slice(0, 2)
        .toUpperCase();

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

    return (
        <>
            <Head title="Users" />
            <div className="flex flex-col gap-5 p-4 md:p-6">
                <PageHeader
                    title="Users"
                    subtitle="Staff accounts · sign in with username and 6-digit PIN"
                    actions={
                        <Button onClick={() => setEditing('new')}>
                            <PlusIcon /> Add user
                        </Button>
                    }
                />
                <div className="grid grid-cols-2 gap-3 xl:grid-cols-3">
                    <StatCard
                        label="Active staff"
                        value={active.length}
                        helper={roles.map((r) => `${count(r)} ${r}`).join(' · ')}
                    />
                    <StatCard
                        label="Locked"
                        value={users.filter((u) => u.locked).length}
                        helper="after 5 wrong PINs"
                        tone="amber"
                    />
                    <StatCard
                        label="Inactive"
                        value={users.length - active.length}
                        helper="cannot sign in, history kept"
                        tone="crimson"
                    />
                </div>

                <div className="flex flex-col gap-4 rounded-xl bg-card p-5 shadow-e1">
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
                            <SearchBar
                                value={query}
                                onValueChange={setQuery}
                                placeholder="Name or username..."
                                className="w-60"
                            />
                            <Select value={roleFilter} onValueChange={setRoleFilter}>
                                <SelectTrigger className="w-36" aria-label="Filter by role">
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

                    <div className="overflow-x-auto rounded-lg border border-border">
                        <Table>
                            <TableHeader>
                                <TableRow className="h-10 hover:bg-transparent">
                                    <TableHead>Name</TableHead>
                                    <TableHead>Role</TableHead>
                                    <TableHead>Status</TableHead>
                                    <TableHead />
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {shown.map((u) => (
                                    <TableRow key={u.id} className={u.is_active ? '' : 'opacity-60'}>
                                        <TableCell>
                                            <div className="flex items-center gap-3">
                                                <Avatar>
                                                    <AvatarFallback>{initials(u.name)}</AvatarFallback>
                                                </Avatar>
                                                <div className="leading-tight">
                                                    <div className="font-medium">{u.name}</div>
                                                    <div className="text-caption text-muted-foreground">@{u.username}</div>
                                                </div>
                                            </div>
                                        </TableCell>
                                        <TableCell>
                                            <Badge tone={u.role === 'Owner' ? 'primary' : 'neutral'}>{u.role ?? 'No role'}</Badge>
                                        </TableCell>
                                        <TableCell>
                                            {u.locked ? (
                                                <Badge tone="warning">Locked</Badge>
                                            ) : u.is_active ? (
                                                <Badge tone="success">Active</Badge>
                                            ) : (
                                                <Badge>Inactive</Badge>
                                            )}
                                        </TableCell>
                                        <TableCell className="text-right whitespace-nowrap">
                                            {u.locked && (
                                                <Button variant="link" size="sm" onClick={() => setResetting(u)}>
                                                    Unlock
                                                </Button>
                                            )}
                                            <Button
                                                variant="ghost"
                                                size="icon"
                                                aria-label={`Edit ${u.name}`}
                                                onClick={() => setEditing(u)}
                                            >
                                                <EditIcon />
                                            </Button>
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
        <Sheet open onOpenChange={(o) => !o && onClose()}>
            <SheetContent>
                <SheetHeader>
                    <SheetTitle>{user ? 'Edit user' : 'Add user'}</SheetTitle>
                    <SheetDescription>
                        Permissions come from the role in User Access.
                    </SheetDescription>
                </SheetHeader>
                <form
                    className="flex flex-1 flex-col gap-4 overflow-y-auto px-4 pb-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        if (user) form.put(`/users/${user.id}`, options);
                        else form.post('/users', options);
                    }}
                >
                    <Input label="Full name" value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} error={form.errors.name} />
                    <div className="grid grid-cols-2 gap-3">
                        <Input label="Username" value={form.data.username} onChange={(e) => form.setData('username', e.target.value)} error={form.errors.username} />
                        <div className="flex flex-col gap-1.5">
                            <span className="text-body font-medium">Role</span>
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
                    {user ? (
                        <>
                            <div className="flex items-center gap-3 rounded-lg border border-border px-4 py-3">
                                <div className="flex-1">
                                    <div className="font-medium">6-digit PIN</div>
                                    <div className="text-caption text-muted-foreground">Only the user knows it.</div>
                                </div>
                                <Button type="button" variant="outline" size="sm" onClick={() => onResetPin(user)}>
                                    Reset PIN
                                </Button>
                            </div>
                            <div className="flex items-center gap-3 rounded-lg border border-border px-4 py-3">
                                <div className="flex-1">
                                    <div className="font-medium">Active</div>
                                    <div className="text-caption text-muted-foreground">
                                        Off: cannot sign in; orders and shifts stay in history
                                    </div>
                                </div>
                                <Switch aria-label="Active" checked={form.data.is_active} onCheckedChange={(v) => form.setData('is_active', v)} />
                            </div>
                        </>
                    ) : (
                        <PinInput
                            label="6-digit PIN"
                            value={form.data.pin}
                            onChange={(v) => form.setData('pin', v)}
                            error={!!form.errors.pin}
                            helper={form.errors.pin}
                        />
                    )}
                    <div className="mt-auto flex justify-end gap-3">
                        <Button type="button" variant="secondary" onClick={onClose}>
                            Cancel
                        </Button>
                        <Button type="submit" loading={form.processing}>
                            {user ? 'Save changes' : 'Add user'}
                        </Button>
                    </div>
                </form>
            </SheetContent>
        </Sheet>
    );
}

function ResetPinDialog({ user, onClose }: { user: Row; onClose: () => void }) {
    const form = useForm({ pin: '' });

    return (
        <Dialog open onOpenChange={(o) => !o && onClose()}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Reset PIN</DialogTitle>
                    <DialogDescription>
                        {user.name} · @{user.username} · {user.role}
                    </DialogDescription>
                </DialogHeader>
                {user.locked && (
                    <Alert>
                        <AlertTitle>Account locked</AlertTitle>
                        <AlertDescription>
                            Locked after {user.failed_pin_attempts} wrong PINs. Setting a new PIN unlocks it.
                        </AlertDescription>
                    </Alert>
                )}
                <PinInput
                    label="New temporary PIN"
                    value={form.data.pin}
                    onChange={(v) => form.setData('pin', v)}
                    error={!!form.errors.pin}
                    helper={form.errors.pin}
                    autoFocus
                />
                <p className="text-caption text-muted-foreground">
                    Give the PIN to {user.name} in person. It is not shown again and the reset is written to the audit log.
                </p>
                <DialogFooter>
                    <Button variant="secondary" onClick={onClose}>
                        Cancel
                    </Button>
                    <Button
                        loading={form.processing}
                        disabled={form.data.pin.length !== 6}
                        onClick={() => form.post(`/users/${user.id}/reset-pin`, { preserveScroll: true, onSuccess: onClose })}
                    >
                        Reset PIN and unlock
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
