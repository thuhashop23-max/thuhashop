import React, { useEffect, useState } from 'react';
import { apiClient } from '../../api/client';
import { CustomPage, PageBlock } from '../../types';
import { PageBlockRenderer } from '../../components/builder/PageBlockRenderer';
import {
    HomeHeroCarouselSection,
    HomeBentoShowcaseSection,
    HomeProgramsTabsSection,
    HomeSuccessShowcaseBlock,
    HomeStatsCtaSection,
} from '../../components/home/HomeSections';

export const HomePage: React.FC = () => {
    const [pageConfig, setPageConfig] = useState<CustomPage | null>(null);

    useEffect(() => {
        apiClient
            .get('/pages/home')
            .then((res) => {
                if (res.data?.page) {
                    setPageConfig(res.data.page);
                }
            })
            .catch(() => {});
    }, []);

    const blocks: PageBlock[] = Array.isArray(pageConfig?.blocks) ? pageConfig!.blocks : [];
    const usesLiveHomeBlocks = blocks.some((b) =>
        [
            'home_hero_carousel',
            'home_bento_showcase',
            'home_programs_tabs',
            'home_success_showcase',
            'home_stats_cta',
        ].includes(b.type)
    );

    if (blocks.length > 0 && usesLiveHomeBlocks) {
        return (
            <div className="bg-white dark:bg-slate-950 text-slate-900 dark:text-slate-100 font-sans pb-20">
                {pageConfig?.custom_css && <style>{pageConfig.custom_css}</style>}
                {blocks.map((block) => (
                    <PageBlockRenderer key={block.id} block={block} isBuilder={false} />
                ))}
            </div>
        );
    }

    return (
        <div className="bg-white dark:bg-slate-950 text-slate-900 dark:text-slate-100 font-sans pb-20">
            <HomeHeroCarouselSection />
            <HomeBentoShowcaseSection />
            <HomeProgramsTabsSection />
            <HomeSuccessShowcaseBlock />
            <HomeStatsCtaSection />
        </div>
    );
};
