import React, { useEffect, useMemo, useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { apiClient, formatBDT } from '../../api/client';
import { Course } from '../../types';
import {
    ArrowRight,
    Award,
    BookOpen,
    ChevronLeft,
    ChevronRight,
    ClipboardList,
    GraduationCap,
    Sparkles,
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

interface CategoryHighlightCard {
    id: string;
    title: string;
    subtitle: string;
    meta: string;
    icon: React.ComponentType<{ className?: string }>;
    accentBg: string;
    accentText: string;
    hoverBorder: string;
    glowBg: string;
    targetTab?: BatchTabKey;
    linkTo?: string;
}

const CATEGORY_CARDS: CategoryHighlightCard[] = [
    {
        id: 'cat-medical',
        title: 'মেডিকেল অ্যাডমিশন',
        subtitle: 'Pre-Medical, Full Course & Comeback',
        meta: 'HSC\'25 • HSC\'26 • 2nd Timer',
        icon: Stethoscope,
        accentBg: 'bg-[#e81140]/10 dark:bg-[#e81140]/20',
        accentText: 'text-[#e81140]',
        hoverBorder: 'hover:border-[#e81140]/50',
        glowBg: 'from-[#e81140]/10 to-transparent',
        targetTab: 'highlight',
    },
    {
        id: 'cat-varsity',
        title: 'ভার্সিটি ক ও প্রশ্নব্যাংক',
        subtitle: 'DU • JU • RU • CU • GST সলভিং',
        meta: 'মাস্টার সলভিং ব্যাচ',
        icon: GraduationCap,
        accentBg: 'bg-indigo-500/10 dark:bg-indigo-500/20',
        accentText: 'text-indigo-600 dark:text-indigo-400',
        hoverBorder: 'hover:border-indigo-500/50',
        glowBg: 'from-indigo-500/10 to-transparent',
        linkTo: '/courses?search=Varsity',
    },
    {
        id: 'cat-hsc',
        title: 'HSC একাডেমিক (২৭ ও ২৮)',
        subtitle: 'একাডেমিক টু এডমিশন ও মেন্টরশিপ',
        meta: 'সাইকেল ব্যাচ ও FRP',
        icon: BookOpen,
        accentBg: 'bg-emerald-500/10 dark:bg-emerald-500/20',
        accentText: 'text-emerald-600 dark:text-emerald-400',
        hoverBorder: 'hover:border-emerald-500/50',
        glowBg: 'from-emerald-500/10 to-transparent',
        targetTab: 'hsc28',
    },
    {
        id: 'cat-exams',
        title: 'অনলাইন MCQ এক্সাম',
        subtitle: '১,৬৮৫+ মডেল টেস্ট ও ৭৪,০০০+ প্রশ্ন',
        meta: 'তাৎক্ষণিক রেজাল্ট ও ব্যাখ্যা',
        icon: ClipboardList,
        accentBg: 'bg-amber-500/10 dark:bg-amber-500/20',
        accentText: 'text-amber-600 dark:text-amber-400',
        hoverBorder: 'hover:border-amber-500/50',
        glowBg: 'from-amber-500/10 to-transparent',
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
            matchKeyword: 'hsc 27',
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
            matchKeyword: 'final revision',
            fallbackPrice: 0,
            badge: 'Free',
        },
        {
            title: 'HSC 27 - Final Revision Program Premium Phase',
            image: '/storage/home-media/2026/09/WhatsApp-Image-2026-09-02-at-17.54.40.jpeg',
            matchKeyword: 'hsc 27',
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
    const [searchParams, setSearchParams] = useSearchParams();
    const initialTab = (searchParams.get('tab') as BatchTabKey) || 'highlight';
    const [activeTab, setActiveTab] = useState<BatchTabKey>(
        BATCH_TABS.some((t) => t.key === initialTab) ? initialTab : 'highlight'
    );
    const [slideIdx, setSlideIdx] = useState(0);
    const [courses, setCourses] = useState<Course[]>([]);

    useEffect(() => {
        const paramTab = searchParams.get('tab') as BatchTabKey | null;
        if (paramTab && BATCH_TABS.some((t) => t.key === paramTab)) {
            setActiveTab(paramTab);
        }
    }, [searchParams]);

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
            .get('/courses?per_page=150')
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
            {/* Section 1: Hero Banner Carousel (ThuhaShop Style) */}
            <section className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 pt-5 sm:pt-7">
                <div className="relative rounded-2xl sm:rounded-3xl overflow-hidden shadow-lg border border-slate-200/80 dark:border-slate-800 bg-slate-900 aspect-[16/7] sm:aspect-[16/6.2]">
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
                                className="w-full h-full object-cover"
                            />
                        </Link>
                    ))}

                    {/* Prev / Next Controls */}
                    <button
                        type="button"
                        onClick={() => setSlideIdx((prev) => (prev - 1 + HERO_SLIDES.length) % HERO_SLIDES.length)}
                        aria-label="Previous slide"
                        className="absolute left-3 sm:left-4 top-1/2 -translate-y-1/2 z-20 w-9 h-9 sm:w-11 sm:h-11 rounded-full bg-black/45 hover:bg-[#e81140] text-white flex items-center justify-center backdrop-blur-xs transition-colors cursor-pointer"
                    >
                        <ChevronLeft className="w-5 h-5" />
                    </button>
                    <button
                        type="button"
                        onClick={() => setSlideIdx((prev) => (prev + 1) % HERO_SLIDES.length)}
                        aria-label="Next slide"
                        className="absolute right-3 sm:right-4 top-1/2 -translate-y-1/2 z-20 w-9 h-9 sm:w-11 sm:h-11 rounded-full bg-black/45 hover:bg-[#e81140] text-white flex items-center justify-center backdrop-blur-xs transition-colors cursor-pointer"
                    >
                        <ChevronRight className="w-5 h-5" />
                    </button>

                    {/* Dots */}
                    <div className="absolute bottom-3 sm:bottom-4 left-1/2 -translate-x-1/2 z-20 flex items-center gap-2">
                        {HERO_SLIDES.map((s, idx) => (
                            <button
                                key={s.id}
                                type="button"
                                onClick={() => setSlideIdx(idx)}
                                aria-label={`Slide ${idx + 1}`}
                                className={`h-2.5 rounded-full transition-all cursor-pointer ${
                                    idx === slideIdx
                                        ? 'w-8 bg-[#e81140]'
                                        : 'w-2.5 bg-white/70 hover:bg-white'
                                }`}
                            />
                        ))}
                    </div>
                </div>
            </section>

            {/* Section 2: Modern Interactive Category Cards */}
            <section className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 pt-8 sm:pt-10">
                <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4 sm:gap-5">
                    {CATEGORY_CARDS.map((card) => {
                        const Icon = card.icon;
                        const inner = (
                            <>
                                <div
                                    className={`pointer-events-none absolute -right-10 -top-10 w-32 h-32 rounded-full bg-gradient-to-br ${card.glowBg} opacity-70 group-hover:scale-125 transition-transform duration-500`}
                                />
                                <div className="relative z-10 flex items-start justify-between gap-3">
                                    <div
                                        className={`w-12 h-12 rounded-2xl ${card.accentBg} ${card.accentText} flex items-center justify-center shrink-0 group-hover:scale-110 transition-transform duration-300`}
                                    >
                                        <Icon className="w-6 h-6" />
                                    </div>
                                    <span className="inline-flex items-center justify-center w-8 h-8 rounded-full bg-slate-100 dark:bg-slate-800 text-slate-500 dark:text-slate-400 group-hover:bg-[#e81140] group-hover:text-white transition-colors">
                                        <ArrowRight className="w-4 h-4 group-hover:translate-x-0.5 transition-transform" />
                                    </span>
                                </div>

                                <div className="relative z-10 mt-4">
                                    <h3 className="text-base sm:text-lg font-extrabold text-slate-900 dark:text-white group-hover:text-[#e81140] transition-colors leading-snug">
                                        {card.title}
                                    </h3>
                                    <p className="text-xs sm:text-sm text-slate-600 dark:text-slate-400 mt-1 line-clamp-1">
                                        {card.subtitle}
                                    </p>
                                </div>

                                <div className="relative z-10 mt-4 pt-3 border-t border-slate-100 dark:border-slate-800/80 flex items-center justify-between">
                                    <span className={`text-[11px] font-bold px-2.5 py-1 rounded-full ${card.accentBg} ${card.accentText}`}>
                                        {card.meta}
                                    </span>
                                    <span className="text-xs font-bold text-slate-500 dark:text-slate-400 group-hover:text-[#e81140] transition-colors">
                                        দেখুন
                                    </span>
                                </div>
                            </>
                        );

                        const cardClasses = `group relative overflow-hidden rounded-2xl border border-slate-200/90 dark:border-slate-800 bg-white dark:bg-slate-900 p-5 shadow-xs hover:shadow-xl ${card.hoverBorder} transition-all duration-300 hover:-translate-y-1 text-left flex flex-col justify-between cursor-pointer`;

                        if (card.linkTo) {
                            return (
                                <Link key={card.id} to={card.linkTo} className={cardClasses}>
                                    {inner}
                                </Link>
                            );
                        }

                        return (
                            <button
                                key={card.id}
                                type="button"
                                onClick={() => handleWingClick(card.targetTab || 'highlight')}
                                className={cardClasses}
                            >
                                {inner}
                            </button>
                        );
                    })}
                </div>
            </section>

            {/* Section 3: Tabbed Programs Showcase (Highlight | HSC'25 | HSC'26 | HSC'27 | HSC'28) */}
            <section id="programs" className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 pt-14 sm:pt-20 scroll-mt-20">
                <div className="text-center mb-8">
                    <span className="inline-flex items-center gap-1.5 px-3.5 py-1 rounded-full bg-[#e81140]/10 text-[#e81140] text-xs font-bold mb-3">
                        <Sparkles className="w-3.5 h-3.5" />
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
                                                <span className="text-base font-extrabold text-emerald-600 dark:text-emerald-400">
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
