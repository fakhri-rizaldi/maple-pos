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
            toastOptions={{ classNames: { toast: 'font-sans text-body shadow-e3', description: 'opacity-80' } }}
            {...props}
        />
    );
}

export { Toaster };
