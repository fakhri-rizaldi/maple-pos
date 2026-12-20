import { Head, Link, router, useForm } from '@inertiajs/react';
import { CheckIcon, InfoIcon, PlusIcon, TrashIcon } from '@/components/icons';
import { Fragment, useState } from 'react';
import { IconButton } from '@/components/maple/icon-button';
import { PosDialog } from '@/components/pos/pos-panel';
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
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { cn } from '@/lib/utils';

const cell = 'px-0! first:pl-4! last:pr-4!';

type Perm = { key: string; label: string; description: string };
type Role = { id: number; built_in: boolean; name: string; description: string | null; users: number; permissions: string[] };

export default function Access({
    groups,
    roles,
}: {
    groups: Record<string, Perm[]>;
    roles: Role[];
}) {
    const [adding, setAdding] = useState(false);
    const [deleting, setDeleting] = useState<Role | null>(null);
    // Editable roles only: Owner is always full and is never sent.
    const form = useForm({
        roles: Object.fromEntries(
            roles.filter((r) => r.name !== 'Owner').map((r) => [r.name, r.permissions]),
        ) as Record<string, string[]>,
    });
    const saved = Object.fromEntries(roles.map((r) => [r.name, r.permissions]));
    // A role added after load has no draft yet: fall back to what is saved.
    const current = (role: string) => form.data.roles[role] ?? saved[role];
    const changes = Object.entries(form.data.roles).filter(([role]) => saved[role]).reduce(
        (n, [role, keys]) =>
            n +
            keys.filter((k) => !saved[role].includes(k)).length +
            saved[role].filter((k) => !keys.includes(k)).length,
        0,
    );

    const toggle = (role: string, key: string, on: boolean) =>
        form.setData('roles', {
            ...form.data.roles,
            [role]: on
                ? [...current(role), key]
                : current(role).filter((k) => k !== key),
        });

    const changed = (key: string) => roles.some((r) => r.name !== 'Owner' && current(r.name).includes(key) !== saved[r.name].includes(key));
    const cols = roles.length;

    return (
        <>
            <Head title="User Access" />
            <div className="pos-touch flex flex-1 flex-col gap-5 px-4 pb-4 md:px-0 md:pb-px">
                <div className="flex items-center gap-3">
                    <div className="flex min-w-0 flex-1 flex-col gap-1">
                        <h1 className="text-h1 text-foreground">User Access</h1>
                        <p className="text-body text-muted-foreground">
                            {roles.length} roles · {roles.reduce((n, r) => n + r.users, 0)} users · what each role can do in Maple
                        </p>
                    </div>
                    <Button variant="outline" onClick={() => setAdding(true)}>
                        <PlusIcon /> Add role
                    </Button>
                    <Button loading={form.processing} disabled={changes === 0} onClick={() => form.put('/access', { preserveScroll: true })}>
                        <CheckIcon /> Save changes
                    </Button>
                </div>
                <div className="grid grid-cols-3 gap-4">
                    {roles.map((r) => (
                        <div key={r.name} className="flex flex-col gap-1.5 rounded-2xl bg-card p-4 shadow-e1">
                            <div className="flex items-center gap-2">
                                <h2 className="flex-1 text-h4 text-foreground">{r.name}</h2>
                                <Badge tone={r.name === 'Owner' ? 'primary' : 'neutral'}>
                                    {r.users} {r.users === 1 ? 'user' : 'users'}
                                </Badge>
                                {!r.built_in && <IconButton variant="ghost" size="sm" className="-my-1 -mr-1 text-muted-foreground" aria-label={`Delete ${r.name}`} icon={<TrashIcon />} onClick={() => setDeleting(r)} />}
                            </div>
                            <p className="text-caption text-muted-foreground">
                                {r.description ?? (r.name === 'Owner' ? 'Full access, cannot be changed' : `${r.permissions.length} permissions`)}
                            </p>
                        </div>
                    ))}
                </div>

                <div className="flex flex-col gap-4 rounded-xl bg-card p-5 shadow-e1">
                    <div className="flex items-center gap-2">
                        <h2 className="flex-1 text-h4 text-foreground">Permissions</h2>
                        {changes > 0 && (
                            <span className="text-caption text-warning">
                                {changes} unsaved {changes === 1 ? 'change' : 'changes'}
                            </span>
                        )}
                    </div>
                    <div className="overflow-hidden rounded-md border border-border">
                        <Table className="table-fixed border-separate border-spacing-0">
                            <colgroup>
                                <col />
                                {roles.map((r, i) => (
                                    // The last column also holds the row's right padding.
                                    <col key={r.name} style={{ width: i === roles.length - 1 ? 166 : 150 }} />
                                ))}
                            </colgroup>
                            <TableHeader>
                                <TableRow>
                                    <TableHead className={cell}>Permission</TableHead>
                                    {roles.map((r) => (
                                        <TableHead key={r.name} className={`${cell} text-center`}>
                                            {r.name}
                                        </TableHead>
                                    ))}
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {Object.entries(groups).map(([group, perms]) => (
                                    <Fragment key={group}>
                                        <TableRow className="h-8 border-t-0 bg-secondary hover:bg-secondary [&>td]:border-b [&>td]:border-border">
                                            <TableCell colSpan={cols + 1} className={`${cell} text-overline font-medium text-subtle-foreground`}>
                                                {group}
                                            </TableCell>
                                        </TableRow>
                                        {perms.map((p) => (
                                            <TableRow key={p.key} className={cn('h-12 border-t-0 hover:bg-card [&>td]:border-b [&>td]:border-border', changed(p.key) && 'bg-accent hover:bg-accent')}>
                                                <TableCell className={cell}>
                                                    <div className="flex flex-col">
                                                        <span className="text-body-strong">{p.label}</span>
                                                        <span className="text-caption text-muted-foreground">{p.description}</span>
                                                    </div>
                                                </TableCell>
                                                {roles.map((r) => (
                                                    <TableCell key={r.name} className={cell}>
                                                        <div className="flex justify-center">
                                                            <Checkbox
                                                                aria-label={`${r.name}: ${p.label}`}
                                                                disabled={r.name === 'Owner'}
                                                                checked={r.name === 'Owner' || current(r.name).includes(p.key)}
                                                                onCheckedChange={(v) => toggle(r.name, p.key, v === true)}
                                                            />
                                                        </div>
                                                    </TableCell>
                                                ))}
                                            </TableRow>
                                        ))}
                                    </Fragment>
                                ))}
                            </TableBody>
                        </Table>
                    </div>
                    <div className="flex items-center gap-2">
                        <InfoIcon className="size-3.5 shrink-0 text-muted-foreground" aria-hidden />
                        <p className="text-caption text-muted-foreground">
                            Owner always has every permission. Changes apply on the next action of each user and are written to the audit log. Assign roles in Master Data &gt; Users.
                        </p>
                    </div>
                </div>
            </div>
            {deleting && (
                <DeleteRoleDialog
                    role={deleting}
                    onClose={() => setDeleting(null)}
                    onDeleted={() => {
                        // Its draft goes too, or Save changes would send a role that no longer exists.
                        form.setData('roles', Object.fromEntries(Object.entries(form.data.roles).filter(([name]) => name !== deleting.name)));
                        setDeleting(null);
                    }}
                />
            )}
            {adding && <AddRoleDialog roles={roles.map((r) => r.name)} onClose={() => setAdding(false)} />}
        </>
    );
}

function DeleteRoleDialog({ role, onClose, onDeleted }: { role: Role; onClose: () => void; onDeleted: () => void }) {
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const inUse = role.users > 0;

    return (
        <PosDialog onOpenChange={(o) => !o && onClose()} width={440} title={inUse ? `Can't delete ${role.name} yet` : `Delete ${role.name}?`} className="gap-4">
            <p className="text-body text-muted-foreground">
                {inUse
                    ? `${role.users} ${role.users === 1 ? 'user still has' : 'users still have'} this role. Give them another role in Users first.`
                    : 'Nobody has this role. Its permissions are deleted with it; this cannot be undone.'}
            </p>
            {error && <p role="alert" className="text-body-sm text-destructive">{error}</p>}
            <div className="flex items-center justify-end gap-2.5">
                <Button variant="secondary" onClick={onClose}>
                    Cancel
                </Button>
                {inUse ? (
                    <Button asChild>
                        <Link href="/users">Open Users</Link>
                    </Button>
                ) : (
                    <Button
                        variant="destructive"
                        loading={busy}
                        onClick={() =>
                            router.delete(`/access/roles/${role.id}`, {
                                preserveScroll: true,
                                onStart: () => setBusy(true),
                                onFinish: () => setBusy(false),
                                onError: (e) => setError(Object.values(e)[0]),
                                onSuccess: onDeleted,
                            })
                        }
                    >
                        <TrashIcon /> Delete role
                    </Button>
                )}
            </div>
        </PosDialog>
    );
}

function AddRoleDialog({ roles, onClose }: { roles: string[]; onClose: () => void }) {
    const form = useForm({ name: '', description: '', copy_from: 'Kasir' });

    return (
        <PosDialog onOpenChange={(o) => !o && onClose()} width={520} title="Add role" subtitle="Start from an existing role, then adjust the checkboxes" className="gap-4">
            <Input label="Role name" value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} error={form.errors.name} />
            <Input label="Description" value={form.data.description} onChange={(e) => form.setData('description', e.target.value)} error={form.errors.description} maxLength={120} />
            <div className="flex flex-col gap-1.5">
                <span className="text-body-strong">Copy permissions from</span>
                <Select value={form.data.copy_from} onValueChange={(v) => form.setData('copy_from', v)}>
                    <SelectTrigger aria-label="Copy permissions from">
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
            </div>
            <div className="flex items-start gap-2.5 rounded-xl bg-info-soft p-3 text-info">
                <InfoIcon className="mt-0.5 size-4 shrink-0" aria-hidden />
                <p className="text-body-sm">The new role appears as a column in the matrix. Give it to staff in Master Data &gt; Users.</p>
            </div>
            <div className="flex items-center justify-end gap-2.5">
                <Button variant="secondary" onClick={onClose}>
                    Cancel
                </Button>
                <Button loading={form.processing} onClick={() => form.post('/access/roles', { preserveScroll: true, onSuccess: onClose })}>
                    <CheckIcon /> Create role
                </Button>
            </div>
        </PosDialog>
    );
}
