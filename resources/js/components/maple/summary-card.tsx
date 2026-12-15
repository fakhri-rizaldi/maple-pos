import type { ReactNode } from 'react';
import { cn } from '@/lib/utils';

const tones = { success: 'text-success', warning: 'text-warning', destructive: 'text-destructive', info: 'text-info', muted: 'text-muted-foreground' };

/** Figure card of the master-data pages: label, big value (optionally toned) and a caption. */
export function SummaryCard({ label, value, caption, tone }: { label: string; value: ReactNode; caption: ReactNode; tone?: keyof typeof tones }) {
    return (
        <div className="flex flex-col gap-0.5 rounded-2xl bg-card p-4 shadow-e1">
            <span className="text-body-sm text-subtle-foreground">{label}</span>
            <span className={cn('text-h2', tone ? tones[tone] : 'text-foreground')}>{value}</span>
            <span className="text-caption text-muted-foreground">{caption}</span>
        </div>
    );
}
