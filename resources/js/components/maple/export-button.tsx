import { usePage } from '@inertiajs/react';
import { ReceiptIcon } from '@/components/icons';
import { Button } from '@/components/ui/button';

/** Downloads the CSV of the current screen filters; only shown to roles with reports.export. */
export function ExportButton({ path, query }: { path: string; query: Record<string, string | number | null | undefined> }) {
    const { permissions } = usePage().props.auth.user;
    if (!permissions.includes('reports.export')) return null;
    const qs = new URLSearchParams(Object.entries(query).flatMap(([k, v]) => (v == null || v === '' ? [] : [[k, String(v)]])));

    return (
        <Button variant="outline" asChild>
            <a href={`${path}?${qs}`}>
                <ReceiptIcon /> Export
            </a>
        </Button>
    );
}
