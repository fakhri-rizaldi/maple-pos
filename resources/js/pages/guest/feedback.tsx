import { Head, useForm, usePage } from '@inertiajs/react';
import { CheckCircleIcon, InfoIcon, StarIcon } from '@/components/icons';
import { MenuPhoto } from '@/components/maple/menu-photo';
import { Button } from '@/components/ui/button';
import { Textarea } from '@/components/ui/textarea';
import { cn } from '@/lib/utils';

type Entry = { id: number; name: string; photo_url: string | null };
type State = 'open' | 'unpaid' | 'sent' | 'closed';

const NOTICE: Record<Exclude<State, 'open'>, [string, string]> = {
    unpaid: ['Not paid yet', 'You can rate your food once the bill is paid. Open this link again then.'],
    sent: ['Thank you!', 'Your feedback was sent. It helps us make the menu better.'],
    closed: ['This link is not available', 'It may be wrong or no longer active.'],
};

/** Phone page behind the unguessable link of a paid bill: stars and an optional comment for each item, sent once. */
export default function Feedback({ state, items }: { state: State; items: Entry[] }) {
    const token = usePage().url.split('/')[2];
    const form = useForm<{ stars: Record<number, number>; comments: Record<number, string> }>({ stars: {}, comments: {} });
    const rated = Object.keys(form.data.stars).length;
    const error = (form.errors as Record<string, string>).ratings;

    if (state !== 'open') {
        const [title, text] = NOTICE[state];
        return (
            <>
                <Head title="Rate your food" />
                <div role="status" className="m-4 flex flex-col items-center gap-2 rounded-xl bg-card p-6 text-center shadow-e1">
                    {state === 'sent' ? <CheckCircleIcon size={32} className="text-success" /> : <InfoIcon size={32} className="text-muted-foreground" />}
                    <h1 className="text-h3">{title}</h1>
                    <p className="text-body text-muted-foreground">{text}</p>
                </div>
            </>
        );
    }

    return (
        <>
            <Head title="Rate your food" />
            <form className="flex flex-col gap-4 p-4 pb-8" onSubmit={(e) => {
                e.preventDefault();
                form.transform((d) => ({ ratings: items.filter((i) => d.stars[i.id]).map((i) => ({ menu_item_id: i.id, stars: d.stars[i.id], comment: d.comments[i.id] ?? '' })) }));
                form.post(`/f/${token}`, { preserveScroll: true });
            }}>
                <div>
                    <h1 className="text-h3">Rate your food</h1>
                    <p className="text-body text-muted-foreground">Tap the stars for what you had. Skip any you prefer not to rate.</p>
                </div>
                {items.map((i) => (
                    <fieldset key={i.id} className="flex flex-col gap-3 rounded-xl bg-card p-4 shadow-e1">
                        <legend className="sr-only">{i.name}</legend>
                        <div className="flex items-center gap-3">
                            <MenuPhoto src={i.photo_url} className="size-12 rounded-md" />
                            <p className="min-w-0 flex-1 text-body-strong">{i.name}</p>
                        </div>
                        <div role="radiogroup" aria-label={`Stars for ${i.name}`} className="flex gap-1">
                            {[1, 2, 3, 4, 5].map((n) => (
                                <label key={n} className="relative grid size-11 cursor-pointer place-items-center rounded-md has-[:focus-visible]:ring-3 has-[:focus-visible]:ring-ring/30">
                                    <input type="radio" name={`stars-${i.id}`} value={n} checked={form.data.stars[i.id] === n} className="peer sr-only"
                                        onChange={() => form.setData('stars', { ...form.data.stars, [i.id]: n })} />
                                    <span className="sr-only">{n} {n === 1 ? 'star' : 'stars'}</span>
                                    <StarIcon size={30} filled={(form.data.stars[i.id] ?? 0) >= n} className={cn((form.data.stars[i.id] ?? 0) >= n ? 'text-warning-400' : 'text-muted-foreground')} />
                                </label>
                            ))}
                        </div>
                        <Textarea label="Comment (optional)" maxLength={200} className="h-20 min-h-0 resize-none" value={form.data.comments[i.id] ?? ''}
                            onChange={(e) => form.setData('comments', { ...form.data.comments, [i.id]: e.target.value })} />
                    </fieldset>
                ))}
                {error && <p role="alert" className="text-body-sm text-destructive">{error}</p>}
                <Button type="submit" size="lg" disabled={rated === 0} loading={form.processing}>Send feedback</Button>
            </form>
        </>
    );
}
