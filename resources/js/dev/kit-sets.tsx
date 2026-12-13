import * as React from 'react';

import { AlertIcon, ArrowRightIcon, BellIcon, HeartIcon, PlusIcon, PrinterIcon, UserIcon } from '@/components/icons';
import { IconButton } from '@/components/maple/icon-button';
import { ImageUpload } from '@/components/maple/image-upload';
import { PinInput } from '@/components/maple/pin-input';
import { QuantityStepper } from '@/components/maple/quantity-stepper';
import { SearchBar } from '@/components/maple/search-bar';
import { Avatar, AvatarFallback } from '@/components/ui/avatar';
import { Badge } from '@/components/ui/badge';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { RadioGroup } from '@/components/ui/radio-group';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Switch } from '@/components/ui/switch';
import { Textarea } from '@/components/ui/textarea';
import { Button } from '@/components/ui/button';
import { cn } from '@/lib/utils';

import { Block } from './kit-block';

/** Each set mirrors one FigCraft component-set block (docs/design/1x/components/<name>.png). States are forced with the same utilities the component uses for :hover / :active / :focus-visible. */
const ring = 'ring-3 ring-ring/30';

const buttonStates: Record<string, Record<string, string>> = {
    Hover: { primary: 'bg-primary-hover', secondary: 'bg-maple-100', outline: 'bg-secondary', ghost: 'bg-accent', destructive: 'bg-error-600', link: 'underline', inverse: 'bg-neutral-800' },
    Pressed: { primary: 'bg-maple-800 shadow-none', secondary: 'bg-neutral-200', outline: 'bg-neutral-100', ghost: 'bg-maple-200', destructive: 'bg-error-700', link: '', inverse: 'bg-neutral-700' },
};

function ButtonSet() {
    const variants = ['Primary', 'Secondary', 'Outline', 'Ghost', 'Destructive', 'Link', 'Inverse'] as const;
    const sizes = ['SM', 'MD', 'LG'] as const;
    const states = ['Default', 'Hover', 'Pressed', 'Focus', 'Disabled', 'Loading'];
    const rows = variants.flatMap((v) => sizes.map((s) => [v, s] as const));

    return (
        <Block
            title="Button"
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
                const button = (
                    <Button
                        variant={variant}
                        size={size}
                        disabled={st === 'Disabled'}
                        loading={st === 'Loading'}
                        className={cn(buttonStates[st]?.[variant], st === 'Focus' && cn(ring, variant === 'outline' && 'border-transparent -mx-px'))}
                    >
                        {s === 'SM' ? 'Add' : 'View Menu'}
                        <Trailing />
                    </Button>
                );
                // The reference Loading cells have no spinner, so keep their width; the button grows past it into the masked area.
                return st === 'Loading' ? <div style={{ width: s === 'SM' ? 67 : 144 }}>{button}</div> : button;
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
    const hover = { solid: 'bg-primary-hover', soft: 'bg-accent', outline: 'bg-secondary', ghost: 'bg-accent' };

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
                    <IconButton
                        aria-label={v}
                        variant={variant}
                        size={s.toLowerCase() as 'sm'}
                        icon={<Icon />}
                        disabled={st === 'Disabled'}
                        className={cn(st === 'Hover' && hover[variant], st === 'Pressed' && (variant === 'solid' ? 'bg-maple-800' : hover[variant]), st === 'Focus' && ring)}
                    />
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
                <div className={cn(states[c] === 'Focus' && 'overflow-hidden')}>
                    <Checkbox
                        label="Dine in"
                        checked={r === 0 ? false : r === 1 ? true : 'indeterminate'}
                        disabled={states[c] === 'Disabled'}
                        className={cn(states[c] === 'Hover' && (r === 0 ? 'border-maple-300' : 'border-primary-hover! bg-primary-hover!'), states[c] === 'Focus' && ring)}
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
                <div className={cn(states[c] === 'Focus' && 'overflow-hidden')}>
                    <RadioGroup
                        value={r === 1 ? 'x' : ''}
                        options={[{ value: 'x', label: 'Takeaway', disabled: states[c] === 'Disabled' }]}
                        className={cn(states[c] === 'Hover' && (r === 0 ? '[&_button]:border-maple-300' : '[&_button]:border-primary-hover!'), states[c] === 'Focus' && '[&_button]:ring-3 [&_button]:ring-ring/30')}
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
                    <div className="flex items-center gap-2.5">
                        <Switch
                            aria-label="Available"
                            size={s.toLowerCase() as 'sm'}
                            checked={on}
                            disabled={st === 'Disabled'}
                            className={cn(st === 'Hover' && (on ? 'bg-primary-hover!' : 'bg-neutral-300!'), st === 'Focus' && ring)}
                        />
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
                    <div className={cn('w-[280px]', st === 'Focus' && 'overflow-hidden')}>
                        <Input
                            label="Customer name"
                            size={sizes[r].toLowerCase() as 'sm'}
                            leading={<UserIcon />}
                            placeholder="Enter customer name"
                            defaultValue={st === 'Filled' ? 'Tazrin Nahar' : undefined}
                            error={st === 'Error'}
                            disabled={st === 'Disabled'}
                            className={cn(st === 'Hover' && 'border-neutral-300', st === 'Focus' && 'border-ring ring-3 ring-ring/30')}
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
                    <div className={cn('w-[300px]', st === 'Focus' && 'overflow-hidden')}>
                        <Textarea
                            label="Kitchen note"
                            placeholder="Add a note for the kitchen"
                            defaultValue={st === 'Error' ? 'Less spicy, no onion' : undefined}
                            error={st === 'Error' ? 'Keep notes under 120 characters' : undefined}
                            disabled={st === 'Disabled'}
                            className={cn('h-24 resize-none', st === 'Hover' && 'border-neutral-300', st === 'Focus' && 'border-ring ring-3 ring-ring/30')}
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
                    <div className={cn('flex flex-col items-start gap-1.5', st === 'Focus' && 'overflow-hidden')}>
                        <Select value="today">
                            <SelectTrigger
                                size={r === 0 ? 'sm' : 'default'}
                                disabled={st === 'Disabled'}
                                className={cn('w-auto', st === 'Hover' && 'bg-secondary', (st === 'Focus' || open) && 'border-transparent ring-3 ring-ring/30', open && '[&_svg]:rotate-180')}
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
                <SearchBar
                    className={cn('w-[434px]', states[c] === 'Hover' && 'border-input', states[c] === 'Focus' && 'ring-3 ring-ring/30')}
                    defaultValue={states[c] === 'Filled' ? 'Biryani' : ''}
                    shortcut={r === 0 ? '⌘ K' : undefined}
                />
            )}
        />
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
                        className={cn(st === 'Focus' && '[&_input:nth-child(4)]:border-ring [&_input:nth-child(4)]:ring-3 [&_input:nth-child(4)]:ring-ring/30')}
                    />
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
                <QuantityStepper
                    value={2}
                    onChange={() => {}}
                    size={r === 0 ? 'sm' : 'md'}
                    disabled={states[c] === 'Disabled'}
                    className={cn(states[c] === 'Hover' && '[&_button:last-child]:bg-primary-hover', states[c] === 'Focus' && ring)}
                />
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
};
