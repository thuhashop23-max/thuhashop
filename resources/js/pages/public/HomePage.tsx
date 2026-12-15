import React, { useEffect, useMemo, useState } from 'react';
import { Link, useLocation, useSearchParams } from 'react-router-dom';
import { apiClient, formatBDT } from '../../api/client';
import { Course } from '../../types';
import {
    ArrowRight,
    Award,
    BookOpen,
    ChevronLeft,
    ChevronRight,
    ClipboardList,
    Flame,
    GraduationCap,
    Layers,
    Zap,
    Stethoscope,
    Users,
    CheckCircle2,
} from 'lucide-react';

interface ProgramCardDef {
    title: string;
    image: string;
    matchKeyword: string;
    fallbackPrice?: number;
    badge?: string;
}

type BatchTabKey = 'highlight' | 'hsc25' | 'hsc26' | 'hsc27' | 'hsc28';

const HERO_SLIDES = [
    {
        id: 'slide-1',
        image: '/storage/home-media/2026/02/banner3.png',
        alt: 'EdGenie Medical & Varsity Admission Programs',
        link: '/courses',
    },
    {
        id: 'slide-2',
        image: '/storage/home-media/2026/02/banner_1.png',
        alt: 'EdGenie HSC Academic to Admission Programs',
        link: '/courses',
    },
    {
        id: 'slide-3',
        image: '/storage/home-media/2026/10/WhatsApp-Image-2026-10-10-at-1.51.31-PM.jpeg',
        alt: 'EdGenie Special Admission Batch',
        link: '/courses',
    },
];

interface FloatingDockItem {
    id: string;
    label: string;
    sub: string;
    icon: React.ComponentType<{ className?: string }>;
    iconBg: string;
    iconColor: string;
    targetTab?: BatchTabKey;
    linkTo?: string;
}

const FLOATING_DOCK_ITEMS: FloatingDockItem[] = [
    {
        id: 'dock-medical',
        label: 'মেডিকেল',
        sub: 'Admission & Pre-Med',
        icon: Stethoscope,
        iconBg: 'bg-[#e81140]/12 dark:bg-[#e81140]/20',
        iconColor: 'text-[#e81140]',
        targetTab: 'highlight',
    },
    {
        id: 'dock-varsity',
        label: 'ভার্সিটি ক',
        sub: 'DU • JU • RU • GST',
        icon: GraduationCap,
        iconBg: 'bg-[#0C0E14]/10 dark:bg-white/10',
        iconColor: 'text-[#0C0E14] dark:text-white',
        linkTo: '/courses?search=Varsity',
    },
    {
        id: 'dock-hsc26',
        label: "HSC'26 & 2nd Timer",
        sub: 'Full & Exam Batch',
        icon: Flame,
        iconBg: 'bg-[#e81140]/12 dark:bg-[#e81140]/20',
        iconColor: 'text-[#e81140]',
        targetTab: 'hsc26',
    },
    {
        id: 'dock-hsc28',
        label: "HSC'27 & 28",
        sub: 'Academic Cycles',
        icon: BookOpen,
        iconBg: 'bg-[#0C0E14]/10 dark:bg-white/10',
        iconColor: 'text-[#0C0E14] dark:text-white',
        targetTab: 'hsc28',
    },
    {
        id: 'dock-exams',
        label: 'MCQ এক্সাম',
        sub: '১,৬৮৫+ মডেল টেস্ট',
        icon: ClipboardList,
        iconBg: 'bg-[#e81140]/12 dark:bg-[#e81140]/20',
        iconColor: 'text-[#e81140]',
        linkTo: '/student/exams',
    },
];

const BATCH_TABS: { key: BatchTabKey; label: string }[] = [
    { key: 'highlight', label: 'Highlight' },
    { key: 'hsc25', label: "HSC'25" },
    { key: 'hsc26', label: "HSC'26" },
    { key: 'hsc27', label: "HSC'27" },
    { key: 'hsc28', label: "HSC'28" },
];

const PROGRAM_TABS_DATA: Record<BatchTabKey, ProgramCardDef[]> = {
    highlight: [
        {
            title: 'EdGenie Pre Medical 2027',
            image: '/storage/home-media/2026/12/Untitled28_20261203020636-1024x578.jpg',
            matchKeyword: 'pre medical',
            fallbackPrice: 6000,
            badge: 'Popular',
        },
        {
            title: 'Medical Comeback Course',
            image: '/storage/home-media/2026/11/WhatsApp-Image-2026-11-03-at-4.57.13-AM-1024x576.jpeg',
            matchKeyword: 'comeback',
            fallbackPrice: 1500,
            badge: 'Admission',
        },
        {
            title: 'ভার্সিটি ক Master Solving কোর্স',
            image: '/storage/home-media/2026/08/17a5f8a0-8043-4dbe-a950-b4abe4188f75-1024x573.jpg',
            matchKeyword: 'varsity',
            fallbackPrice: 1399,
            badge: 'Varsity',
        },
        {
            title: 'Medical EndGame Course',
            image: '/storage/home-media/2026/10/WhatsApp-Image-2026-10-28-at-1.45.04-PM-1024x576.jpeg',
            matchKeyword: 'endgame',
            fallbackPrice: 250,
        },
        {
            title: '10 Days GKE Recovery Course',
            image: '/storage/home-media/2026/10/WhatsApp-Image-2026-10-29-at-4.03.40-AM-1024x576.jpeg',
            matchKeyword: 'gke',
            fallbackPrice: 600,
        },
        {
            title: 'Quick Recap Course',
            image: '/storage/home-media/2026/04/WhatsApp-Image-2026-04-18-at-11.04.34-PM-1024x576.jpeg',
            matchKeyword: 'quick recap',
            fallbackPrice: 999,
        },
        {
            title: 'TOP 20000 MCQ Solving Course',
            image: '/storage/home-media/2026/11/WhatsApp-Image-2026-11-07-at-20.07.49-1024x576.jpeg',
            matchKeyword: 'board + mat-dat',
            fallbackPrice: 1500,
        },
        {
            title: 'DU Question Bank Solve Course',
            image: '/storage/home-media/2026/09/WhatsApp-Image-2026-09-23-at-01.50.52-1024x576.jpeg',
            matchKeyword: 'du ',
            fallbackPrice: 500,
        },
        {
            title: 'HSC 27 - Final Revision Program Premium Phase',
            image: '/storage/home-media/2026/09/WhatsApp-Image-2026-09-02-at-17.54.40.jpeg',
            matchKeyword: 'frp 27 premium',
            fallbackPrice: 1500,
        },
    ],
    hsc25: [
        {
            title: 'Medical 2nd Timer Full Course',
            image: '/storage/home-media/2026/04/WhatsApp-Image-2026-04-12-at-5.19.17-PM-1024x576.jpeg',
            matchKeyword: '2nd timer',
            fallbackPrice: 4499,
            badge: '2nd Timer',
        },
        {
            title: 'GKE Full Course 2026',
            image: '/storage/home-media/2026/08/WhatsApp-Image-2026-08-02-at-02.05.58-1024x576.jpeg',
            matchKeyword: 'gk (new archive)',
            fallbackPrice: 2500,
        },
        {
            title: '2nd Timer Medical Full Exam Batch',
            image: '/storage/home-media/2026/07/Untitled-design-5-1024x576.png',
            matchKeyword: 'all exam (medical',
            fallbackPrice: 1799,
        },
        {
            title: 'Quick Recap Course',
            image: '/storage/home-media/2026/04/WhatsApp-Image-2026-04-18-at-11.04.34-PM-1024x576.jpeg',
            matchKeyword: 'quick recap',
            fallbackPrice: 999,
        },
        {
            title: 'GKE Exam Batch',
            image: '/storage/home-media/2026/07/Untitled-design-5-1024x576.png',
            matchKeyword: 'gke exam batch',
            fallbackPrice: 500,
        },
        {
            title: 'Admission English Full Course',
            image: '/storage/home-media/2026/07/photo_2026-08-24_04-11-01-1024x576.jpg',
            matchKeyword: 'english',
            fallbackPrice: 1500,
        },
        {
            title: 'English Memorizing Intensive care',
            image: '/storage/home-media/2026/07/WhatsApp-Image-2026-06-29-at-17.31.38-1024x576.jpeg',
            matchKeyword: 'english memorizing',
            fallbackPrice: 500,
        },
        {
            title: 'English Quick Recap',
            image: '/storage/home-media/2026/08/WhatsApp-Image-2026-08-24-at-13.06.34-1024x576.jpeg',
            matchKeyword: 'english grammar',
            fallbackPrice: 500,
        },
        {
            title: 'ভার্সিটি ক Master Solving কোর্স',
            image: '/storage/home-media/2026/08/WhatsApp-Image-2026-08-05-at-15.55.47-1024x576.jpeg',
            matchKeyword: 'varsity',
            fallbackPrice: 1399,
        },
    ],
    hsc26: [
        {
            title: 'Medical Full Course 2026',
            image: '/storage/home-media/2026/08/WhatsApp-Image-2026-08-04-at-18.18.01-1024x576.jpeg',
            matchKeyword: 'medical full course 2026',
            fallbackPrice: 4400,
            badge: "HSC'26",
        },
        {
            title: 'GKE Full Course 2026',
            image: '/storage/home-media/2026/08/WhatsApp-Image-2026-08-02-at-02.05.58-1024x576.jpeg',
            matchKeyword: 'gk (new archive)',
            fallbackPrice: 2500,
        },
        {
            title: 'HSC 26 Medical Full Exam Batch',
            image: '/storage/home-media/2026/08/WhatsApp-Image-2026-08-24-at-13.06.35-1-1024x576.jpeg',
            matchKeyword: 'medical full exam batch',
            fallbackPrice: 1799,
        },
        {
            title: 'Quick Recap Course',
            image: '/storage/home-media/2026/04/WhatsApp-Image-2026-04-18-at-11.04.34-PM-1024x576.jpeg',
            matchKeyword: 'quick recap',
            fallbackPrice: 999,
        },
        {
            title: 'GKE Exam Batch',
            image: '/storage/home-media/2026/07/Untitled-design-5-1024x576.png',
            matchKeyword: 'gke exam batch',
            fallbackPrice: 500,
        },
        {
            title: 'Admission English Full Course',
            image: '/storage/home-media/2026/07/photo_2026-08-24_04-11-01-1024x576.jpg',
            matchKeyword: 'english',
            fallbackPrice: 1500,
        },
        {
            title: 'English Memorizing Intensive care',
            image: '/storage/home-media/2026/07/WhatsApp-Image-2026-06-29-at-17.31.38-1024x576.jpeg',
            matchKeyword: 'english memorizing',
            fallbackPrice: 500,
        },
        {
            title: 'English Quick Recap',
            image: '/storage/home-media/2026/07/Untitled-design-5-1024x576.png',
            matchKeyword: 'english grammar',
            fallbackPrice: 500,
        },
        {
            title: 'ভার্সিটি ক Master Solving কোর্স',
            image: '/storage/home-media/2026/08/WhatsApp-Image-2026-08-05-at-15.55.47-1024x576.jpeg',
            matchKeyword: 'varsity',
            fallbackPrice: 1399,
        },
    ],
    hsc27: [
        {
            title: 'FRP 27 - Final Revision Program Free phase',
            image: '/storage/home-media/2026/09/WhatsApp-Image-2026-09-02-at-17.54.40.jpeg',
            matchKeyword: 'frp 27 free',
            fallbackPrice: 0,
            badge: 'Free',
        },
        {
            title: 'HSC 27 - Final Revision Program Premium Phase',
            image: '/storage/home-media/2026/09/WhatsApp-Image-2026-09-02-at-17.54.40.jpeg',
            matchKeyword: 'frp 27 premium',
            fallbackPrice: 1500,
            badge: "HSC'27",
        },
        {
            title: 'Advanced PreMedical 2027',
            image: '/storage/home-media/2026/07/WhatsApp-Image-2026-07-17-at-15.06.14-1024x576.jpeg',
            matchKeyword: 'advanced pre-medical 27',
            fallbackPrice: 5555,
            badge: 'Popular',
        },
    ],
    hsc28: [
        {
            title: 'HSC 28 Mentorship Course',
            image: '/storage/home-media/2026/05/WhatsApp-Image-2026-06-01-at-05.58.09-1-1024x576.jpeg',
            matchKeyword: 'hsc 28 mentorship',
            fallbackPrice: 500,
            badge: "HSC'28",
        },
        {
            title: 'Cycle -1 HSC 28 একাডেমিক টু এডমিশন বায়োলজি উইথ মেন্টরশিপ কোর্স',
            image: '/storage/home-media/2026/06/WhatsApp-Image-2026-06-01-at-05.55.38-1024x576.jpeg',
            matchKeyword: 'cycle -1 hsc 28',
            fallbackPrice: 1000,
        },
        {
            title: 'Cycle -2 HSC 28 একাডেমিক টু এডমিশন বায়োলজি উইথ মেন্টরশিপ কোর্স',
            image: '/storage/home-media/2026/06/Cycle-01-Design-in-Edgenie111-1024x576.jpg',
            matchKeyword: 'cycle -2 hsc 28',
            fallbackPrice: 1000,
        },
        {
            title: 'HSC 28 Academic To Admission Course',
            image: '/storage/home-media/2026/06/%E0%A6%8F%E0%A6%95%E0%A6%BE%E0%A6%A1%E0%A7%87%E0%A6%AE%E0%A6%BF%E0%A6%95-%E0%A6%9F%E0%A7%81-%E0%A6%8F%E0%A6%A1%E0%A6%AE%E0%A6%BF%E0%A6%B6%E0%A6%A8-%E0%A6%95%E0%A7%8B%E0%A6%B0%E0%A7%8D%E0%A6%B8-Edgenie-Thumbnail-1-1024x576.png',
            matchKeyword: 'biology & chemistry academic',
            fallbackPrice: 4400,
        },
        {
            title: 'একাডেমিক to এডমিশন বায়োলজি With Mentorship Course',
            image: '/storage/home-media/2026/06/111222-1024x576.jpeg',
            matchKeyword: 'hsc 28 biology',
            fallbackPrice: 1500,
        },
        {
            title: '১ বছরে সিলেবাস শেষ করার একাডেমিক এক্সাম ব‍্যাচ',
            image: '/storage/home-media/2026/06/1122-1024x576.jpeg',
            matchKeyword: 'hsc exam batch',
            fallbackPrice: 1000,
        },
    ],
};

const DMC_TOPPERS = [
    {
        name: 'তাহসিন তাহ',
        college: 'Dhaka Medical College',
        merit: 'Merit Position - 23',
        session: 'Session : 2025-26',
        image: '/storage/home-media/2026/01/614948397_1193905102890057_7597575098728067428_n.jpg',
    },
    {
        name: 'নওশিন জাহান',
        college: 'Dhaka Medical College',
        merit: 'Merit Position - 27',
        session: 'Session : 2025-26',
        image: '/storage/home-media/2026/01/613537609_1193905152890052_6601593178459891654_n.jpg',
    },
    {
        name: 'নিশাত তাসনিম মাইশা',
        college: 'Dhaka Medical College',
        merit: 'Merit Position - 28',
        session: 'Session : 2025-26',
        image: '/storage/home-media/2026/01/614532807_1193905099556724_6986124548256865007_n.jpg',
    },
    {
        name: 'আনিকা বুশরা',
        college: 'Dhaka Medical College',
        merit: 'Merit Position - 30',
        session: 'Session : 2025-26',
        image: '/storage/home-media/2026/01/612615150_1193905189556715_2335872542468934930_n.jpg',
    },
    {
        name: 'ইত্তেসাম আজাদ উৎস',
        college: 'Dhaka Medical College',
        merit: 'Merit Position - 37',
        session: 'Session : 2025-26',
        image: '/storage/home-media/2026/01/613150831_1193905162890051_8683833089673600858_n1.jpg',
    },
    {
        name: 'সানজিদা কাওসার',
        college: 'Dhaka Medical College',
        merit: 'Merit Position - 42',
        session: 'Session : 2025-26',
        image: '/storage/home-media/2026/01/612535513_1193905196223381_7589993871173636954_n2.jpg',
    },
    {
        name: 'নাফসান',
        college: 'Dhaka Medical College',
        merit: 'Merit Position - 58',
        session: 'Session : 2025-26',
        image: '/storage/home-media/2026/01/1.jpg',
    },
    {
        name: 'Rayeem',
        college: 'Dhaka Medical College',
        merit: 'Merit Position - 59',
        session: 'Session : 2025-26',
        image: '/storage/home-media/2026/01/2.jpg',
    },
];

export const HomePage: React.FC = () => {
    const location = useLocation();
    const [searchParams, setSearchParams] = useSearchParams();
    const hashKey = location.hash.replace('#', '').toLowerCase() as BatchTabKey;
    const initialTab =
        (searchParams.get('tab') as BatchTabKey) ||
        (BATCH_TABS.some((t) => t.key === hashKey) ? hashKey : 'highlight');
    const [activeTab, setActiveTab] = useState<BatchTabKey>(
        BATCH_TABS.some((t) => t.key === initialTab) ? initialTab : 'highlight'
    );
    const [slideIdx, setSlideIdx] = useState(0);
    const [courses, setCourses] = useState<Course[]>([]);

    useEffect(() => {
        const paramTab = searchParams.get('tab') as BatchTabKey | null;
        const hashTab = location.hash.replace('#', '').toLowerCase() as BatchTabKey;
        let shouldScroll = false;

        if (paramTab && BATCH_TABS.some((t) => t.key === paramTab)) {
            setActiveTab(paramTab);
            if (location.hash === '#programs') shouldScroll = true;
        } else if (hashTab && BATCH_TABS.some((t) => t.key === hashTab)) {
            setActiveTab(hashTab);
            shouldScroll = true;
        } else if (location.hash === '#programs') {
            shouldScroll = true;
        }

        if (shouldScroll) {
            setTimeout(() => {
                const el = document.getElementById('programs');
                if (el) {
                    el.scrollIntoView({ behavior: 'smooth', block: 'start' });
                }
            }, 60);
        }
    }, [searchParams, location.hash]);

    // Auto-advance hero banner slider every 5 seconds
    useEffect(() => {
        const timer = setInterval(() => {
            setSlideIdx((prev) => (prev + 1) % HERO_SLIDES.length);
        }, 5000);
        return () => clearInterval(timer);
    }, []);

    // Fetch real courses so every program card resolves directly to its real course page & price
    useEffect(() => {
        apiClient
            .get('/courses?per_page=200')
            .then((res) => {
                setCourses(res.data?.data || []);
            })
            .catch(() => {});
    }, []);

    const resolveCardLinkAndPrice = useMemo(() => {
        return (card: ProgramCardDef) => {
            const titleLower = card.title.toLowerCase();
            const kwLower = card.matchKeyword.toLowerCase();

            const matched =
                courses.find((c) => c.title.toLowerCase() === titleLower) ||
                courses.find((c) => c.title.toLowerCase().includes(kwLower)) ||
                courses.find((c) => kwLower.length >= 4 && c.slug.toLowerCase().includes(kwLower.replace(/\s+/g, '-')));

            if (matched) {
                const effPrice =
                    matched.sale_price !== null && matched.sale_price !== undefined && matched.sale_price < matched.price
                        ? matched.sale_price
                        : matched.price;
                return {
                    to: `/courses/${matched.slug}`,
                    price: effPrice > 0 ? effPrice : card.fallbackPrice ?? 0,
                    originalPrice: matched.price > effPrice ? matched.price : null,
                };
            }

            return {
                to: `/courses?search=${encodeURIComponent(card.title)}`,
                price: card.fallbackPrice ?? 0,
                originalPrice: null,
            };
        };
    }, [courses]);

    const handleSelectTab = (key: BatchTabKey) => {
        setActiveTab(key);
        setSearchParams({ tab: key }, { replace: true });
    };

    const handleWingClick = (key: BatchTabKey) => {
        handleSelectTab(key);
        const el = document.getElementById('programs');
        if (el) {
            el.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
    };

    const activeCards = PROGRAM_TABS_DATA[activeTab] || PROGRAM_TABS_DATA.highlight;

    return (
        <div className="bg-white dark:bg-slate-950 text-slate-900 dark:text-slate-100 font-sans pb-20">
            {/* Section 1: Full-Width Edge-to-Edge Hero Banner Carousel */}
            <section className="w-full relative">
                <div className="relative w-full overflow-hidden bg-slate-900 aspect-[16/7.5] sm:aspect-[16/6] lg:aspect-[16/5] max-h-[580px]">
                    {HERO_SLIDES.map((slide, idx) => (
                        <Link
                            key={slide.id}
                            to={slide.link}
                            className={`absolute inset-0 transition-opacity duration-700 ${
                                idx === slideIdx ? 'opacity-100 z-10' : 'opacity-0 z-0 pointer-events-none'
                            }`}
                        >
                            <img
                                src={slide.image}
                                alt={slide.alt}
                                className="w-full h-full object-cover object-center"
                            />
                        </Link>
                    ))}

                    {/* Subtle bottom vignette for crisp dots & floating dock contrast */}
                    <div className="pointer-events-none absolute inset-x-0 bottom-0 h-24 bg-gradient-to-t from-black/40 via-black/10 to-transparent z-10" />

                    {/* Prev / Next Controls */}
                    <button
                        type="button"
                        onClick={() => setSlideIdx((prev) => (prev - 1 + HERO_SLIDES.length) % HERO_SLIDES.length)}
                        aria-label="Previous slide"
                        className="absolute left-3 sm:left-6 top-1/2 -translate-y-1/2 z-20 w-9 h-9 sm:w-11 sm:h-11 rounded-full bg-black/45 hover:bg-[#e81140] text-white flex items-center justify-center backdrop-blur-xs transition-colors cursor-pointer"
                    >
                        <ChevronLeft className="w-5 h-5" />
                    </button>
                    <button
                        type="button"
                        onClick={() => setSlideIdx((prev) => (prev + 1) % HERO_SLIDES.length)}
                        aria-label="Next slide"
                        className="absolute right-3 sm:right-6 top-1/2 -translate-y-1/2 z-20 w-9 h-9 sm:w-11 sm:h-11 rounded-full bg-black/45 hover:bg-[#e81140] text-white flex items-center justify-center backdrop-blur-xs transition-colors cursor-pointer"
                    >
                        <ChevronRight className="w-5 h-5" />
                    </button>

                    {/* Dots */}
                    <div className="absolute bottom-7 sm:bottom-14 left-1/2 -translate-x-1/2 z-20 flex items-center gap-2">
                        {HERO_SLIDES.map((s, idx) => (
                            <button
                                key={s.id}
                                type="button"
                                onClick={() => setSlideIdx(idx)}
                                aria-label={`Slide ${idx + 1}`}
                                className={`h-2.5 rounded-full transition-all cursor-pointer ${
                                    idx === slideIdx
                                        ? 'w-8 bg-[#e81140]'
                                        : 'w-2.5 bg-white/75 hover:bg-white'
                                }`}
                            />
                        ))}
                    </div>
                </div>
            </section>

            {/* Section 2A: Floating Quick-Access Dock (10MS-Inspired Overlapping Bar) */}
            <section className="max-w-6xl mx-auto px-4 sm:px-6 lg:px-8 -mt-5 sm:-mt-10 relative z-30">
                <div className="bg-white/95 dark:bg-slate-900/95 backdrop-blur-xl rounded-2xl border border-slate-200/90 dark:border-slate-800 shadow-xl shadow-slate-900/10 dark:shadow-black/40 p-2 sm:p-2.5">
                    <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 gap-1.5 sm:gap-2">
                        {FLOATING_DOCK_ITEMS.map((item) => {
                            const Icon = item.icon;
                            const isSelected = Boolean(item.targetTab && activeTab === item.targetTab);
                            const content = (
                                <>
                                    <div className={`w-10 h-10 rounded-xl ${item.iconBg} ${item.iconColor} flex items-center justify-center shrink-0 group-hover:scale-105 transition-transform`}>
                                        <Icon className="w-5 h-5" />
                                    </div>
                                    <div className="min-w-0 text-left">
                                        <div className="text-xs sm:text-sm font-extrabold text-slate-900 dark:text-white group-hover:text-[#e81140] transition-colors truncate">
                                            {item.label}
                                        </div>
                                        <div className="text-[11px] text-slate-500 dark:text-slate-400 truncate">
                                            {item.sub}
                                        </div>
                                    </div>
                                </>
                            );

                            const cls = `group flex items-center gap-2.5 px-3 py-2.5 rounded-xl transition-all cursor-pointer border ${
                                isSelected
                                    ? 'bg-[#e81140]/[0.06] border-[#e81140]/30 dark:bg-[#e81140]/15'
                                    : 'border-transparent hover:bg-slate-50 dark:hover:bg-slate-800/70 hover:border-slate-200/80 dark:hover:border-slate-700'
                            }`;

                            if (item.linkTo) {
                                return (
                                    <Link key={item.id} to={item.linkTo} className={cls}>
                                        {content}
                                    </Link>
                                );
                            }

                            return (
                                <button
                                    key={item.id}
                                    type="button"
                                    onClick={() => handleWingClick(item.targetTab || 'highlight')}
                                    className={cls}
                                >
                                    {content}
                                </button>
                            );
                        })}
                    </div>
                </div>
            </section>

            {/* Section 2B: Asymmetric Bento Grid Showcase (Flagship Medical Left + 3 Sleek Cards Right) */}
            <section className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 pt-8 sm:pt-11">
                <div className="grid grid-cols-1 lg:grid-cols-12 gap-4 sm:gap-5 items-stretch">
                    {/* Left Flagship Bento Card: Medical Admission */}
                    <button
                        type="button"
                        onClick={() => handleWingClick('highlight')}
                        className="lg:col-span-5 group relative overflow-hidden rounded-3xl bg-gradient-to-br from-[#14070d] via-[#2c0916] to-[#c90f38] text-white p-6 sm:p-8 text-left shadow-xl shadow-[#e81140]/15 border border-[#e81140]/30 flex flex-col justify-between min-h-[290px] sm:min-h-[330px] hover:-translate-y-1 transition-all duration-300 cursor-pointer"
                    >
                        {/* Subtle radial glow & watermark icon */}
                        <div className="pointer-events-none absolute -top-20 -right-20 w-64 h-64 rounded-full bg-[#ff3366]/25 blur-3xl group-hover:scale-125 transition-transform duration-500" />
                        <Stethoscope className="pointer-events-none absolute -bottom-7 -right-6 w-44 h-44 text-white/[0.06] -rotate-12 group-hover:rotate-0 group-hover:scale-105 transition-all duration-500" />

                        <div className="relative z-10 space-y-4">
                            <div className="inline-flex items-center gap-2 px-3 py-1 rounded-full bg-white/15 backdrop-blur-xs border border-white/15 text-[11px] font-bold tracking-wide">
                                <span className="w-2 h-2 rounded-full bg-[#ff4d79] animate-pulse" />
                                <span>সবচেয়ে জনপ্রিয় • Medical Wing</span>
                            </div>

                            <div>
                                <h2 className="text-2xl sm:text-3xl font-extrabold leading-tight tracking-tight">
                                    মেডিকেল ও প্রি-মেডিকেল অ্যাডমিশন
                                </h2>
                                <p className="text-xs sm:text-sm text-rose-100/85 mt-2.5 leading-relaxed max-w-md">
                                    Full Course 2026, Pre-Medical 2027, 2nd Timer, GKE ও Comeback ব্যাচ—DMC টপার মেন্টরদের সরাসরি গাইডলাইনে পূর্ণাঙ্গ প্রস্তুতি।
                                </p>
                            </div>

                            <div className="flex flex-wrap gap-2 pt-1">
                                <span className="px-2.5 py-1 rounded-lg bg-white/10 border border-white/10 text-[11px] font-semibold text-white/90">
                                    ৪৭টি স্পেশাল বান্ডেল
                                </span>
                                <span className="px-2.5 py-1 rounded-lg bg-white/10 border border-white/10 text-[11px] font-semibold text-white/90">
                                    ৩,৩০০+ ক্লাস ও শিট
                                </span>
                                <span className="px-2.5 py-1 rounded-lg bg-white/10 border border-white/10 text-[11px] font-semibold text-white/90">
                                    DMC Merit Toppers
                                </span>
                            </div>
                        </div>

                        <div className="relative z-10 pt-6 flex items-center justify-between">
                            <span className="inline-flex items-center gap-2 px-5 py-2.5 rounded-xl bg-white text-[#c90f38] group-hover:bg-rose-50 font-extrabold text-xs sm:text-sm shadow-lg transition-all">
                                <span>মেডিকেল ব্যাচ দেখুন</span>
                                <ArrowRight className="w-4 h-4 group-hover:translate-x-1 transition-transform" />
                            </span>
                            <span className="text-xs font-bold text-rose-200/80 hidden sm:inline">
                                HSC'25 • '26 • '27
                            </span>
                        </div>
                    </button>

                    {/* Right 7-Column Asymmetric Bento Stack (1 Wide Top + 2 Sleek Bottom — Unified EdGenie Palette) */}
                    <div className="lg:col-span-7 grid grid-cols-1 sm:grid-cols-2 gap-4 sm:gap-5">
                        {/* Top Wide Card: Varsity Ka & Question Bank */}
                        <Link
                            to="/courses?search=Varsity"
                            className="sm:col-span-2 group relative overflow-hidden rounded-3xl bg-gradient-to-r from-[#fff1f4]/90 via-white to-slate-50 dark:from-[#161922] dark:via-[#0C0E14] dark:to-[#1d0b12] border border-slate-200/90 dark:border-slate-800 hover:border-[#e81140]/60 p-6 shadow-sm hover:shadow-xl transition-all duration-300 hover:-translate-y-1 flex flex-col sm:flex-row sm:items-center justify-between gap-5"
                        >
                            <div className="flex items-start gap-4">
                                <div className="w-13 h-13 rounded-2xl bg-[#0C0E14] dark:bg-[#e81140] text-white flex items-center justify-center shrink-0 shadow-lg shadow-slate-900/20 group-hover:bg-[#e81140] group-hover:scale-105 transition-all">
                                    <GraduationCap className="w-6 h-6" />
                                </div>
                                <div>
                                    <div className="inline-flex items-center gap-1.5 text-[11px] font-bold text-[#e81140] mb-1">
                                        <Layers className="w-3.5 h-3.5" />
                                        <span>Varsity Ka & Question Bank</span>
                                    </div>
                                    <h3 className="text-lg sm:text-xl font-extrabold text-slate-900 dark:text-white group-hover:text-[#e81140] transition-colors">
                                        ভার্সিটি ক Master Solving ও প্রশ্নব্যাংক
                                    </h3>
                                    <p className="text-xs sm:text-sm text-slate-600 dark:text-slate-400 mt-1">
                                        অধ্যায়ভিত্তিক বিগত বছরের প্রশ্ন সমাধান ও মডেল টেস্ট ব্যাচ
                                    </p>
                                </div>
                            </div>

                            <div className="flex flex-row sm:flex-col items-center sm:items-end justify-between gap-3 shrink-0">
                                <div className="flex flex-wrap gap-1.5">
                                    {['DU', 'JU', 'RU', 'CU', 'GST'].map((u) => (
                                        <span
                                            key={u}
                                            className="px-2.5 py-0.5 rounded-md bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 text-[11px] font-extrabold text-slate-800 dark:text-slate-200 shadow-2xs"
                                        >
                                            {u}
                                        </span>
                                    ))}
                                </div>
                                <span className="inline-flex items-center gap-1.5 text-xs sm:text-sm font-extrabold text-[#e81140]">
                                    <span>ব্যাচ দেখুন</span>
                                    <ArrowRight className="w-4 h-4 group-hover:translate-x-1 transition-transform" />
                                </span>
                            </div>
                        </Link>

                        {/* Bottom Left Card: HSC Academic 27 & 28 */}
                        <button
                            type="button"
                            onClick={() => handleWingClick('hsc28')}
                            className="group relative overflow-hidden rounded-3xl bg-white dark:bg-slate-900 border border-slate-200/90 dark:border-slate-800 hover:border-[#e81140]/60 p-6 shadow-sm hover:shadow-xl transition-all duration-300 hover:-translate-y-1 text-left flex flex-col justify-between cursor-pointer"
                        >
                            <div>
                                <div className="flex items-center justify-between mb-4">
                                    <div className="w-12 h-12 rounded-2xl bg-[#e81140] text-white flex items-center justify-center shadow-lg shadow-[#e81140]/25 group-hover:scale-105 transition-transform">
                                        <BookOpen className="w-6 h-6" />
                                    </div>
                                    <span className="px-2.5 py-1 rounded-full bg-[#e81140]/10 text-[#e81140] text-[11px] font-extrabold">
                                        HSC'27 • '28
                                    </span>
                                </div>
                                <h3 className="text-base sm:text-lg font-extrabold text-slate-900 dark:text-white group-hover:text-[#e81140] transition-colors">
                                    HSC একাডেমিক ও মেন্টরশিপ
                                </h3>
                                <p className="text-xs sm:text-sm text-slate-600 dark:text-slate-400 mt-1.5 leading-relaxed">
                                    সাইকেল ব্যাচ, ফাইনাল রিভিশন প্রোগ্রাম (FRP) ও বোর্ড থেকে এডমিশন ফাউন্ডেশন
                                </p>
                            </div>
                            <div className="mt-5 pt-3 border-t border-slate-100 dark:border-slate-800 flex items-center justify-between text-xs font-extrabold text-[#e81140]">
                                <span>সাইকেলসমূহ দেখুন</span>
                                <ArrowRight className="w-4 h-4 group-hover:translate-x-1 transition-transform" />
                            </div>
                        </button>

                        {/* Bottom Right Card: Online MCQ Exam Hub (Obsidian Brand Contrast) */}
                        <Link
                            to="/student/exams"
                            className="group relative overflow-hidden rounded-3xl bg-gradient-to-br from-[#0C0E14] via-[#141722] to-[#230b14] text-white border border-slate-800 hover:border-[#e81140]/60 p-6 shadow-md hover:shadow-xl transition-all duration-300 hover:-translate-y-1 text-left flex flex-col justify-between"
                        >
                            <div className="pointer-events-none absolute -top-12 -right-12 w-32 h-32 rounded-full bg-[#e81140]/20 blur-2xl group-hover:scale-125 transition-transform duration-500" />
                            <div className="relative z-10">
                                <div className="flex items-center justify-between mb-4">
                                    <div className="w-12 h-12 rounded-2xl bg-[#e81140] text-white flex items-center justify-center shadow-lg shadow-[#e81140]/30 group-hover:scale-105 transition-transform">
                                        <ClipboardList className="w-6 h-6" />
                                    </div>
                                    <span className="px-2.5 py-1 rounded-full bg-white/10 border border-white/15 text-white text-[11px] font-extrabold">
                                        ১,৬৮৫+ এক্সাম
                                    </span>
                                </div>
                                <h3 className="text-base sm:text-lg font-extrabold text-white group-hover:text-[#ff5d88] transition-colors">
                                    অনলাইন MCQ এক্সাম হাব
                                </h3>
                                <p className="text-xs sm:text-sm text-slate-300 mt-1.5 leading-relaxed">
                                    ৭৪,৫০০+ প্রশ্ন, তাৎক্ষণিক রেজাল্ট, সঠিক উত্তরের ব্যাখ্যা ও লাইভ মেরিট লিস্ট
                                </p>
                            </div>
                            <div className="relative z-10 mt-5 pt-3 border-t border-white/10 flex items-center justify-between text-xs font-extrabold text-[#ff5d88]">
                                <span>এক্সাম রুমে যান</span>
                                <ArrowRight className="w-4 h-4 group-hover:translate-x-1 transition-transform" />
                            </div>
                        </Link>
                    </div>
                </div>
            </section>

            {/* Section 3: Tabbed Programs Showcase (Highlight | HSC'25 | HSC'26 | HSC'27 | HSC'28) */}
            <section id="programs" className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 pt-14 sm:pt-20 scroll-mt-20">
                <div className="text-center mb-8">
                    <span className="inline-flex items-center gap-1.5 px-3.5 py-1 rounded-full bg-[#e81140]/10 text-[#e81140] text-xs font-bold mb-3">
                        <Zap className="w-3.5 h-3.5" />
                        <span>EdGenie Programs</span>
                    </span>
                    <h1 className="text-2xl sm:text-4xl font-extrabold text-slate-900 dark:text-white tracking-tight">
                        আমাদের জনপ্রিয় <span className="text-[#e81140]">প্রোগ্রামসমূহ</span>
                    </h1>
                </div>

                {/* 5 Batch Pill Tabs */}
                <div className="flex flex-wrap items-center justify-center gap-2 sm:gap-3 mb-10">
                    {BATCH_TABS.map((tab) => {
                        const isActive = activeTab === tab.key;
                        return (
                            <button
                                key={tab.key}
                                type="button"
                                onClick={() => handleSelectTab(tab.key)}
                                className={`px-5 sm:px-7 py-2.5 sm:py-3 rounded-xl text-sm sm:text-base font-bold transition-all cursor-pointer border ${
                                    isActive
                                        ? 'bg-[#e81140] text-white border-[#e81140] shadow-lg shadow-[#e81140]/30 scale-[1.02]'
                                        : 'bg-white dark:bg-slate-900 text-slate-700 dark:text-slate-200 border-slate-200 dark:border-slate-800 hover:border-[#e81140] hover:text-[#e81140] hover:bg-[#e81140]/5'
                                }`}
                            >
                                {tab.label}
                            </button>
                        );
                    })}
                </div>

                {/* Program Cards Grid */}
                <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-6">
                    {activeCards.map((card, idx) => {
                        const resolved = resolveCardLinkAndPrice(card);
                        return (
                            <div
                                key={`${activeTab}-${idx}`}
                                className="group bg-white dark:bg-slate-900 rounded-2xl border border-slate-200/90 dark:border-slate-800 overflow-hidden shadow-sm hover:shadow-xl hover:border-[#e81140]/50 transition-all duration-300 flex flex-col"
                            >
                                <Link to={resolved.to} className="block relative aspect-video overflow-hidden bg-slate-100 dark:bg-slate-800">
                                    <img
                                        src={card.image}
                                        alt={card.title}
                                        loading="lazy"
                                        className="w-full h-full object-cover group-hover:scale-105 transition-transform duration-500"
                                    />
                                    {card.badge && (
                                        <span className="absolute top-3 left-3 px-2.5 py-1 rounded-lg bg-[#e81140] text-white text-[11px] font-bold shadow-md">
                                            {card.badge}
                                        </span>
                                    )}
                                </Link>

                                <div className="p-5 flex-1 flex flex-col justify-between gap-4">
                                    <Link to={resolved.to}>
                                        <h2 className="text-base sm:text-lg font-bold text-slate-900 dark:text-white group-hover:text-[#e81140] transition-colors line-clamp-2 leading-snug">
                                            {card.title}
                                        </h2>
                                    </Link>

                                    <div className="pt-3 border-t border-slate-100 dark:border-slate-800 flex items-center justify-between gap-3">
                                        <div>
                                            {resolved.price > 0 ? (
                                                <div className="flex items-baseline gap-2">
                                                    <span className="text-lg sm:text-xl font-extrabold text-[#e81140]">
                                                        {formatBDT(resolved.price)}
                                                    </span>
                                                    {resolved.originalPrice && (
                                                        <span className="text-xs text-slate-400 line-through">
                                                            {formatBDT(resolved.originalPrice)}
                                                        </span>
                                                    )}
                                                </div>
                                            ) : (
                                                <span className="inline-flex items-center px-2.5 py-0.5 rounded-full bg-[#e81140]/10 text-sm font-extrabold text-[#e81140]">
                                                    ফ্রি কোর্স
                                                </span>
                                            )}
                                        </div>

                                        <Link
                                            to={resolved.to}
                                            className="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-[#e81140] hover:bg-[#c70d36] text-white text-xs sm:text-sm font-bold shadow-sm transition-colors"
                                        >
                                            <span>বিস্তারিত দেখুন</span>
                                            <ArrowRight className="w-3.5 h-3.5" />
                                        </Link>
                                    </div>
                                </div>
                            </div>
                        );
                    })}
                </div>

                {/* Browse All Courses Button */}
                <div className="mt-10 text-center">
                    <Link
                        to="/courses"
                        className="inline-flex items-center gap-2 px-7 py-3.5 rounded-xl bg-slate-900 dark:bg-white text-white dark:text-slate-900 hover:bg-[#e81140] dark:hover:bg-[#e81140] dark:hover:text-white font-bold text-sm sm:text-base shadow-md transition-all"
                    >
                        <BookOpen className="w-4 h-4" />
                        <span>সকল কোর্স ও ব্যাচ দেখুন</span>
                        <ArrowRight className="w-4 h-4" />
                    </Link>
                </div>
            </section>

            {/* Section 4: সাফল্যের সংক্ষিপ্ত চিত্র (DMC Merit Toppers Showcase - ThuhaShop Style) */}
            <section className="mt-16 sm:mt-24 py-14 sm:py-20 bg-[#F8FAFC] dark:bg-slate-900/50 border-y border-slate-200/70 dark:border-slate-800">
                <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                    <div className="text-center mb-12">
                        <span className="inline-flex items-center gap-1.5 px-3.5 py-1 rounded-full bg-[#e81140]/10 text-[#e81140] text-xs font-bold mb-3">
                            <Award className="w-3.5 h-3.5" />
                            <span>এক নজরে সকল শিক্ষার্থী</span>
                        </span>
                        <h2 className="text-2xl sm:text-4xl font-extrabold text-slate-900 dark:text-white tracking-tight">
                            সাফল্যের সংক্ষিপ্ত চিত্র
                        </h2>
                        <p className="mt-2 text-sm sm:text-base text-slate-600 dark:text-slate-400">
                            মেডিকেল ভর্তি পরীক্ষায় (Session: 2025-26) EdGenie-র শিক্ষার্থীদের গর্বিত অর্জন
                        </p>
                    </div>

                    <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 gap-4 sm:gap-6">
                        {DMC_TOPPERS.map((topper) => (
                            <div
                                key={topper.name}
                                className="group bg-white dark:bg-slate-900 rounded-2xl border border-slate-200/80 dark:border-slate-800 overflow-hidden shadow-sm hover:shadow-xl hover:border-[#e81140]/40 transition-all duration-300 flex flex-col text-center"
                            >
                                <div className="relative aspect-square overflow-hidden bg-slate-100 dark:bg-slate-800">
                                    <img
                                        src={topper.image}
                                        alt={topper.name}
                                        loading="lazy"
                                        className="w-full h-full object-cover object-top group-hover:scale-105 transition-transform duration-500"
                                    />
                                    <span className="absolute bottom-2.5 left-1/2 -translate-x-1/2 whitespace-nowrap px-3 py-1 rounded-full bg-[#e81140] text-white text-[11px] font-bold shadow-md">
                                        {topper.merit}
                                    </span>
                                </div>
                                <div className="p-4 flex-1 flex flex-col justify-center">
                                    <h3 className="text-sm sm:text-base font-extrabold text-slate-900 dark:text-white">
                                        {topper.name}
                                    </h3>
                                    <p className="text-xs sm:text-sm font-semibold text-[#e81140] mt-0.5">
                                        {topper.college}
                                    </p>
                                    <p className="text-[11px] text-slate-500 dark:text-slate-400 mt-1">
                                        {topper.session}
                                    </p>
                                </div>
                            </div>
                        ))}
                    </div>
                </div>
            </section>

            {/* Section 5: EdGenie Stats & Join Now Strip */}
            <section className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 pt-14 sm:pt-18">
                <div className="rounded-3xl bg-gradient-to-r from-[#0C0E14] via-[#1b1019] to-[#2d0a16] text-white p-8 sm:p-12 shadow-xl border border-slate-800 flex flex-col lg:flex-row items-center justify-between gap-8">
                    <div className="space-y-3 text-center lg:text-left max-w-2xl">
                        <div className="inline-flex items-center gap-2 px-3 py-1 rounded-full bg-[#e81140]/20 text-[#ff4d73] text-xs font-bold">
                            <GraduationCap className="w-4 h-4" />
                            <span>EdGenie — Medical & Varsity Admission Hub</span>
                        </div>
                        <h2 className="text-2xl sm:text-3xl font-extrabold leading-tight">
                            স্বপ্নের মেডিকেল ও ভার্সিটি প্রস্তুতি শুরু হোক আজই
                        </h2>
                        <div className="flex flex-wrap items-center justify-center lg:justify-start gap-4 pt-2 text-xs sm:text-sm text-slate-300">
                            <span className="inline-flex items-center gap-1.5">
                                <Users className="w-4 h-4 text-[#e81140]" /> ১১,০০০+ শিক্ষার্থী
                            </span>
                            <span className="inline-flex items-center gap-1.5">
                                <CheckCircle2 className="w-4 h-4 text-[#e81140]" /> ৩,৩০০+ রেকর্ডেড ও লাইভ লেকচার
                            </span>
                            <span className="inline-flex items-center gap-1.5">
                                <Award className="w-4 h-4 text-[#e81140]" /> ১,৬৮৫+ মডেল টেস্ট ও ৭৪,০০০+ MCQ
                            </span>
                        </div>
                    </div>

                    <div className="flex flex-wrap items-center justify-center gap-3 shrink-0">
                        <Link
                            to="/login"
                            className="px-7 py-3.5 rounded-xl bg-[#e81140] hover:bg-[#c70d36] text-white font-bold text-sm sm:text-base shadow-lg shadow-[#e81140]/30 transition-all"
                        >
                            Join Now
                        </Link>
                        <Link
                            to="/courses"
                            className="px-7 py-3.5 rounded-xl bg-white/10 hover:bg-white/20 text-white font-bold text-sm sm:text-base border border-white/15 transition-all"
                        >
                            কোর্সগুলো দেখুন
                        </Link>
                    </div>
                </div>
            </section>
        </div>
    );
};
