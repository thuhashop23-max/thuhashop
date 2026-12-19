import React, { useEffect, useState, useMemo } from 'react';
import { Link } from 'react-router-dom';
import { apiClient, getImageUrl } from '../../api/client';
import { SuccessShowcaseItem } from '../../types';
import { Award, ChevronLeft, ChevronRight, Play, Quote, Sparkles, X } from 'lucide-react';

type ShowcaseCategory = 'testimonial' | 'review' | 'result';

interface GroupedShowcase {
    testimonial: SuccessShowcaseItem[];
    review: SuccessShowcaseItem[];
    result: SuccessShowcaseItem[];
}

const TABS: { key: ShowcaseCategory; label: string }[] = [
    { key: 'testimonial', label: 'টেস্টিমোনিয়াল' },
    { key: 'review', label: 'রিভিউ' },
    { key: 'result', label: 'রেজাল্ট' },
];

function extractYouTubeId(url: string): string | null {
    const trimmed = url.trim();
    const match = trimmed.match(
        /(?:youtube\.com\/(?:watch\?v=|embed\/|shorts\/|live\/)|youtu\.be\/)([A-Za-z0-9_-]{11})/
    );
    return match ? match[1] : null;
}

function resolveCardImage(item: SuccessShowcaseItem): string {
    if (item.image_url) {
        return getImageUrl(item.image_url);
    }
    if (item.video_url) {
        const ytId = extractYouTubeId(item.video_url);
        if (ytId) {
            return `https://img.youtube.com/vi/${ytId}/hqdefault.jpg`;
        }
    }
    return '';
}

export const SuccessShowcaseSection: React.FC = () => {
    const [data, setData] = useState<GroupedShowcase>({
        testimonial: [],
        review: [],
        result: [],
    });
    const [loading, setLoading] = useState(true);
    const [activeCategory, setActiveCategory] = useState<ShowcaseCategory>('testimonial');
    const [activeIndex, setActiveIndex] = useState(0);
    const [videoItem, setVideoItem] = useState<SuccessShowcaseItem | null>(null);

    useEffect(() => {
        let mounted = true;
        apiClient
            .get('/success-showcase')
            .then((res) => {
                if (!mounted) return;
                const next: GroupedShowcase = {
                    testimonial: Array.isArray(res.data?.testimonial) ? res.data.testimonial : [],
                    review: Array.isArray(res.data?.review) ? res.data.review : [],
                    result: Array.isArray(res.data?.result) ? res.data.result : [],
                };
                setData(next);

                if (next.testimonial.length > 0) {
                    setActiveCategory('testimonial');
                } else if (next.review.length > 0) {
                    setActiveCategory('review');
                } else if (next.result.length > 0) {
                    setActiveCategory('result');
                }
            })
            .catch(() => {})
            .finally(() => {
                if (mounted) setLoading(false);
            });

        return () => {
            mounted = false;
        };
    }, []);

    const items = data[activeCategory] || [];

    useEffect(() => {
        setActiveIndex(0);
    }, [activeCategory]);

    const safeIndex = items.length > 0 ? ((activeIndex % items.length) + items.length) % items.length : 0;
    const currentItem = items[safeIndex] || null;

    const handlePrev = () => {
        if (items.length <= 1) return;
        setActiveIndex((prev) => (prev - 1 + items.length) % items.length);
    };

    const handleNext = () => {
        if (items.length <= 1) return;
        setActiveIndex((prev) => (prev + 1) % items.length);
    };

    // Build symmetric side strips up to 3 on left and 3 on right without duplicating items on short lists
    const { leftStrips, rightStrips } = useMemo(() => {
        const count = items.length;
        if (count <= 1) {
            return { leftStrips: [], rightStrips: [] };
        }

        const left: { item: SuccessShowcaseItem; index: number; depth: number }[] = [];
        const right: { item: SuccessShowcaseItem; index: number; depth: number }[] = [];
        const used = new Set<number>([safeIndex]);

        for (let depth = 1; depth <= 3; depth++) {
            const rightIdx = (safeIndex + depth) % count;
            if (!used.has(rightIdx)) {
                used.add(rightIdx);
                right.push({ item: items[rightIdx], index: rightIdx, depth });
            }

            const leftIdx = (safeIndex - depth + count) % count;
            if (!used.has(leftIdx)) {
                used.add(leftIdx);
                left.unshift({ item: items[leftIdx], index: leftIdx, depth });
            }
        }

        return { leftStrips: left, rightStrips: right };
    }, [items, safeIndex]);

    const renderStrip = (
        entry: { item: SuccessShowcaseItem; index: number; depth: number },
        side: 'left' | 'right'
    ) => {
        const img = resolveCardImage(entry.item);
        const heightMap: Record<number, string> = {
            1: 'h-[88%]',
            2: 'h-[76%]',
            3: 'h-[64%]',
        };
        const widthMap: Record<number, string> = {
            1: 'w-9 sm:w-12 md:w-14',
            2: 'w-8 sm:w-10 md:w-12',
            3: 'hidden sm:flex sm:w-9 md:w-10',
        };
        const overlapMargin = side === 'left' ? '-mr-2 sm:-mr-3' : '-ml-2 sm:-ml-3';
        const zIndex = 20 - entry.depth * 3;

        return (
            <button
                key={`${side}-${entry.item.id}-${entry.depth}`}
                type="button"
                onClick={() => setActiveIndex(entry.index)}
                title={entry.item.title}
                style={{ zIndex }}
                className={`relative ${heightMap[entry.depth]} ${widthMap[entry.depth]} ${overlapMargin} shrink-0 rounded-xl sm:rounded-2xl overflow-hidden shadow-lg border border-white/15 cursor-pointer group transition-all duration-300 hover:brightness-110`}
            >
                {img ? (
                    <img
                        src={img}
                        alt={entry.item.title}
                        loading="lazy"
                        className="absolute inset-0 w-full h-full object-cover object-center group-hover:scale-105 transition-transform duration-300"
                    />
                ) : (
                    <div className="absolute inset-0 bg-gradient-to-b from-slate-700 to-slate-900" />
                )}
                <div className="absolute inset-0 bg-[#3a2a2d]/70 group-hover:bg-[#3a2a2d]/55 transition-colors" />
                <div
                    className={`relative z-10 h-full w-full flex items-center ${
                        side === 'left' ? 'justify-start pl-2 sm:pl-3' : 'justify-end pr-2 sm:pr-3'
                    }`}
                >
                    <span
                        style={{ writingMode: 'vertical-rl' }}
                        className="rotate-180 text-white/95 font-bold text-xs sm:text-sm tracking-wide truncate max-h-[82%] drop-shadow"
                    >
                        {entry.item.title}
                    </span>
                </div>
            </button>
        );
    };

    const activeImg = currentItem ? resolveCardImage(currentItem) : '';
    const videoYtId = videoItem?.video_url ? extractYouTubeId(videoItem.video_url) : null;

    return (
        <section className="mt-16 sm:mt-24 py-14 sm:py-20 bg-[#F8FAFC] dark:bg-slate-900/50 border-y border-slate-200/70 dark:border-slate-800 overflow-hidden">
            <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                {/* Header */}
                <div className="text-center mb-8 sm:mb-10">
                    <h2 className="text-2xl sm:text-4xl font-extrabold text-slate-900 dark:text-white tracking-tight">
                        সাফল্যের সংক্ষিপ্ত চিত্র
                    </h2>
                    <p className="mt-2 text-sm sm:text-base text-slate-600 dark:text-slate-400">
                        মেডিকেল ও অ্যাডমিশন জয়ে EdGenie-র শিক্ষার্থীদের অর্জন ও অভিজ্ঞতা
                    </p>
                </div>

                {/* Segmented Pill Switcher (টেস্টিমোনিয়াল | রিভিউ | রেজাল্ট) */}
                <div className="flex justify-center mb-10 sm:mb-12">
                    <div className="inline-flex items-center p-1.5 rounded-full bg-[#9bb1c4] dark:bg-slate-800 shadow-[0_10px_25px_-8px_rgba(18,38,51,0.35)]">
                        {TABS.map((tab) => {
                            const isActive = activeCategory === tab.key;
                            return (
                                <button
                                    key={tab.key}
                                    type="button"
                                    onClick={() => setActiveCategory(tab.key)}
                                    className={`px-5 sm:px-8 py-2.5 rounded-full text-xs sm:text-base font-bold transition-all duration-200 cursor-pointer whitespace-nowrap ${
                                        isActive
                                            ? 'bg-[#122633] text-white shadow-md'
                                            : 'text-white/90 hover:text-white'
                                    }`}
                                >
                                    {tab.label}
                                </button>
                            );
                        })}
                    </div>
                </div>

                {/* 3D Stacked Coverflow Carousel */}
                {loading ? (
                    <div className="h-[250px] sm:h-[340px] max-w-2xl mx-auto rounded-3xl bg-slate-200/70 dark:bg-slate-800 animate-pulse" />
                ) : !currentItem ? (
                    <div className="max-w-xl mx-auto py-14 px-6 text-center rounded-3xl bg-white dark:bg-slate-900 border border-slate-200/80 dark:border-slate-800 shadow-xs">
                        <Sparkles className="w-8 h-8 text-slate-300 mx-auto mb-2.5" />
                        <p className="text-sm font-bold text-slate-600 dark:text-slate-300">
                            এই বিভাগে এখনো কোনো কনটেন্ট যুক্ত করা হয়নি
                        </p>
                    </div>
                ) : (
                    <>
                        <div className="relative flex items-center justify-center">
                            <div className="relative flex items-center justify-center h-[230px] sm:h-[320px] md:h-[360px] w-full max-w-4xl">
                                {/* Left Stacked Strips */}
                                <div className="flex items-center h-full shrink-0">
                                    {leftStrips.map((entry) => renderStrip(entry, 'left'))}
                                </div>

                                {/* Center Active Card */}
                                <div
                                    className="relative z-30 h-full w-[270px] sm:w-[440px] md:w-[540px] shrink-0 rounded-2xl sm:rounded-3xl overflow-hidden shadow-[0_24px_55px_-15px_rgba(12,14,20,0.45)] border border-white/20 bg-[#122633] group"
                                >
                                    {activeImg ? (
                                        <img
                                            src={activeImg}
                                            alt={currentItem.title}
                                            className="w-full h-full object-cover object-center transition-transform duration-500 group-hover:scale-[1.02]"
                                        />
                                    ) : (
                                        <div className="w-full h-full bg-gradient-to-br from-[#0f222e] via-[#1b1420] to-[#310a18] p-6 sm:p-10 flex flex-col justify-center">
                                            <Quote className="w-8 h-8 text-[#e81140] mb-3 opacity-90" />
                                            {currentItem.quote && (
                                                <p className="text-sm sm:text-base text-white/95 font-medium leading-relaxed line-clamp-5">
                                                    "{currentItem.quote}"
                                                </p>
                                            )}
                                        </div>
                                    )}

                                    {/* Subtle Dark Gradient Overlay for Legibility */}
                                    <div className="absolute inset-0 bg-gradient-to-t from-black/80 via-black/15 to-transparent pointer-events-none" />

                                    {/* Top-Right Badge if present */}
                                    {currentItem.badge && (
                                        <span className="absolute top-3.5 right-3.5 px-3 py-1 rounded-full bg-[#e81140] text-white text-[11px] font-bold shadow-md">
                                            {currentItem.badge}
                                        </span>
                                    )}

                                    {/* Centered Play Button for Video Testimonials */}
                                    {currentItem.video_url && (
                                        <button
                                            type="button"
                                            onClick={() => setVideoItem(currentItem)}
                                            aria-label={`Play ${currentItem.title}`}
                                            className="absolute inset-0 flex items-center justify-center cursor-pointer group/play"
                                        >
                                            <span className="w-14 h-14 sm:w-20 sm:h-20 rounded-full bg-white/75 backdrop-blur-md shadow-xl flex items-center justify-center transition-transform duration-200 group-hover/play:scale-110">
                                                <Play className="w-6 h-6 sm:w-8 sm:h-8 text-slate-900 fill-slate-900 ml-0.5" />
                                            </span>
                                        </button>
                                    )}

                                    {/* Bottom-Left Title + Subtitle/Quote */}
                                    <div className="absolute bottom-0 inset-x-0 p-4 sm:p-6 text-left pointer-events-none">
                                        {activeImg && currentItem.quote && (
                                            <p className="text-xs sm:text-sm text-white/90 line-clamp-2 mb-2 drop-shadow">
                                                "{currentItem.quote}"
                                            </p>
                                        )}
                                        <h3 className="text-lg sm:text-2xl font-extrabold text-white tracking-tight drop-shadow-md">
                                            {currentItem.title}
                                        </h3>
                                        {currentItem.subtitle && (
                                            <p className="text-xs sm:text-sm text-white/85 font-medium mt-0.5 drop-shadow">
                                                {currentItem.subtitle}
                                            </p>
                                        )}
                                    </div>
                                </div>

                                {/* Right Stacked Strips */}
                                <div className="flex items-center h-full shrink-0">
                                    {rightStrips.map((entry) => renderStrip(entry, 'right'))}
                                </div>

                                {/* Left / Right Arrow Buttons */}
                                {items.length > 1 && (
                                    <>
                                        <button
                                            type="button"
                                            onClick={handlePrev}
                                            aria-label="Previous"
                                            className="absolute left-1 sm:left-4 z-40 w-9 h-9 sm:w-11 sm:h-11 rounded-full bg-white/95 hover:bg-white text-slate-700 shadow-lg flex items-center justify-center transition-transform hover:scale-105 cursor-pointer"
                                        >
                                            <ChevronLeft className="w-5 h-5" />
                                        </button>
                                        <button
                                            type="button"
                                            onClick={handleNext}
                                            aria-label="Next"
                                            className="absolute right-1 sm:right-4 z-40 w-9 h-9 sm:w-11 sm:h-11 rounded-full bg-white/95 hover:bg-white text-slate-700 shadow-lg flex items-center justify-center transition-transform hover:scale-105 cursor-pointer"
                                        >
                                            <ChevronRight className="w-5 h-5" />
                                        </button>
                                    </>
                                )}
                            </div>
                        </div>

                        {/* Pagination Dots */}
                        {items.length > 1 && (
                            <div className="mt-7 flex flex-wrap items-center justify-center gap-2 max-w-xs mx-auto">
                                {items.map((item, idx) => {
                                    const isDotActive = idx === safeIndex;
                                    return (
                                        <button
                                            key={item.id}
                                            type="button"
                                            onClick={() => setActiveIndex(idx)}
                                            aria-label={`Slide ${idx + 1}`}
                                            className={`h-2.5 rounded-full transition-all duration-300 cursor-pointer ${
                                                isDotActive
                                                    ? 'w-9 bg-[#e81140]'
                                                    : 'w-2.5 bg-slate-400/70 hover:bg-slate-500'
                                            }`}
                                        />
                                    );
                                })}
                            </div>
                        )}
                    </>
                )}

                <div className="mt-9 text-center">
                    <Link
                        to="/success-stories"
                        className="inline-flex items-center gap-2 px-7 py-3.5 rounded-xl bg-[#e81140] hover:bg-[#c80d36] text-white font-bold text-sm shadow-lg shadow-[#e81140]/25 transition-all"
                    >
                        <Award className="w-4 h-4" />
                        <span>এক নজরে সকল শিক্ষার্থী</span>
                        <ChevronRight className="w-4 h-4" />
                    </Link>
                </div>
            </div>

            {/* Video Modal for Testimonials */}
            {videoItem && videoItem.video_url && (
                <div
                    className="fixed inset-0 z-50 bg-black/80 backdrop-blur-xs flex items-center justify-center p-4"
                    onClick={() => setVideoItem(null)}
                >
                    <div
                        className="relative w-full max-w-3xl bg-slate-950 rounded-2xl overflow-hidden border border-white/15 shadow-2xl"
                        onClick={(e) => e.stopPropagation()}
                    >
                        <div className="flex items-center justify-between px-4 py-3 border-b border-white/10 text-white">
                            <div className="min-w-0">
                                <h4 className="font-bold text-sm sm:text-base truncate">{videoItem.title}</h4>
                                {videoItem.subtitle && (
                                    <p className="text-xs text-slate-400 truncate">{videoItem.subtitle}</p>
                                )}
                            </div>
                            <button
                                type="button"
                                onClick={() => setVideoItem(null)}
                                className="p-1.5 rounded-lg text-slate-300 hover:text-white hover:bg-white/10 cursor-pointer"
                            >
                                <X className="w-5 h-5" />
                            </button>
                        </div>

                        <div className="aspect-video bg-black">
                            {videoYtId ? (
                                <iframe
                                    src={`https://www.youtube-nocookie.com/embed/${videoYtId}?autoplay=1&rel=0`}
                                    title={videoItem.title}
                                    className="w-full h-full"
                                    allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture"
                                    allowFullScreen
                                />
                            ) : (
                                <video
                                    src={getImageUrl(videoItem.video_url)}
                                    controls
                                    autoPlay
                                    className="w-full h-full"
                                />
                            )}
                        </div>
                    </div>
                </div>
            )}
        </section>
    );
};
