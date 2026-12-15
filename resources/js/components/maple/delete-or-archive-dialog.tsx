import { router } from "@inertiajs/react";
import { useState } from "react";
import { Button } from "@/components/ui/button";
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from "@/components/ui/dialog";

/** One Delete action: the server deletes a never-used record and archives a used one; `referenced` (also from the server) only decides the wording. */
export function DeleteOrArchiveDialog({
    name,
    kind,
    referenced,
    usedIn = [],
    url,
    onClose,
}: {
    name: string;
    kind: string;
    referenced: boolean;
    usedIn?: string[];
    url: string;
    onClose: () => void;
}) {
    const [busy, setBusy] = useState(false);

    return (
        <Dialog open onOpenChange={(o) => !o && onClose()}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>
                        {usedIn.length
                            ? `Can't remove ${name}`
                            : referenced
                              ? `Archive ${name}?`
                              : `Delete ${name}?`}
                    </DialogTitle>
                    <DialogDescription>
                        {usedIn.length
                            ? `Used in recipes: ${usedIn.join(", ")}. Remove it from those recipes first.`
                            : referenced
                              ? `This ${kind} is used in orders, recipes or stock history, so it will be archived: hidden from lists, the POS and pickers, while history and reports keep it. You can restore it later.`
                              : `This ${kind} was never used, so it will be deleted for good.`}
                    </DialogDescription>
                </DialogHeader>
                <DialogFooter>
                    <Button variant="outline" onClick={onClose}>
                        Cancel
                    </Button>
                    {!usedIn.length && (
                        <Button
                            variant="destructive"
                            loading={busy}
                            onClick={() =>
                                router.delete(url, {
                                    preserveScroll: true,
                                    onStart: () => setBusy(true),
                                    onFinish: () => setBusy(false),
                                    onSuccess: onClose,
                                })
                            }
                        >
                            {referenced ? "Archive" : "Delete"}
                        </Button>
                    )}
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
