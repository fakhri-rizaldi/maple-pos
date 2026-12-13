import { Head, useForm } from '@inertiajs/react';
import { CheckIcon, PlusIcon } from '@/components/icons';
import { Fragment, useState } from 'react';
import { PageHeader } from '@/components/maple/page-header';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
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

type Perm = { key: string; label: string; description: string };
type Role = { name: string; users: number; permissions: string[] };

export default function Access({
    groups,
    roles,
}: {
    groups: Record<string, Perm[]>;
    roles: Role[];
}) {
    const [adding, setAdding] = useState(false);
    // Editable roles only: Owner is always full and is never sent.
    const form = useForm({
        roles: Object.fromEntries(
            roles.filter((r) => r.name !== 'Owner').map((r) => [r.name, r.permissions]),
        ) as Record<string, string[]>,
    });
    const saved = Object.fromEntries(roles.map((r) => [r.name, r.permissions]));
    // A role added after load has no draft yet: fall back to what is saved.
    const current = (role: string) => form.data.roles[role] ?? saved[role];
    const changes = Object.entries(form.data.roles).reduce(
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

    return (
        <>
            <Head title="User Access" />
            <div className="flex flex-col gap-5 p-4 md:p-6">
                <PageHeader
                    title="User Access"
                    subtitle={`${roles.length} roles · ${roles.reduce((n, r) => n + r.users, 0)} users · what each role can do in Maple`}
                    actions={
                        <>
                            <Button variant="outline" onClick={() => setAdding(true)}>
                                <PlusIcon /> Add role
                            </Button>
                            <Button
                                loading={form.processing}
                                disabled={changes === 0}
                                onClick={() => form.put('/access', { preserveScroll: true })}
                            >
                                <CheckIcon /> Save changes
                            </Button>
                        </>
                    }
                />
                <div className="grid gap-3 md:grid-cols-3">
                    {roles.map((r) => (
                        <div key={r.name} className="rounded-lg bg-card px-4 py-3 shadow-e1">
                            <div className="flex items-center justify-between">
                                <span className="font-semibold">{r.name}</span>
                                <span className="text-caption text-muted-foreground">
                                    {r.users} {r.users === 1 ? 'user' : 'users'}
                                </span>
                            </div>
                            <p className="text-caption text-muted-foreground">
                                {r.name === 'Owner' ? 'Full access, cannot be changed' : `${r.permissions.length} permissions`}
                            </p>
                        </div>
                    ))}
                </div>

                <div className="rounded-xl bg-card p-5 shadow-e1">
                    <div className="mb-3 flex items-center justify-between">
                        <h3 className="font-semibold">Permissions</h3>
                        {changes > 0 && (
                            <span className="text-caption text-primary">
                                {changes} unsaved {changes === 1 ? 'change' : 'changes'}
                            </span>
                        )}
                    </div>
                    <div className="overflow-x-auto">
                        <table className="w-full text-left">
                            <thead>
                                <tr className="bg-secondary text-caption text-muted-foreground">
                                    <th className="h-10 pl-4 font-medium">Permission</th>
                                    {roles.map((r) => (
                                        <th key={r.name} className="w-28 text-center font-medium">
                                            {r.name}
                                        </th>
                                    ))}
                                </tr>
                            </thead>
                            <tbody>
                                {Object.entries(groups).map(([group, perms]) => (
                                    <Fragment key={group}>
                                        <tr className="bg-secondary/60">
                                            <td colSpan={roles.length + 1} className="h-8 pl-4 text-caption font-medium text-muted-foreground">
                                                {group}
                                            </td>
                                        </tr>
                                        {perms.map((p) => (
                                            <tr key={p.key} className="h-14 border-t border-border">
                                                <td className="pl-4">
                                                    <div className="font-medium">{p.label}</div>
                                                    <div className="text-caption text-muted-foreground">{p.description}</div>
                                                </td>
                                                {roles.map((r) => (
                                                    <td key={r.name} className="text-center">
                                                        <Checkbox
                                                            aria-label={`${r.name}: ${p.label}`}
                                                            disabled={r.name === 'Owner'}
                                                            checked={
                                                                r.name === 'Owner' ||
                                                                current(r.name).includes(p.key)
                                                            }
                                                            onCheckedChange={(v) => toggle(r.name, p.key, v === true)}
                                                        />
                                                    </td>
                                                ))}
                                            </tr>
                                        ))}
                                    </Fragment>
                                ))}
                            </tbody>
                        </table>
                    </div>
                    <p className="mt-3 text-caption text-muted-foreground">
                        Owner always has every permission. Changes apply on the next action of each user and are written to the audit log. Assign roles in Master Data &gt; Users.
                    </p>
                </div>
            </div>
            {adding && <AddRoleDialog roles={roles.map((r) => r.name)} onClose={() => setAdding(false)} />}
        </>
    );
}

function AddRoleDialog({ roles, onClose }: { roles: string[]; onClose: () => void }) {
    const form = useForm({ name: '', copy_from: 'Kasir' });

    return (
        <Dialog open onOpenChange={(o) => !o && onClose()}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Add role</DialogTitle>
                </DialogHeader>
                <Input label="Role name" value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} error={form.errors.name} />
                <div className="flex flex-col gap-1.5">
                    <span className="text-body font-medium">Copy permissions from</span>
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
                <DialogFooter>
                    <Button variant="secondary" onClick={onClose}>
                        Cancel
                    </Button>
                    <Button
                        loading={form.processing}
                        onClick={() => form.post('/access/roles', { preserveScroll: true, onSuccess: onClose })}
                    >
                        Add role
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
