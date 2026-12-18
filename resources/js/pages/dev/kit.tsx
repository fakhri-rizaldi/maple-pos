import { Head, usePage } from '@inertiajs/react';
import { BagIcon, BellIcon, PlusIcon, SoupIcon, TrashIcon } from '@/components/icons';
import * as React from 'react';
import { toast } from 'sonner';

import { EmptyState } from '@/components/maple/empty-state';
import { IconButton } from '@/components/maple/icon-button';
import { ImageUpload } from '@/components/maple/image-upload';
import { Logo } from '@/components/maple/logo';
import { Money } from '@/components/maple/money';
import { PageHeader } from '@/components/maple/page-header';
import { PinInput } from '@/components/maple/pin-input';
import { QuantityStepper } from '@/components/maple/quantity-stepper';
import { SearchBar } from '@/components/maple/search-bar';
import { StatCard } from '@/components/maple/stat-card';
import { Avatar, AvatarFallback } from '@/components/ui/avatar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Pagination } from '@/components/ui/pagination';
import { RadioGroup } from '@/components/ui/radio-group';
import { SegmentedToggle } from '@/components/ui/segmented-toggle';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle, SheetTrigger } from '@/components/ui/sheet';
import { Switch } from '@/components/ui/switch';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Tabs } from '@/components/ui/tabs';
import { Textarea } from '@/components/ui/textarea';
import { kitSets } from '@/dev/kit-sets';
import { formatRupiah, parseDiscount } from '@/lib/money';

const tones = ['neutral', 'primary', 'success', 'warning', 'danger', 'info'] as const;
const appearances = ['soft', 'solid', 'outline'] as const;
const variants = ['primary', 'secondary', 'outline', 'ghost', 'destructive', 'link'] as const;

function Section({ title, children }: { title: string; children: React.ReactNode }) {
    return (
        <section className="flex flex-col gap-4 rounded-xl bg-card p-6 shadow-e1">
            <h2 className="text-h3">{title}</h2>
            <div className="flex flex-wrap items-start gap-4">{children}</div>
        </section>
    );
}

const discountCases = ['10%', '7.000', 'abc'];

function describeDiscount(input: string) {
    const d = parseDiscount(input);
    return `parseDiscount('${input}') = ${d ? `${d.type} ${d.value}` : 'invalid'}`;
}

export default function Kit() {
    const set = new URLSearchParams(usePage().url.split('?')[1]).get('set');
    const KitSet = set ? kitSets[set] : undefined;
    const [dark, setDark] = React.useState(false);
    const [pin, setPin] = React.useState('');
    const [qty, setQty] = React.useState(2);
    const [page, setPage] = React.useState(3);
    const [photo, setPhoto] = React.useState<string>();
    const [radio, setRadio] = React.useState('dine-in');
    const [unit, setUnit] = React.useState<'rp' | '%'>('rp');

    if (KitSet) return <KitSet />;

    return (
        <div className={dark ? 'dark' : undefined}>
            <Head title="Component kit" />
            <div className="min-h-screen bg-canvas p-8 text-foreground">
                <div className="mx-auto flex max-w-6xl flex-col gap-6">
                    <div className="flex items-center justify-between">
                        <h1 className="text-h1">Maple component kit</h1>
                        <Switch label="Dark" checked={dark} onCheckedChange={setDark} />
                    </div>

                    <Section title="Button">
                        {variants.map((v) => (
                            <div key={v} className="flex items-center gap-3">
                                {(['sm', 'md', 'lg'] as const).map((s) => (
                                    <Button key={s} variant={v} size={s}>
                                        {v} {s}
                                    </Button>
                                ))}
                            </div>
                        ))}
                        <Button loading>Loading</Button>
                        <Button disabled>Disabled</Button>
                        <Button variant="outline" onClick={() => toast.success('Order sent to the kitchen')}>
                            Show toast
                        </Button>
                    </Section>

                    <Section title="Icon button">
                        {(['solid', 'soft', 'outline', 'ghost'] as const).map((v) => (
                            <div key={v} className="flex items-center gap-2">
                                {(['sm', 'md', 'lg'] as const).map((s) => (
                                    <IconButton key={s} variant={v} size={s} icon={<BellIcon />} aria-label={`${v} ${s}`} />
                                ))}
                            </div>
                        ))}
                    </Section>

                    <Section title="Badge">
                        {appearances.map((a) => (
                            <div key={a} className="flex items-center gap-2">
                                {tones.map((t) => (
                                    <Badge key={t} tone={t} appearance={a}>
                                        {t}
                                    </Badge>
                                ))}
                            </div>
                        ))}
                    </Section>

                    <Section title="Avatar">
                        {(['xs', 'sm', 'md', 'lg', 'xl'] as const).map((s) => (
                            <Avatar key={s} size={s}>
                                <AvatarFallback>AB</AvatarFallback>
                            </Avatar>
                        ))}
                    </Section>

                    <Section title="Checkbox, radio, switch">
                        <Checkbox label="Unchecked" />
                        <Checkbox label="Checked" defaultChecked />
                        <Checkbox label="Indeterminate" checked="indeterminate" />
                        <Checkbox label="Disabled" disabled />
                        <RadioGroup
                            value={radio}
                            onValueChange={setRadio}
                            options={[
                                { value: 'dine-in', label: 'Dine in' },
                                { value: 'takeaway', label: 'Takeaway', description: 'Paid up front' },
                            ]}
                        />
                        <div className="flex flex-col gap-3">
                            <Switch label="Available" defaultChecked />
                            <Switch size="sm" label="Small" />
                        </div>
                    </Section>

                    <Section title="Input, textarea, select">
                        <div className="w-72">
                            <Input label="Name" helper="As shown on receipts" placeholder="Cheese Burger" />
                        </div>
                        <div className="w-72">
                            <Input label="Price" error="Price is required" defaultValue="abc" />
                        </div>
                        <div className="w-72">
                            <Textarea label="Kitchen note" placeholder="No onion, extra cheese" />
                        </div>
                        <div className="w-56">
                            <Select defaultValue="pcs">
                                <SelectTrigger>
                                    <SelectValue placeholder="Unit" />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="pcs">pcs</SelectItem>
                                    <SelectItem value="gram">gram</SelectItem>
                                </SelectContent>
                            </Select>
                        </div>
                    </Section>

                    <Section title="Search bar">
                        <div className="w-96">
                            <SearchBar shortcut="⌘ K" />
                        </div>
                    </Section>

                    <Section title="PIN input">
                        <PinInput label="Staff PIN" value={pin} onChange={setPin} helper="Enter your 6-digit PIN" />
                        <p className="text-body">PIN value: {pin}</p>
                        <PinInput label="Wrong PIN" value="123" onChange={() => {}} error helper="Incorrect PIN. Try again." />
                    </Section>

                    <Section title="Quantity stepper">
                        <QuantityStepper value={qty} onChange={setQty} itemLabel="Cheese Burger" />
                        <QuantityStepper value={qty} onChange={setQty} size="md" itemLabel="Cheese Burger" />
                        <QuantityStepper value={0} onChange={() => {}} disabled />
                    </Section>

                    <Section title="Image upload">
                        <div className="w-[472px]">
                            <ImageUpload value={photo} onFile={(f) => setPhoto(URL.createObjectURL(f))} onRemove={() => setPhoto(undefined)} />
                        </div>
                        <div className="w-[472px]">
                            <ImageUpload onFile={() => {}} error="burger-photo.png is 4.8 MB. Use a file up to 2 MB." />
                        </div>
                    </Section>

                    <Section title="Stat card">
                        <StatCard label="Total orders" value="128" helper="+12%" icon={<BagIcon />} className="w-64" />
                        <StatCard label="Revenue" value={formatRupiah(2480000)} tone="orange" icon={<SoupIcon />} className="w-72" />
                    </Section>

                    <Section title="Segmented toggle">
                        <SegmentedToggle
                            aria-label="Discount unit"
                            value={unit}
                            onValueChange={setUnit}
                            options={[
                                { value: 'rp', label: 'Rp' },
                                { value: '%', label: '%' },
                            ]}
                        />
                    </Section>

                    <Section title="Tabs">
                        <Tabs
                            variant="segmented"
                            items={[
                                { value: 'a', label: 'All', content: 'All orders' },
                                { value: 'b', label: 'Cooking', content: 'Cooking orders' },
                            ]}
                        />
                        <Tabs
                            variant="underline"
                            items={[
                                { value: 'a', label: 'Open', content: 'Open bills' },
                                { value: 'b', label: 'Paid', content: 'Paid bills' },
                            ]}
                        />
                    </Section>

                    <Section title="Table and pagination">
                        <div className="w-full">
                            <Table>
                                <TableHeader>
                                    <TableRow className="h-10 hover:bg-transparent">
                                        <TableHead>Order</TableHead>
                                        <TableHead>Status</TableHead>
                                        <TableHead className="text-right">Total</TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    <TableRow>
                                        <TableCell>T-018</TableCell>
                                        <TableCell><Badge tone="warning">Cooking</Badge></TableCell>
                                        <TableCell className="text-right"><Money amount={162800} /></TableCell>
                                    </TableRow>
                                    <TableRow selected>
                                        <TableCell>T-019</TableCell>
                                        <TableCell><Badge tone="success">Served</Badge></TableCell>
                                        <TableCell className="text-right"><Money amount={54000} /></TableCell>
                                    </TableRow>
                                </TableBody>
                            </Table>
                        </div>
                        <Pagination page={page} pageCount={12} onPageChange={setPage} />
                    </Section>

                    <Section title="Dialog, sheet, toast">
                        <Dialog>
                            <DialogTrigger asChild>
                                <Button variant="outline">Open dialog</Button>
                            </DialogTrigger>
                            <DialogContent>
                                <DialogHeader>
                                    <DialogTitle>Void this order?</DialogTitle>
                                    <DialogDescription>The kitchen has not started cooking, so stock is returned.</DialogDescription>
                                </DialogHeader>
                                <DialogFooter>
                                    <Button variant="outline">Cancel</Button>
                                    <Button variant="destructive">Void order</Button>
                                </DialogFooter>
                            </DialogContent>
                        </Dialog>
                        <Sheet>
                            <SheetTrigger asChild>
                                <Button variant="outline">Open sheet</Button>
                            </SheetTrigger>
                            <SheetContent>
                                <SheetHeader>
                                    <SheetTitle>Order T-018</SheetTitle>
                                    <SheetDescription>Side panel for details.</SheetDescription>
                                </SheetHeader>
                            </SheetContent>
                        </Sheet>
                        <Button variant="outline" onClick={() => toast('Saved')}>Toast</Button>
                    </Section>

                    <Section title="Page header, empty state, logo">
                        <div className="w-full">
                            <PageHeader title="Popular items" subtitle="Best sellers this week" actions={<Button size="sm"><PlusIcon />Add item</Button>} />
                        </div>
                        <EmptyState title="No orders yet" description="New orders appear here." action={<Button>Create order</Button>} />
                        <EmptyState kind="no-results" title="No results" description="Try another search." />
                        <EmptyState kind="error" title="Could not load" action={<Button variant="secondary"><TrashIcon />Retry</Button>} />
                        <Logo />
                        <Logo background="tile" />
                        <Logo variant="full" />
                        <Logo variant="full" background="tile" />
                    </Section>

                    <Section title="Money helpers">
                        <ul className="text-body">
                            <li>formatRupiah(162800) = {formatRupiah(162800)}</li>
                            {discountCases.map((c) => (
                                <li key={c}>{describeDiscount(c)}</li>
                            ))}
                        </ul>
                    </Section>
                </div>
            </div>
        </div>
    );
}
