import * as React from 'react';

import { AlertIcon, ArrowDownIcon, ArrowRightIcon, ArrowUpIcon, BellIcon, CartIcon, ChevronDownIcon, ChevronLeftIcon, ChevronRightIcon, ChevronUpIcon, HeartIcon, HomeIcon, LogoutIcon, PlusIcon, PrinterIcon, SearchIcon, UserIcon } from '@/components/icons';
import { EmptyState } from '@/components/maple/empty-state';
import { IconButton } from '@/components/maple/icon-button';
import { ImageUpload } from '@/components/maple/image-upload';
import { Logo } from '@/components/maple/logo';
import { Toast } from '@/components/maple/toast';
import { PageHeader } from '@/components/maple/page-header';
import { PinInput } from '@/components/maple/pin-input';
import { QuantityStepper } from '@/components/maple/quantity-stepper';
import { SearchBar } from '@/components/maple/search-bar';
import { StatCard } from '@/components/maple/stat-card';
import { Avatar, AvatarFallback } from '@/components/ui/avatar';
import { Badge } from '@/components/ui/badge';
import { Card } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Dialog, DialogCloseButton, DialogDescription, DialogFooter, DialogHeader, DialogTitle, dialogSurface } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { PageItem } from '@/components/ui/pagination';
import { RadioGroup } from '@/components/ui/radio-group';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { SidebarInner } from '@/components/app-sidebar';
import { SubGroupButton } from '@/components/nav-main';
import { Sidebar, SidebarMenuButton, SidebarMenuSubButton, SidebarProvider } from '@/components/ui/sidebar';
import type { ServerNavItem } from '@/types';
import { Switch } from '@/components/ui/switch';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Tabs } from '@/components/ui/tabs';
import { Textarea } from '@/components/ui/textarea';
import { Button } from '@/components/ui/button';
import { cn } from '@/lib/utils';

import { Block, Forced, forceOf } from './kit-block';

/** Each set mirrors one FigCraft component-set block (docs/design/1x/components/<name>.png). States are forced with the same utilities the component uses for :hover / :active / :focus-visible. */
function ButtonSet() {
    const variants = ['Primary', 'Secondary', 'Outline', 'Ghost', 'Destructive', 'Link', 'Inverse'] as const;
    const sizes = ['SM', 'MD', 'LG'] as const;
    const states = ['Default', 'Hover', 'Pressed', 'Focus', 'Disabled', 'Loading'];
    const rows = variants.flatMap((v) => sizes.map((s) => [v, s] as const));

    return (
        <Block
            title="Button"
            colX={[199, 377, 555, 733, 909, 1087]}
            size={[1440, 1749]}
            top={331}
            cols={states}
            rows={rows.map(([v, s]) => `${v} / ${s}`)}
            cell={(r, c) => {
                const [v, s] = rows[r];
                const st = states[c];
                const variant = v.toLowerCase() as NonNullable<React.ComponentProps<typeof Button>['variant']>;
                const size = s.toLowerCase() as 'sm';
                const Trailing = s === 'SM' && ['Primary', 'Secondary', 'Outline', 'Destructive'].includes(v) ? PlusIcon : ArrowRightIcon;
                return (
                    <Forced state={st}>
                    <Button
                        variant={variant}
                        size={size}
                        disabled={st === 'Disabled'}
                        loading={st === 'Loading'}
                        // The reference Loading cells have no spinner glyph, so hide it; the label, icon and size are still compared.
                        // FigCraft also drops the outline border under the focus ring, which keeps the column as narrow as the reference.
                        className={cn(st === 'Loading' && '[&>svg:first-child]:hidden', st === 'Focus' && variant === 'outline' && 'border-transparent -mx-px')}
                    >
                        {s === 'SM' ? 'Add' : 'View Menu'}
                        <Trailing />
                    </Button>
                    </Forced>
                );
            }}
        />
    );
}

function IconButtonSet() {
    const variants = ['Solid', 'Soft', 'Outline', 'Ghost'] as const;
    const sizes = ['SM', 'MD', 'LG'] as const;
    const states = ['Default', 'Hover', 'Pressed', 'Focus', 'Disabled'];
    const rows = variants.flatMap((v) => sizes.map((s) => [v, s] as const));
    const icons = { solid: PlusIcon, soft: HeartIcon, outline: PrinterIcon, ghost: BellIcon };

    return (
        <Block
            title="Icon Button"
            size={[1440, 1147]}
            top={305}
            fill="#FBF3EC"
            cols={states}
            rows={rows.map(([v, s]) => `${v} / ${s}`)}
            cell={(r, c) => {
                const [v, s] = rows[r];
                const st = states[c];
                const variant = v.toLowerCase() as 'solid';
                const Icon = icons[variant];
                return (
                    <Forced state={st}>
                        <IconButton aria-label={v} variant={variant} size={s.toLowerCase() as 'sm'} icon={<Icon />} disabled={st === 'Disabled'} />
                    </Forced>
                );
            }}
        />
    );
}

function BadgeSet() {
    const tones = ['Neutral', 'Primary', 'Success', 'Warning', 'Danger', 'Info'] as const;
    const label = { Neutral: 'Draft', Primary: '+18%', Success: 'Delivered', Warning: 'Preparing', Danger: '12', Info: 'On the way' };
    const cols = (['soft', 'solid', 'outline'] as const).flatMap((a) => (['sm', 'md'] as const).map((s) => [a, s] as const));

    return (
        <Block
            title="Badge"
            colX={[199, 314, 439, 554, 679, 796]}
            size={[1440, 681]}
            top={295}
            cols={cols.map(([a, s]) => `${a[0].toUpperCase()}${a.slice(1)} / ${s.toUpperCase()}`)}
            rows={[...tones]}
            cell={(r, c) => (
                <Badge tone={tones[r].toLowerCase() as 'neutral'} appearance={cols[c][0]} size={cols[c][1]}>
                    {label[tones[r]]}
                </Badge>
            )}
        />
    );
}

function AvatarSet() {
    const sizes = ['XS', 'SM', 'MD', 'LG', 'XL'] as const;
    const types = ['Initials', 'Image', 'Icon'];
    const px = { XS: 24, SM: 32, MD: 42, LG: 56, XL: 72 };

    return (
        <Block
            title="Avatar"
            size={[1440, 635]}
            top={261}
            cols={[...sizes]}
            rows={types}
            cell={(r, c) => (
                <Avatar size={sizes[c].toLowerCase() as 'xs'}>
                    <AvatarFallback>{types[r] === 'Icon' ? <UserIcon size={px[sizes[c]] / 2} /> : 'TN'}</AvatarFallback>
                </Avatar>
            )}
        />
    );
}

function CheckboxSet() {
    const rows = ['Off', 'On', 'Indeterminate'] as const;
    const states = ['Default', 'Hover', 'Focus', 'Disabled'];

    return (
        <Block
            title="Checkbox"
            colX={[199, 305, 411, 517]}
            size={[1440, 453]}
            top={235}
            cols={states}
            rows={[...rows]}
            cell={(r, c) => (
                // FigCraft clips the focus ring at the component bounds, so only the right edge shows.
                <div className={cn(states[c] === 'Focus' && 'overflow-hidden')} data-force={forceOf(states[c])}>
                    <Checkbox
                        label="Dine in"
                        checked={r === 0 ? false : r === 1 ? true : 'indeterminate'}
                        disabled={states[c] === 'Disabled'}
                    />
                </div>
            )}
        />
    );
}

function RadioSet() {
    const states = ['Default', 'Hover', 'Focus', 'Disabled'];

    return (
        <Block
            title="Radio"
            colX={[199, 328, 457, 586]}
            size={[1440, 405]}
            top={235}
            cols={states}
            rows={['Off', 'On']}
            cell={(r, c) => (
                <div className={cn(states[c] === 'Focus' && 'overflow-hidden')} data-force={forceOf(states[c])}>
                    <RadioGroup
                        value={r === 1 ? 'x' : ''}
                        options={[{ value: 'x', label: 'Takeaway', disabled: states[c] === 'Disabled' }]}
                    />
                </div>
            )}
        />
    );
}

function SwitchSet() {
    const rows = ['Off', 'On'].flatMap((o) => ['SM', 'MD'].map((s) => [o, s] as const));
    const states = ['Default', 'Hover', 'Focus', 'Disabled'];

    return (
        <Block
            title="Switch"
            colX={[199, 346, 493, 640]}
            size={[1440, 543]}
            top={269}
            cols={states}
            rows={rows.map(([o, s]) => `${o} / ${s}`)}
            cell={(r, c) => {
                const [o, s] = rows[r];
                const on = o === 'On';
                const st = states[c];
                return (
                    <div className="flex items-center gap-2.5" data-force={forceOf(st)}>
                        <Switch aria-label="Available" size={s.toLowerCase() as 'sm'} checked={on} disabled={st === 'Disabled'} />
                        <span className={cn('text-body', st === 'Disabled' && 'opacity-50')}>Available</span>
                    </div>
                );
            }}
        />
    );
}

function InputSet() {
    const states = ['Default', 'Hover', 'Focus', 'Filled', 'Error', 'Disabled'];
    const sizes = ['SM', 'MD', 'LG'] as const;

    return (
        <Block
            title="Input"
            colX={[199, 511, 823, 1135, 1447, 1759]}
            size={[2220, 611]}
            top={261}
            cols={states}
            rows={[...sizes]}
            cell={(r, c) => {
                const st = states[c];
                return (
                    // FigCraft clips the focus ring at the component bounds.
                    <div className={cn('w-[280px]', st === 'Focus' && 'overflow-hidden')} data-force={forceOf(st)}>
                        <Input
                            label="Customer name"
                            size={sizes[r].toLowerCase() as 'sm'}
                            leading={<UserIcon />}
                            placeholder="Enter customer name"
                            defaultValue={st === 'Filled' ? 'Tazrin Nahar' : undefined}
                            error={st === 'Error'}
                            disabled={st === 'Disabled'}
                        />
                    </div>
                );
            }}
        />
    );
}

function TextareaSet() {
    const states = ['Default', 'Hover', 'Focus', 'Error', 'Disabled'];

    return (
        <Block
            title="Textarea"
            colX={[199, 531, 863, 1195, 1527]}
            size={[2220, 420]}
            top={175}
            cols={states}
            cell={(_, c) => {
                const st = states[c];
                return (
                    <div className={cn('w-[300px]', st === 'Focus' && 'overflow-hidden')} data-force={forceOf(st)}>
                        <Textarea
                            label="Kitchen note"
                            placeholder="Add a note for the kitchen"
                            defaultValue={st === 'Error' ? 'Less spicy, no onion' : undefined}
                            error={st === 'Error' ? 'Keep notes under 120 characters' : undefined}
                            disabled={st === 'Disabled'}
                            className="h-24 resize-none"
                        />
                    </div>
                );
            }}
        />
    );
}

function SelectSet() {
    const states = ['Default', 'Hover', 'Focus', 'Open', 'Disabled'];
    const sizes = ['SM', 'MD'] as const;

    return (
        <Block
            title="Select"
            colX={[199, 320, 441, 560, 752]}
            size={[2220, 771]}
            top={235}
            cols={states}
            rows={[...sizes]}
            cell={(r, c) => {
                const st = states[c];
                const open = st === 'Open';
                return (
                    // FigCraft clips the focus ring at the component bounds.
                    <div className={cn('flex flex-col items-start gap-1.5', st === 'Focus' && 'overflow-hidden')} data-force={forceOf(st)}>
                        <Select value="today">
                            <SelectTrigger
                                size={r === 0 ? 'sm' : 'default'}
                                disabled={st === 'Disabled'}
                                // The open list is a portal; marking the trigger open shows its own open styles.
                                data-state={open ? 'open' : undefined}
                                className="w-auto"
                            >
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="today">Today</SelectItem>
                            </SelectContent>
                        </Select>
                        {/* The open list is a portal overlay in the app; keep its room so the rows size like the reference. */}
                        {open && <div className="h-[164px] w-[160px]" />}
                    </div>
                );
            }}
        />
    );
}

function SearchBarSet() {
    const states = ['Default', 'Hover', 'Focus', 'Filled'];

    return (
        <Block
            title="Search Bar"
            colX={[199, 665, 1131, 1597]}
            size={[2220, 441]}
            top={235}
            cols={states}
            rows={['On', 'Off']}
            cell={(r, c) => (
                <Forced state={states[c]}>
                <SearchBar
                    className="w-[434px]"
                    defaultValue={states[c] === 'Filled' ? 'Biryani' : ''}
                    shortcut={r === 0 ? '⌘ K' : undefined}
                />
                </Forced>
            )}
        />
    );
}

/** Really focuses one input inside, so the component's own focus style shows (the manifest sets keep_focus). */
function FocusCell({ active, index, children }: { active: boolean; index: number; children: React.ReactNode }) {
    const ref = React.useRef<HTMLDivElement>(null);
    React.useEffect(() => {
        if (active) ref.current?.querySelectorAll('input')[index]?.focus();
    }, [active, index]);

    return (
        <div ref={ref} className="contents">
            {children}
        </div>
    );
}

function PinInputSet() {
    const states = ['Default', 'Focus', 'Filled', 'Error', 'Disabled'];
    const filled = [0, 3, 6, 6, 0];

    return (
        <Block
            title="PIN Input"
            colX={[199, 569, 939, 1309, 1679]}
            size={[2220, 410]}
            top={201}
            cols={states}
            cell={(_, c) => {
                const st = states[c];
                return (
                    <FocusCell active={st === 'Focus'} index={3}>
                    <PinInput
                        value={'123456'.slice(0, filled[c])}
                        onChange={() => {}}
                        disabled={st === 'Disabled'}
                        error={st === 'Error'}
                        label={
                            <span className="flex w-[338px] items-baseline justify-between text-body-strong">
                                PIN <span className="text-caption font-normal text-muted-foreground">6 digits</span>
                            </span>
                        }
                        helper={
                            st === 'Error' && (
                                <span className="flex items-center gap-1.5">
                                    <AlertIcon className="size-3.5" aria-hidden />
                                    Incorrect PIN. 2 attempts left.
                                </span>
                            )
                        }
                    />
                    </FocusCell>
                );
            }}
        />
    );
}

function QuantityStepperSet() {
    const states = ['Default', 'Hover', 'Focus', 'Disabled'];
    const sizes = ['SM', 'MD'] as const;

    return (
        <Block
            title="Quantity Stepper"
            colX={[199, 332, 465, 598]}
            size={[2220, 427]}
            top={235}
            cols={states}
            rows={[...sizes]}
            cell={(r, c) => (
                <Forced state={states[c]}>
                    <QuantityStepper value={2} onChange={() => {}} size={r === 0 ? 'sm' : 'md'} disabled={states[c] === 'Disabled'} />
                </Forced>
            )}
        />
    );
}

function ImageUploadSet() {
    const states = ['Empty', 'Filled', 'Dragging', 'Error'];

    return (
        <Block
            title="Image Upload"
            colX={[199, 703, 1207, 1711]}
            size={[2220, 500]}
            top={175}
            cols={states}
            cell={(_, c) => (
                <div className="w-[472px]">
                    <ImageUpload onFile={() => {}} error={states[c] === 'Error' ? 'burger-photo.png is 4.8 MB. Use a file up to 2 MB.' : undefined} />
                </div>
            )}
        />
    );
}

function TabsSet() {
    const styles = ['pill', 'underline', 'segmented'] as const;
    const states = ['Default', 'Hover', 'Active', 'Focus', 'Disabled'];

    return (
        <Block
            title="Tabs"
            colX={[199, 308, 417, 526, 635]}
            size={[3522, 481]}
            top={235}
            cols={states}
            rows={styles.map((v) => v[0].toUpperCase() + v.slice(1))}
            cell={(r, c) => {
                const st = states[c];
                const variant = styles[r];
                return (
                    <Forced state={st}>
                    <Tabs
                        label="Dine in"
                        variant={variant}
                        value={st === 'Active' ? 'a' : ''}
                        items={[{ value: 'a', label: 'Dine in', disabled: st === 'Disabled' }]}
                        // The list chrome (segmented tray, underline rule) belongs to the screen, the reference shows the bare tab.
                        className="[&_[role=tablist]]:border-b-0 [&_[role=tablist]]:bg-transparent [&_[role=tablist]]:p-0"
                    />
                    </Forced>
                );
            }}
        />
    );
}

function PaginationSet() {
    const types = ['Page', 'Prev', 'Next', 'Ellipsis'] as const;
    const states = ['Default', 'Hover', 'Focus', 'Active', 'Disabled'];

    return (
        <Block
            title="Pagination"
            colX={[199, 263, 327, 391, 455]}
            size={[3522, 523]}
            top={209}
            cols={states}
            rows={[...types]}
            cell={(r, c) => {
                const st = states[c];
                const ellipsis = types[r] === 'Ellipsis';
                return (
                    <Forced state={st}>
                    <PageItem
                        aria-label={types[r]}
                        ellipsis={ellipsis}
                        active={st === 'Active' && !ellipsis}
                        disabled={st === 'Disabled' && !ellipsis}
                        className={cn(st === 'Active' && ellipsis && 'border-primary bg-primary', st === 'Disabled' && ellipsis && 'opacity-50')}
                    >
                        {types[r] === 'Page' ? '2' : types[r] === 'Prev' ? <ChevronLeftIcon /> : types[r] === 'Next' ? <ChevronRightIcon /> : '…'}
                    </PageItem>
                    </Forced>
                );
            }}
        />
    );
}

function TableRowSet() {
    const states = ['Default', 'Hover', 'Focus', 'Selected'];
    const widths = [126, 160, 60, 120, 116];
    const head = ['Order', 'Customer', 'Items', 'Status', 'Amount'];
    const cellClass = 'px-0! first:pl-4! last:pr-4!';

    return (
        <Block
            title="Table Row"
            size={[3522, 461]}
            top={235}
            cols={states}
            colX={[199, 813, 1427, 2041]}
            rows={['Header', 'Body']}
            cell={(r, c) => {
                const st = states[c];
                // Rows have no focus style of their own; the reference draws a ring, so this one stays in the kit.
                const style = cn('border-b', st === 'Focus' && 'outline-3 outline-ring/30');
                return (
                    <Forced state={st}>
                    <Table className="w-[582px] table-fixed">
                        {r === 0 ? (
                            <TableHeader>
                                <TableRow className={style}>
                                    {head.map((h, i) => (
                                        <TableHead key={h} className={cellClass} style={{ width: widths[i] }}>
                                            {h}
                                        </TableHead>
                                    ))}
                                </TableRow>
                            </TableHeader>
                        ) : (
                            <TableBody>
                                <TableRow className={cn(style, 'bg-card')} selected={st === 'Selected'}>
                                    <TableCell className={cn(cellClass, 'font-semibold')} style={{ width: widths[0] }}>
                                        #MK10248
                                    </TableCell>
                                    <TableCell className={cellClass} style={{ width: widths[1] }}>
                                        <div className="flex items-center gap-2">
                                            <Avatar size="xs">
                                                <AvatarFallback>TN</AvatarFallback>
                                            </Avatar>
                                            Tazrin Nahar
                                        </div>
                                    </TableCell>
                                    <TableCell className={cn(cellClass, 'text-subtle-foreground')} style={{ width: widths[2] }}>
                                        3
                                    </TableCell>
                                    <TableCell className={cellClass} style={{ width: widths[3] }}>
                                        <Badge tone="warning">Preparing</Badge>
                                    </TableCell>
                                    <TableCell className={cn(cellClass, 'font-semibold')} style={{ width: widths[4] }}>
                                        Rp 125.000
                                    </TableCell>
                                </TableRow>
                            </TableBody>
                        )}
                    </Table>
                    </Forced>
                );
            }}
        />
    );
}

function StatCardSet() {
    const trends = ['Up', 'Down', 'Neutral'] as const;
    const tone = { Up: 'text-success', Down: 'text-destructive', Neutral: 'text-muted-foreground' };
    const text = { Up: '12%', Down: '4%', Neutral: '0%' };

    return (
        <Block
            title="Stat Card"
            colX={[199, 501, 803]}
            size={[3522, 571]}
            top={261}
            cols={[...trends]}
            rows={['Brand', 'Default']}
            cell={(r, c) => {
                const t = trends[c];
                return (
                    <StatCard
                        className="w-[270px]"
                        variant={r === 0 ? 'brand' : 'default'}
                        label="Total Orders"
                        value="12.5K"
                        icon={<CartIcon />}
                        helper={
                            <span className={cn('inline-flex items-center gap-0.5', r === 1 && tone[t])}>
                                {t === 'Up' && <ArrowUpIcon size={12} className="stroke-[2.4]" />}
                                {t === 'Down' && <ArrowDownIcon size={12} className="stroke-[2.4]" />}
                                {text[t]}
                            </span>
                        }
                    />
                );
            }}
        />
    );
}

function CardSet() {
    const variants = ['default', 'outline', 'elevated', 'brand', 'inverse'] as const;

    return (
        <Block
            title="Card"
            size={[2664, 549]}
            top={235}
            cols={variants.map((v) => v[0].toUpperCase() + v.slice(1))}
            colX={[199, 531, 863, 1195, 1527]}
            rows={['MD', 'LG']}
            cell={(r, c) => {
                const muted = variants[c] === 'brand' || variants[c] === 'inverse' ? 'opacity-80' : 'text-muted-foreground';
                return (
                    <Card variant={variants[c]} padding={r === 0 ? 'md' : 'lg'} className="w-[300px]">
                        <h4 className="text-h4">Recent Orders</h4>
                        <p className={cn('text-body', muted)}>4 orders in the last 2 hours</p>
                    </Card>
                );
            }}
        />
    );
}

function PageHeaderSet() {
    const actions = ['None', 'One', 'Two'];
    const see = (
        <Button variant="link" size="sm">
            See All
            <ArrowRightIcon />
        </Button>
    );

    return (
        <Block
            title="Page Header"
            size={[2664, 357]}
            top={227}
            cols={actions}
            colX={[199, 1019, 1838]}
            cell={(_, c) => (
                <PageHeader
                    className="w-[788px]"
                    title="Explore Categories"
                    actions={
                        c === 0 ? undefined : c === 1 ? (
                            see
                        ) : (
                            <>
                                <Select value="today">
                                    <SelectTrigger size="sm" className="w-auto">
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="today">Today</SelectItem>
                                    </SelectContent>
                                </Select>
                                {see}
                            </>
                        )
                    }
                />
            )}
        />
    );
}

function EmptyStateSet() {
    const kinds = ['no-data', 'no-results', 'error'] as const;
    const copy = [
        ['No orders yet', 'New orders from the counter and delivery apps appear here.', 'Create order'],
        ['No matching orders', 'Try another order number or clear the status filter.', 'Clear filter'],
        ['Orders could not load', 'Check the outlet connection, then retry.', 'Retry'],
    ];

    return (
        <Block
            title="Empty State"
            size={[2664, 539]}
            top={201}
            cols={['No data', 'No results', 'Error']}
            colX={[199, 551, 903]}
            cell={(_, c) => (
                <EmptyState
                    className="w-[320px] rounded-xl bg-card p-6 shadow-e1"
                    kind={kinds[c]}
                    title={copy[c][0]}
                    description={copy[c][1]}
                    action={
                        <Button variant={c === 0 ? 'primary' : 'secondary'} size="sm">
                            {c === 0 && <PlusIcon />}
                            {copy[c][2]}
                        </Button>
                    }
                />
            )}
        />
    );
}

function LogoSet() {
    return (
        <Block
            title="Logo"
            size={[1440, 595]}
            top={209}
            cols={['Mark', 'Full']}
            rows={['Transparent', 'Tile']}
            cell={(r, c) => <Logo variant={c === 0 ? 'mark' : 'full'} background={r === 0 ? 'transparent' : 'tile'} />}
        />
    );
}

function ToastSet() {
    const tones = ['neutral', 'success', 'warning', 'danger'] as const;
    const message = ['Menu synced to all outlets', 'Order #MK10248 sent to kitchen', 'Cheese Burger is running low', 'Card payment declined'];

    return (
        <Block
            title="Toast"
            colX={[199, 500, 836, 1156]}
            size={[2012, 373]}
            top={227}
            cols={['Neutral', 'Success', 'Warning', 'Danger']}
            cell={(_, c) => (
                <Toast tone={tones[c]} action="Undo">
                    {message[c]}
                </Toast>
            )}
        />
    );
}

function DialogSet() {
    const widths = { SM: 400, MD: 560, LG: 720 } as const;
    const sizes = Object.keys(widths) as (keyof typeof widths)[];

    return (
        <Block
            title="Dialog"
            size={[2012, 707]}
            top={235}
            cols={sizes}
            colX={[199, 631, 1223]}
            rows={['Default', 'Destructive']}
            cell={(r, c) => {
                const destructive = r === 1;
                return (
                    // The app dialog is a portal over a scrim; the card itself is what the reference shows.
                    <Dialog open>
                        <div className={cn(dialogSurface, 'relative')} style={{ width: widths[sizes[c]] }}>
                            <DialogHeader>
                                <DialogTitle>{destructive ? 'Cancel order #MK10248?' : 'Add note to order'}</DialogTitle>
                                <DialogDescription>{destructive ? 'The kitchen stops preparing it and the customer gets a refund.' : 'The kitchen sees this note on the ticket.'}</DialogDescription>
                            </DialogHeader>
                            <DialogFooter>
                                <Button variant="secondary">{destructive ? 'Keep order' : 'Cancel'}</Button>
                                <Button variant={destructive ? 'destructive' : 'primary'}>{destructive ? 'Cancel order' : 'Save note'}</Button>
                            </DialogFooter>
                            <DialogCloseButton />
                        </div>
                    </Dialog>
                );
            }}
        />
    );
}

function NavItemSet() {
    const states = ['Default', 'Hover', 'Active', 'Focus', 'Disabled'];
    const rows = [
        ['False', 'Default'],
        ['False', 'Danger'],
        ['True', 'Default'],
        ['True', 'Danger'],
    ] as const;

    return (
        <Block
            title="Nav Item"
            size={[3522, 681]}
            top={295}
            fill="#FFFFFF"
            cols={states}
            colX={[199, 439, 679, 919, 1159]}
            rows={rows.map((r) => r.join(' / '))}
            cell={(r, c) => {
                const [collapsed, tone] = rows[r];
                const st = states[c];
                const danger = tone === 'Danger';
                const Icon = danger ? LogoutIcon : HomeIcon;
                return (
                    <SidebarProvider className="contents">
                        {/* group + data-collapsible is how the Sidebar tells its buttons to fold to an icon */}
                        <div className="group" data-force={forceOf(st)} data-collapsible={collapsed === 'True' ? 'icon' : undefined} style={{ width: collapsed === 'True' ? 48 : 208 }}>
                            <SidebarMenuButton
                                tone={danger ? 'danger' : undefined}
                                isActive={st === 'Active'}
                                disabled={st === 'Disabled'}
                                                            >
                                <Icon filled={st === 'Active' && !danger} />
                                <span>{danger ? 'Log out' : 'Dashboard'}</span>
                            </SidebarMenuButton>
                        </div>
                    </SidebarProvider>
                );
            }}
        />
    );
}

function NavGroupSet() {
    const states = ['Default', 'Hover', 'Current', 'Focus'];
    const rows = [
        ['1', 'False'],
        ['1', 'True'],
        ['2', 'False'],
        ['2', 'True'],
    ] as const;

    return (
        <Block
            title="Nav Group"
            size={[3522, 639]}
            top={269}
            cols={states}
            colX={[199, 439, 679, 919]}
            rows={rows.map((r) => r.join(' / '))}
            cell={(r, c) => {
                const st = states[c];
                const Chevron = rows[r][1] === 'True' ? ChevronUpIcon : ChevronDownIcon;
                if (rows[r][0] === '2')
                    return (
                        <SidebarProvider className="contents">
                            <div className="w-[208px]" data-force={forceOf(st)}>
                                <SubGroupButton title="Stock" current={st === 'Current'} data-state={rows[r][1] === 'True' ? 'open' : 'closed'} />
                            </div>
                        </SidebarProvider>
                    );
                return (
                    <SidebarProvider className="contents">
                        <div className="w-[208px]" data-force={forceOf(st)}>
                            <SidebarMenuButton tone={st === 'Current' ? 'current' : undefined}>
                                <CartIcon />
                                <span className="flex flex-1 items-center gap-1">
                                    <span className="flex-1 truncate">POS</span>
                                    <Chevron className="size-4 shrink-0" />
                                </span>
                            </SidebarMenuButton>
                        </div>
                    </SidebarProvider>
                );
            }}
        />
    );
}

function NavSubItemSet() {
    const states = ['Default', 'Hover', 'Active', 'Focus', 'Disabled'];

    return (
        <Block
            title="Nav Sub Item"
            size={[3522, 445]}
            top={235}
            cols={states}
            colX={[199, 439, 679, 919, 1159]}
            rows={['1', '2']}
            cell={(r, c) => {
                const st = states[c];
                return (
                    <div className="w-[208px]" data-force={forceOf(st)}>
                        <SidebarMenuSubButton
                            level={r === 1 ? 2 : 1}
                            isActive={st === 'Active'}
                            aria-disabled={st === 'Disabled' || undefined}
                                                    >
                            <span>Order History</span>
                        </SidebarMenuSubButton>
                    </div>
                );
            }}
        />
    );
}

/** The design's nav tree (FigCraft NAV_TREE), Dashboard current. */
const kitNav: ServerNavItem[] = [
    { title: 'Dashboard', icon: 'home', href: '/dev/kit' },
    { title: 'POS', icon: 'cart', children: ['POS Menu', 'Menu List', 'Order TV Display', 'Kitchen Display', 'Order History', 'Shift Logs'].map((title) => ({ title, icon: null, href: `/dev/kit#${title}` })) },
    { title: 'Reports', icon: 'reports', children: ['Sales Report', 'Attendance', 'Insights & Forecast'].map((title) => ({ title, icon: null, href: `/dev/kit#${title}` })) },
    { title: 'Master Data', icon: 'data', children: [{ title: 'Master Ingredients', icon: null, href: '/dev/kit#mi' }] },
    { title: 'Settings', icon: 'settings', href: '/dev/kit#settings' },
];

/** The real Sidebar, taken out of the fixed page layout (-ml cancels its 18px page gutter) and pinned to the 921px card the design draws. */
function SidebarSet() {
    return (
        <Block
            title="Sidebar"
            size={[2664, 1198]}
            top={175}
            cols={['Expanded', 'Collapsed', 'Mobile sheet']}
            colX={[199, 463, 575]}
            cell={(_, c) =>
                c === 2 ? (
                    <SidebarProvider className="contents">
                        <Sidebar collapsible="none" className="h-[921px] w-[280px] rounded-[20px] shadow-e4">
                            <SidebarInner nav={kitNav} sheet />
                        </Sidebar>
                    </SidebarProvider>
                ) : (
                    <SidebarProvider key={c} defaultOpen={c === 0} className="contents">
                        <div className="[&_[data-slot=sidebar]>div:first-child]:hidden">
                            <Sidebar collapsible="icon" variant="inset" className="relative! inset-0! z-0! -ml-[18px] h-[921px]! py-0!">
                                <SidebarInner nav={kitNav} />
                            </Sidebar>
                        </div>
                    </SidebarProvider>
                )
            }
        />
    );
}

export const kitSets: Record<string, React.ComponentType> = {
    button: ButtonSet,
    'icon-button': IconButtonSet,
    badge: BadgeSet,
    avatar: AvatarSet,
    checkbox: CheckboxSet,
    radio: RadioSet,
    switch: SwitchSet,
    input: InputSet,
    textarea: TextareaSet,
    select: SelectSet,
    'search-bar': SearchBarSet,
    'pin-input': PinInputSet,
    'quantity-stepper': QuantityStepperSet,
    'image-upload': ImageUploadSet,
    tabs: TabsSet,
    pagination: PaginationSet,
    'table-row': TableRowSet,
    'stat-card': StatCardSet,
    card: CardSet,
    'page-header': PageHeaderSet,
    'empty-state': EmptyStateSet,
    logo: LogoSet,
    toast: ToastSet,
    dialog: DialogSet,
    'nav-item': NavItemSet,
    'nav-group': NavGroupSet,
    'nav-sub-item': NavSubItemSet,
    sidebar: SidebarSet,
};
