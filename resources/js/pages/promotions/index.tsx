import { Head } from '@inertiajs/react';
import { useState } from 'react';
import type { CatalogItem } from '@/components/menu/bundle-list';
import { DiscountList } from '@/components/menu/discount-list';
import { BannerSection } from '@/components/settings/banner-section';
import type { BannerData } from '@/components/settings/banner-slide-sheet';
import { Tabs } from '@/components/ui/tabs';
import type { MenuDiscount } from '@/lib/menu-discounts';

type Props = { now: string; discounts: MenuDiscount[] | null; catalog: CatalogItem[]; categories: { id: number; name: string }[]; banner: BannerData | null };

/** Discounts and Banner; a user with only one of them gets that screen and no switch. */
export default function Promotions({ now, discounts, catalog, categories, banner }: Props) {
    const [tab, setTab] = useState(() => new URLSearchParams(window.location.search).get('tab') ?? 'discounts');
    const tabs = [
        discounts && { value: 'discounts', label: `Discounts ${discounts.length}` },
        banner && { value: 'banner', label: 'Banner' },
    ].filter((t) => !!t);
    const views = tabs.length > 1 && <Tabs label="Promotions" value={banner && tab === 'banner' ? 'banner' : 'discounts'} onValueChange={setTab} items={tabs} />;
    if (discounts && (tab !== 'banner' || !banner)) return <DiscountList now={now} discounts={discounts} catalog={catalog} categories={categories} views={views} />;

    return (
        banner && (
            <>
                <Head title="Promotions" />
                <div className="pos-touch flex flex-1 flex-col gap-5 px-4 pb-4 md:px-0 md:pb-px">
                    <div className="flex flex-col gap-1">
                        <h1 className="text-h1 text-foreground">Promotions</h1>
                        <p className="text-body text-muted-foreground">The banner on the QR menu · changes are live at once</p>
                    </div>
                    {views}
                    <BannerSection data={banner} />
                </div>
            </>
        )
    );
}
