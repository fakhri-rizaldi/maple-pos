import { ToastDot, toastSurface } from '@/components/maple/toast';
import { useFlashToast } from '@/hooks/use-flash-toast';
import { useAppearance } from '@/hooks/use-appearance';
import { Toaster as Sonner, type ToasterProps } from 'sonner';

function Toaster({ ...props }: ToasterProps) {
    const { appearance } = useAppearance();

    useFlashToast();

    return (
        <Sonner
            theme={appearance}
            className="toaster group"
            position="bottom-right"
            style={
                {
                    '--normal-bg': 'var(--inverse)',
                    '--normal-text': 'var(--inverse-foreground)',
                    '--normal-border': 'var(--inverse)',
                    '--border-radius': 'var(--radius-md)',
                } as React.CSSProperties
            }
            icons={{ success: <ToastDot tone="success" />, warning: <ToastDot tone="warning" />, error: <ToastDot tone="danger" />, info: <ToastDot /> }}
            toastOptions={{ classNames: { toast: toastSurface, description: 'opacity-80', actionButton: 'max-xl:min-h-10! max-xl:px-4!' } }}
            {...props}
        />
    );
}

export { Toaster };
