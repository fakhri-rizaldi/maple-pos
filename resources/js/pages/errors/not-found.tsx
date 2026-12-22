import { Head, Link } from '@inertiajs/react';
import { Button } from '@/components/ui/button';
import { NotFoundSpotlight } from '@/components/ui/not-found-spotlight';

/** 404 for staff (back to the dashboard) and for guests whose table QR is old or closed (scan again, ask the cashier). */
export default function NotFound({ guest }: { guest: boolean }) {
    return (
        <div className="pos-touch flex min-h-dvh w-full items-center justify-center bg-background p-6">
            <Head title={guest ? 'Table not found' : 'Page not found'} />
            {guest ? (
                <NotFoundSpotlight
                    title="Table not found"
                    description="This QR code is old or the table was closed. Scan the QR code on your table again, or ask the cashier for help."
                    actions={<Button size="lg" onClick={() => location.reload()}>Try again</Button>}
                />
            ) : (
                <NotFoundSpotlight
                    actions={
                        <>
                            <Button size="lg" asChild><Link href="/dashboard">Back to dashboard</Link></Button>
                            <Button size="lg" variant="outline" onClick={() => history.back()}>Go back</Button>
                        </>
                    }
                />
            )}
        </div>
    );
}
