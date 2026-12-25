import type { ReactNode } from 'react';
import { XIcon } from '@/components/icons';
import { IconButton } from '@/components/maple/icon-button';
import { Dialog, DialogClose, DialogContent, DialogDescription, DialogTitle } from '@/components/ui/dialog';
import { Sheet, SheetClose, SheetContent, SheetDescription, SheetTitle } from '@/components/ui/sheet';
import { cn } from '@/lib/utils';

/** Header shared by the POS dialogs and side panels: title, one line of context, ghost close button. */
function Head({ title, subtitle, Title, Description, Close, back }: { title: string; subtitle?: ReactNode; Title: typeof DialogTitle; Description: typeof DialogDescription; Close: typeof DialogClose; back?: ReactNode }) {
    return (
        <div className="flex items-start gap-3">
            {back}
            <div className="flex min-w-0 flex-1 flex-col gap-0.5">
                <Title className="text-h3">{title}</Title>
                <Description className="text-body text-muted-foreground">{subtitle}</Description>
            </div>
            <Close asChild>
                <IconButton variant="ghost" icon={<XIcon />} aria-label="Close" />
            </Close>
        </div>
    );
}

/** Centred dialog 60px below the top edge, as in the design (28px padding, 28px radius, 20px between blocks). */
export function PosDialog({ open = true, onOpenChange, title, subtitle, width, back, className, onEscapeKeyDown, children }: { onEscapeKeyDown?: (e: KeyboardEvent) => void; open?: boolean; onOpenChange: (open: boolean) => void; title: string; subtitle?: ReactNode; width: number; back?: ReactNode; className?: string; children: ReactNode }) {
    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent close={false} onEscapeKeyDown={onEscapeKeyDown} style={{ maxWidth: `min(${width}px, calc(100% - 2rem))` }} className={cn('pos-touch top-[60px] max-h-[calc(100dvh-76px)] translate-y-0 gap-5 overflow-y-auto rounded-[28px] p-7', className)}>
                <Head title={title} subtitle={subtitle} Title={DialogTitle} Description={DialogDescription} Close={DialogClose} back={back} />
                {children}
            </DialogContent>
        </Dialog>
    );
}

/** Full-height panel on the right edge (460 / 440 wide in the design). */
export function PosSheet({ open, onOpenChange, title, subtitle, width = 460, children }: { open: boolean; onOpenChange: (open: boolean) => void; title: string; subtitle?: ReactNode; width?: number; children: ReactNode }) {
    return (
        <Sheet open={open} onOpenChange={onOpenChange}>
            <SheetContent close={false} style={{ width, maxWidth: '100%' }} className="pos-touch gap-5 overflow-y-auto border-l-0 p-7 sm:max-w-none lg:max-w-none">
                <Head title={title} subtitle={subtitle} Title={SheetTitle as typeof DialogTitle} Description={SheetDescription as typeof DialogDescription} Close={SheetClose as typeof DialogClose} />
                {children}
            </SheetContent>
        </Sheet>
    );
}
