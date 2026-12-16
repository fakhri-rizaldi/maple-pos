import { AlertIcon, ArrowUpIcon, ChartSqIcon, CheckCircleIcon, ClockIcon, DatabaseIcon, DollarIcon, InfoIcon, QrIcon, XIcon } from '@/components/icons';

/** Icon names the registry and the design use; anything else (the design's lock has no icon yet) falls back to info, as the design does. */
const ICONS: Record<string, React.ComponentType<{ className?: string }>> = {
    alert: AlertIcon, 'arrow-up': ArrowUpIcon, 'chart-sq': ChartSqIcon, 'check-circle': CheckCircleIcon, clock: ClockIcon, database: DatabaseIcon, dollar: DollarIcon, info: InfoIcon, qr: QrIcon, x: XIcon,
};

export function NotificationIcon({ name, className }: { name: string; className?: string }) {
    const Icon = ICONS[name] ?? InfoIcon;

    return <Icon className={className} />;
}

export const toneBox = { danger: 'bg-error-100 text-destructive', warning: 'bg-warning-soft text-warning', info: 'bg-info-soft text-info', success: 'bg-success-soft text-success' };
export const toneRing = { danger: 'border-destructive', warning: 'border-warning', info: 'border-info', success: 'border-success' };
