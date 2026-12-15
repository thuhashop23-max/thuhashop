import React, { useEffect, useState } from 'react';
import { useParams, useNavigate, Link } from 'react-router-dom';
import { apiClient, formatBDT, getImageUrl } from '../../api/client';
import { Course } from '../../types';
import { MathView } from '../../components/shared/MathView';
import { useAuth } from '../../context/AuthContext';
import {
    BookOpen,
    Users,
    Clock,
    PlayCircle,
    CheckCircle2,
    Lock,
    Zap,
    ChevronDown,
    ChevronUp,
    ChevronRight,
    ShieldCheck,
    ArrowRight,
    Calendar,
    GraduationCap,
    FileText,
    ExternalLink,
    X,
    Copy,
    Check,
    Key,
    Award,
    Layers,
    ClipboardList,
    BadgeCheck,
    Tag,
} from 'lucide-react';

const DEFAULT_FEATURES = [
    'Full HD রেকর্ডেড ও লাইভ লেকচার + ডাউট সলভিং সাপোর্ট',
    'অধ্যায়ভিত্তিক ডাউনলোডেবল লেকচার শিট ও প্র্যাকটিস পিডিএফ',
    'অনলাইন MCQ মডেল টেস্ট, তাৎক্ষণিক রেজাল্ট ও মেরিট লিস্ট',
    'যেকোনো ডিভাইস থেকে আনলিমিটেড ক্লাস দেখার সুবিধা',
];

const QUICK_NAV_ITEMS = [
    { id: 'overview', label: 'কোর্স পরিচিতি' },
    { id: 'curriculum', label: 'সিলেবাস ও ক্লাস' },
    { id: 'instructors', label: 'মেন্টর প্যানেল' },
    { id: 'edgenie-edge', label: 'কেন EdGenie?' },
];

export const CourseDetailsPage: React.FC = () => {
    const { slug } = useParams<{ slug: string }>();
    const navigate = useNavigate();
    const { user } = useAuth();

    const [course, setCourse] = useState<Course | null>(null);
    const [isEnrolled, setIsEnrolled] = useState(false);
    const [accessKey, setAccessKey] = useState<string | null>(null);
    const [copiedAccessKey, setCopiedAccessKey] = useState(false);
    const [loading, setLoading] = useState(true);
    const [openSections, setOpenSections] = useState<Record<number, boolean>>({});
    const [enrollingFree, setEnrollingFree] = useState(false);
    const [copiedCoupon, setCopiedCoupon] = useState(false);
    const [showHowToBuyModal, setShowHowToBuyModal] = useState(false);
    const [activeNav, setActiveNav] = useState<string>('overview');

    // Live countdown timer state
    const [timeLeft, setTimeLeft] = useState({
        days: 18,
        hours: 20,
        minutes: 10,
        seconds: 28,
    });

    useEffect(() => {
        if (!course?.enable_discount_timer) return;

        const updateTimer = () => {
            if (course?.discount_deadline) {
                const diff = new Date(course.discount_deadline).getTime() - new Date().getTime();
                if (diff > 0) {
                    setTimeLeft({
                        days: Math.floor(diff / (1000 * 60 * 60 * 24)),
                        hours: Math.floor((diff / (1000 * 60 * 60)) % 24),
                        minutes: Math.floor((diff / 1000 / 60) % 60),
                        seconds: Math.floor((diff / 1000) % 60),
                    });
                    return;
                } else {
                    setTimeLeft({ days: 0, hours: 0, minutes: 0, seconds: 0 });
                    return;
                }
            }
            const now = new Date();
            const target = new Date(now.getFullYear(), now.getMonth(), now.getDate() + 18, 23, 59, 59);
            const diff = Math.max(0, target.getTime() - now.getTime());
            setTimeLeft({
                days: Math.floor(diff / (1000 * 60 * 60 * 24)),
                hours: Math.floor((diff / (1000 * 60 * 60)) % 24),
                minutes: Math.floor((diff / 1000 / 60) % 60),
                seconds: Math.floor((diff / 1000) % 60),
            });
        };

        updateTimer();
        const interval = setInterval(updateTimer, 1000);
        return () => clearInterval(interval);
    }, [course?.enable_discount_timer, course?.discount_deadline]);

    useEffect(() => {
        const fetchCourse = async () => {
            try {
                const { data } = await apiClient.get(`/courses/${slug}`);
                setCourse(data.course);
                setIsEnrolled(data.is_enrolled || false);
                setAccessKey(data.access_key || null);
                if (data.course?.sections) {
                    const expanded: Record<number, boolean> = {};
                    data.course.sections.forEach((s: any, idx: number) => {
                        expanded[s.id] = idx < 3;
                    });
                    setOpenSections(expanded);
                }
            } catch {
                navigate('/courses');
            } finally {
                setLoading(false);
            }
        };
        fetchCourse();
    }, [slug, navigate]);

    const handleCopyAccessKey = (key: string) => {
        navigator.clipboard?.writeText(key);
        setCopiedAccessKey(true);
        setTimeout(() => setCopiedAccessKey(false), 2500);
    };

    const toggleSection = (id: number) => {
        setOpenSections((prev) => ({ ...prev, [id]: !prev[id] }));
    };

    const allSectionsExpanded = Boolean(
        course?.sections && course.sections.length > 0 && course.sections.every((s) => openSections[s.id])
    );

    const toggleAllSections = () => {
        if (!course?.sections) return;
        const nextState = !allSectionsExpanded;
        const updated: Record<number, boolean> = {};
        course.sections.forEach((s) => {
            updated[s.id] = nextState;
        });
        setOpenSections(updated);
    };

    const scrollToSection = (id: string) => {
        setActiveNav(id);
        const el = document.getElementById(id);
        if (el) {
            el.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
    };

    const handleFreeEnroll = async () => {
        if (!user) {
            navigate('/login');
            return;
        }
        if (!course) return;

        setEnrollingFree(true);
        try {
            await apiClient.post(`/courses/${course.id}/enroll-free`);
            setIsEnrolled(true);
            const firstLesson = course.sections?.[0]?.lessons?.[0];
            if (firstLesson) {
                navigate(`/learning/${course.id}/lessons/${firstLesson.id}`);
            } else {
                navigate('/student/my-courses');
            }
        } catch (err: any) {
            alert(err.response?.data?.message || 'Enrollment failed.');
        } finally {
            setEnrollingFree(false);
        }
    };

    if (loading) {
        return (
            <div className="min-h-screen bg-[#f8f9fb] dark:bg-slate-950">
                <div className="bg-[#0C0E14] py-16">
                    <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 animate-pulse grid grid-cols-1 lg:grid-cols-12 gap-10">
                        <div className="lg:col-span-7 space-y-4">
                            <div className="h-6 bg-white/10 rounded-lg w-40" />
                            <div className="h-12 bg-white/10 rounded-xl w-4/5" />
                            <div className="h-5 bg-white/10 rounded w-2/3" />
                        </div>
                        <div className="lg:col-span-5 h-64 bg-white/10 rounded-3xl" />
                    </div>
                </div>
                <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-12 animate-pulse grid grid-cols-1 lg:grid-cols-12 gap-8">
                    <div className="lg:col-span-8 h-96 bg-slate-200 dark:bg-slate-800 rounded-3xl" />
                    <div className="lg:col-span-4 h-96 bg-slate-200 dark:bg-slate-800 rounded-3xl" />
                </div>
            </div>
        );
    }

    if (!course) return null;

    const allInstructors: any[] =
        course.instructors && course.instructors.length > 0
            ? course.instructors
            : course.instructor
              ? [course.instructor]
              : [];

    const firstLessonId = course.sections?.[0]?.lessons?.[0]?.id;
    const totalEnrolled = (course.fake_enrollment_count || 0) + (course.enrollments_count || 0);
    const totalSections = course.sections?.length || 0;
    const totalLessons =
        course.lessons_count ||
        (course.sections?.reduce((acc, s) => acc + (s.lessons?.length || 0), 0) ?? 0);
    const courseFeatures = course.features && course.features.length > 0 ? course.features : DEFAULT_FEATURES;

    const effectivePrice =
        course.sale_price !== null &&
        course.sale_price !== undefined &&
        Number(course.sale_price) < Number(course.price)
            ? Number(course.sale_price)
            : (course.effective_price ?? Number(course.price));
    const hasDiscount =
        course.sale_price !== null &&
        course.sale_price !== undefined &&
        Number(course.sale_price) < Number(course.price);
    const discountPercent =
        hasDiscount && Number(course.price) > 0
            ? Math.round(((Number(course.price) - Number(course.sale_price)) / Number(course.price)) * 100)
            : 0;
    const isTimerActive = Boolean(course.enable_discount_timer);
    const promoCoupon = course.coupon_code || (isTimerActive ? 'EDGENIE500' : '');
    const discountAmount = hasDiscount ? Math.round(Number(course.price) - Number(course.sale_price)) : 500;
    const discountText = course.coupon_discount_text || (hasDiscount ? `৳${discountAmount} ছাড়` : '৳৫০০ ছাড়');
    const thumbSrc = course.thumbnail || (course as any).thumbnail_url;

    const handleApplyCoupon = () => {
        if (navigator.clipboard) {
            navigator.clipboard.writeText(promoCoupon);
        }
        setCopiedCoupon(true);
        setTimeout(() => setCopiedCoupon(false), 2500);
        navigate(`/checkout/${course.slug}?coupon=${promoCoupon}`);
    };

    return (
        <div className="bg-[#f8f9fb] dark:bg-slate-950 min-h-screen pb-28 lg:pb-20 transition-colors">
            {/* ================================================================
             * 1. BESPOKE EDGENIE CINEMA HERO (Split Editorial + Preview Stage)
             * ================================================================ */}
            <section className="relative overflow-hidden bg-[#0C0E14] text-white pt-6 pb-16 sm:pt-8 sm:pb-20 border-b border-white/10">
                {/* Subtle Architectural Grid & Crimson Glow */}
                <div
                    className="pointer-events-none absolute inset-0 opacity-[0.06]"
                    style={{
                        backgroundImage:
                            'linear-gradient(to right, #ffffff 1px, transparent 1px), linear-gradient(to bottom, #ffffff 1px, transparent 1px)',
                        backgroundSize: '42px 42px',
                    }}
                />
                <div className="pointer-events-none absolute -top-28 right-1/4 w-[460px] h-[460px] rounded-full bg-[#e81140]/20 blur-[110px]" />
                <div className="pointer-events-none absolute -bottom-32 -left-16 w-[360px] h-[360px] rounded-full bg-[#e81140]/12 blur-[90px]" />

                <div className="relative z-10 max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                    {/* Breadcrumb Trail */}
                    <nav className="flex items-center flex-wrap gap-1.5 text-xs font-medium text-slate-400 mb-6">
                        <Link to="/" className="hover:text-white transition-colors">
                            হোম
                        </Link>
                        <ChevronRight className="w-3.5 h-3.5 text-slate-600" />
                        <Link to="/courses" className="hover:text-white transition-colors">
                            কোর্সসমূহ
                        </Link>
                        <ChevronRight className="w-3.5 h-3.5 text-slate-600" />
                        <span className="text-[#ff5d88] font-semibold line-clamp-1 max-w-xs sm:max-w-md">
                            {course.title}
                        </span>
                    </nav>

                    <div className="grid grid-cols-1 lg:grid-cols-12 gap-8 lg:gap-12 items-center">
                        {/* Left 7 Columns: Editorial Headline & Telemetry */}
                        <div className="lg:col-span-7 space-y-5">
                            {/* Brand Flagship Pill */}
                            <div className="flex flex-wrap items-center gap-2.5">
                                <span className="inline-flex items-center gap-2 px-3.5 py-1.5 rounded-full bg-[#e81140] text-white text-[11px] font-extrabold uppercase tracking-wider shadow-lg shadow-[#e81140]/30">
                                    <Zap className="w-3.5 h-3.5" />
                                    <span>EdGenie Program</span>
                                </span>
                                <span className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-full bg-white/[0.07] border border-white/10 text-[11px] font-bold text-slate-200">
                                    <span className="w-2 h-2 rounded-full bg-[#ff5d88] animate-pulse" />
                                    <span>ভর্তি চলছে</span>
                                </span>
                                {discountPercent > 0 && (
                                    <span className="inline-flex items-center gap-1 px-3 py-1.5 rounded-full bg-[#e81140]/15 border border-[#e81140]/40 text-[11px] font-extrabold text-[#ff98b2]">
                                        <Tag className="w-3 h-3" />
                                        <span>{discountPercent}% স্পেশাল ছাড়</span>
                                    </span>
                                )}
                            </div>

                            {/* Course Title */}
                            <h1 className="text-2xl sm:text-4xl lg:text-[42px] font-black tracking-tight leading-[1.18] text-white">
                                {course.title}
                            </h1>

                            {/* Short Description */}
                            <p className="text-sm sm:text-base text-slate-300 leading-relaxed max-w-2xl">
                                {course.short_description ||
                                    'মেডিকেল ও ভার্সিটি ভর্তি প্রস্তুতির জন্য EdGenie-র বিশেষজ্ঞ মেন্টরদের তৈরি সম্পূর্ণ গুছানো অনলাইন ব্যাচ।'}
                            </p>

                            {/* 3 Bespoke EdGenie Metric Tiles */}
                            <div className="grid grid-cols-3 gap-2.5 sm:gap-3.5 pt-2 max-w-xl">
                                <div className="rounded-2xl bg-white/[0.05] border border-white/10 px-3.5 py-3 backdrop-blur-xs">
                                    <div className="flex items-center gap-1.5 text-[11px] font-semibold text-slate-400">
                                        <BookOpen className="w-3.5 h-3.5 text-[#ff5d88]" />
                                        <span>মোট ক্লাস</span>
                                    </div>
                                    <div className="text-lg sm:text-2xl font-black text-white mt-0.5 leading-tight">
                                        {totalLessons}+
                                    </div>
                                </div>

                                <div className="rounded-2xl bg-white/[0.05] border border-white/10 px-3.5 py-3 backdrop-blur-xs">
                                    <div className="flex items-center gap-1.5 text-[11px] font-semibold text-slate-400">
                                        <Users className="w-3.5 h-3.5 text-[#ff5d88]" />
                                        <span>শিক্ষার্থী</span>
                                    </div>
                                    <div className="text-lg sm:text-2xl font-black text-white mt-0.5 leading-tight">
                                        {totalEnrolled.toLocaleString()}
                                    </div>
                                </div>

                                <div className="rounded-2xl bg-white/[0.05] border border-white/10 px-3.5 py-3 backdrop-blur-xs">
                                    <div className="flex items-center gap-1.5 text-[11px] font-semibold text-slate-400">
                                        <Layers className="w-3.5 h-3.5 text-[#ff5d88]" />
                                        <span>অধ্যায় / সেকশন</span>
                                    </div>
                                    <div className="text-lg sm:text-2xl font-black text-white mt-0.5 leading-tight">
                                        {totalSections}টি
                                    </div>
                                </div>
                            </div>

                            {/* Mentor Quick Strip */}
                            {allInstructors.length > 0 && (
                                <button
                                    type="button"
                                    onClick={() => scrollToSection('instructors')}
                                    className="inline-flex items-center gap-3 pt-1 group cursor-pointer text-left"
                                >
                                    <div className="flex -space-x-2.5 overflow-hidden">
                                        {allInstructors.slice(0, 4).map((inst: any) => {
                                            const p =
                                                inst.photo_url ||
                                                inst.teacher_profile?.photo_url ||
                                                inst.teacherProfile?.photo_url;
                                            return p ? (
                                                <img
                                                    key={inst.id}
                                                    src={getImageUrl(p)}
                                                    alt={inst.name}
                                                    className="inline-block h-9 w-9 rounded-full ring-2 ring-[#0C0E14] object-cover object-top"
                                                />
                                            ) : (
                                                <div
                                                    key={inst.id}
                                                    className="inline-flex h-9 w-9 items-center justify-center rounded-full bg-[#e81140] text-xs font-black text-white ring-2 ring-[#0C0E14]"
                                                >
                                                    {inst.name.charAt(0).toUpperCase()}
                                                </div>
                                            );
                                        })}
                                    </div>
                                    <div>
                                        <span className="block text-[11px] text-slate-400 font-semibold">
                                            মেন্টর প্যানেল
                                        </span>
                                        <span className="text-xs sm:text-sm font-bold text-white group-hover:text-[#ff5d88] transition-colors line-clamp-1">
                                            {allInstructors.map((i: any) => i.name).join(', ')}
                                        </span>
                                    </div>
                                </button>
                            )}
                        </div>

                        {/* Right 5 Columns: Custom EdGenie Showcase Preview Frame */}
                        <div className="lg:col-span-5">
                            <div className="relative group">
                                {/* Crimson Glow Halo Behind Frame */}
                                <div className="pointer-events-none absolute -inset-1 rounded-[28px] bg-gradient-to-tr from-[#e81140]/50 via-transparent to-[#ff5d88]/30 blur-md opacity-70 group-hover:opacity-100 transition-opacity" />

                                <div className="relative rounded-[26px] bg-[#141722] border border-white/15 p-2.5 shadow-2xl overflow-hidden">
                                    {/* Course Thumbnail Showcase */}
                                    <div className="relative aspect-video rounded-[18px] overflow-hidden bg-[#0C0E14]">
                                        {thumbSrc ? (
                                            <img
                                                src={getImageUrl(thumbSrc)}
                                                alt={course.title}
                                                className="w-full h-full object-cover group-hover:scale-[1.03] transition-transform duration-500"
                                                onError={(e) => {
                                                    (e.currentTarget as HTMLElement).style.display = 'none';
                                                    const fallback = e.currentTarget.parentElement?.querySelector(
                                                        '.hero-course-fallback'
                                                    ) as HTMLElement;
                                                    if (fallback) fallback.style.display = 'flex';
                                                }}
                                            />
                                        ) : null}
                                        <div
                                            className={`hero-course-fallback w-full h-full ${thumbSrc ? 'hidden' : 'flex'} flex-col items-center justify-center gap-2 bg-gradient-to-br from-[#0C0E14] via-[#1c0c14] to-[#3a0a1a] text-white`}
                                        >
                                            <div className="w-14 h-14 rounded-2xl bg-[#e81140]/20 border border-[#e81140]/40 flex items-center justify-center">
                                                <BookOpen className="w-7 h-7 text-[#ff5d88]" />
                                            </div>
                                            <span className="text-xs font-extrabold tracking-widest uppercase text-white/70">
                                                EdGenie Academy
                                            </span>
                                        </div>

                                        {/* Play / How-to-Enroll Trigger Pill */}
                                        <button
                                            type="button"
                                            onClick={() => setShowHowToBuyModal(true)}
                                            className="absolute bottom-3 left-3 inline-flex items-center gap-2 px-3.5 py-2 rounded-xl bg-[#0C0E14]/85 hover:bg-[#e81140] text-white text-xs font-extrabold backdrop-blur-md border border-white/15 shadow-lg transition-all cursor-pointer"
                                        >
                                            <PlayCircle className="w-4 h-4 text-[#ff5d88] group-hover:text-white" />
                                            <span>কীভাবে ভর্তি হবেন?</span>
                                        </button>

                                        {/* EdGenie Verified Badge */}
                                        <span className="absolute top-3 right-3 inline-flex items-center gap-1 px-2.5 py-1 rounded-lg bg-[#0C0E14]/80 backdrop-blur-md border border-white/15 text-[10px] font-extrabold text-white">
                                            <BadgeCheck className="w-3.5 h-3.5 text-[#ff5d88]" />
                                            <span>EdGenie Verified</span>
                                        </span>
                                    </div>

                                    {/* Bottom Strip inside Showcase Frame */}
                                    <div className="mt-2.5 px-2.5 py-2 rounded-[14px] bg-white/[0.04] border border-white/[0.07] flex items-center justify-between gap-3">
                                        <div className="flex items-center gap-2 text-xs text-slate-300 font-semibold">
                                            <Calendar className="w-4 h-4 text-[#ff5d88] shrink-0" />
                                            <span>
                                                ক্লাস শুরু:{' '}
                                                <strong className="text-white">
                                                    {course.class_starts_at || 'চলমান ব্যাচ'}
                                                </strong>
                                            </span>
                                        </div>
                                        <span className="text-[11px] font-extrabold text-[#ff5d88] whitespace-nowrap">
                                            HD + PDF + MCQ
                                        </span>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </section>

            {/* ================================================================
             * 2. FLOATING EDGENIE QUICK-JUMP NAVIGATION DOCK (Matches HomePage!)
             * ================================================================ */}
            <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 -mt-7 relative z-30">
                <div className="bg-white/95 dark:bg-slate-900/95 backdrop-blur-xl rounded-2xl border border-slate-200/90 dark:border-slate-800 shadow-xl shadow-slate-900/10 dark:shadow-black/40 px-3 py-2.5 flex items-center justify-between gap-3 overflow-x-auto">
                    <div className="flex items-center gap-1.5 sm:gap-2 shrink-0">
                        {QUICK_NAV_ITEMS.map((item) => {
                            const isActive = activeNav === item.id;
                            return (
                                <button
                                    key={item.id}
                                    type="button"
                                    onClick={() => scrollToSection(item.id)}
                                    className={`px-3.5 sm:px-4 py-2 rounded-xl text-xs sm:text-sm font-extrabold transition-all cursor-pointer whitespace-nowrap ${
                                        isActive
                                            ? 'bg-[#e81140] text-white shadow-md shadow-[#e81140]/25'
                                            : 'text-slate-600 dark:text-slate-300 hover:bg-slate-100 dark:hover:bg-slate-800 hover:text-[#e81140]'
                                    }`}
                                >
                                    {item.label}
                                </button>
                            );
                        })}
                    </div>

                    {/* Desktop Quick Action Hint */}
                    <div className="hidden md:flex items-center gap-3 pl-4 border-l border-slate-200 dark:border-slate-800 shrink-0">
                        <div className="text-right">
                            <span className="block text-[10px] font-bold text-slate-400 uppercase tracking-wider">
                                কোর্স ফি
                            </span>
                            <span className="text-sm font-black text-[#e81140]">
                                {course.price === 0 ? 'ফ্রি' : formatBDT(effectivePrice)}
                            </span>
                        </div>
                        {isEnrolled ? (
                            <Link
                                to={
                                    firstLessonId
                                        ? `/learning/${course.id}/lessons/${firstLessonId}`
                                        : '/student/my-courses'
                                }
                                className="px-4 py-2 rounded-xl bg-[#0C0E14] hover:bg-[#e81140] text-white text-xs font-extrabold transition-colors"
                            >
                                ক্লাসে যান
                            </Link>
                        ) : course.price === 0 ? (
                            <button
                                type="button"
                                onClick={handleFreeEnroll}
                                disabled={enrollingFree}
                                className="px-4 py-2 rounded-xl bg-[#e81140] hover:bg-[#c70d36] text-white text-xs font-extrabold transition-colors cursor-pointer"
                            >
                                ফ্রি এনরোল
                            </button>
                        ) : (
                            <Link
                                to={`/checkout/${course.slug}${promoCoupon ? `?coupon=${promoCoupon}` : ''}`}
                                className="px-4 py-2 rounded-xl bg-[#e81140] hover:bg-[#c70d36] text-white text-xs font-extrabold transition-colors inline-flex items-center gap-1"
                            >
                                <span>ভর্তি হোন</span>
                                <ArrowRight className="w-3.5 h-3.5" />
                            </Link>
                        )}
                    </div>
                </div>
            </div>

            {/* ================================================================
             * 3. MAIN EDITORIAL BODY + CUSTOM EDGENIE ADMISSION PASS SIDEBAR
             * ================================================================ */}
            <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 pt-8 sm:pt-10">
                <div className="grid grid-cols-1 lg:grid-cols-12 gap-8 lg:gap-10 items-start">
                    {/* LEFT 8 COLUMNS: Bespoke EdGenie Content Stack */}
                    <div className="order-2 lg:order-1 lg:col-span-8 space-y-8">
                        {/* A. Course Highlights Bento Matrix */}
                        <section className="bg-white dark:bg-slate-900 rounded-[26px] border border-slate-200/80 dark:border-slate-800 p-6 sm:p-7 shadow-xs">
                            <div className="flex items-center justify-between gap-3 mb-5">
                                <div className="flex items-center gap-3">
                                    <div className="w-9 h-9 rounded-xl bg-[#e81140] text-white flex items-center justify-center shadow-md shadow-[#e81140]/25 shrink-0">
                                        <Zap className="w-4 h-4" />
                                    </div>
                                    <div>
                                        <h2 className="text-lg sm:text-xl font-black text-slate-900 dark:text-white tracking-tight">
                                            এই ব্যাচে যা যা পাচ্ছো
                                        </h2>
                                        <p className="text-xs text-slate-500 dark:text-slate-400">
                                            EdGenie-র স্পেশাল ফিচার ও প্রিপারেশন সাপোর্ট
                                        </p>
                                    </div>
                                </div>
                            </div>

                            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                {courseFeatures.map((feat, idx) => (
                                    <div
                                        key={idx}
                                        className="flex items-start gap-3 p-3.5 rounded-2xl bg-[#f8f9fb] dark:bg-slate-800/50 border border-slate-200/70 dark:border-slate-800 hover:border-[#e81140]/40 transition-colors"
                                    >
                                        <div className="w-7 h-7 rounded-lg bg-[#e81140]/12 text-[#e81140] flex items-center justify-center shrink-0 mt-0.5">
                                            <CheckCircle2 className="w-4 h-4" />
                                        </div>
                                        <span className="text-xs sm:text-sm font-semibold text-slate-700 dark:text-slate-200 leading-snug">
                                            {feat}
                                        </span>
                                    </div>
                                ))}
                            </div>
                        </section>

                        {/* B. Course Overview / Details (#overview) */}
                        <section
                            id="overview"
                            className="scroll-mt-24 bg-white dark:bg-slate-900 rounded-[26px] border border-slate-200/80 dark:border-slate-800 p-6 sm:p-8 shadow-xs space-y-5"
                        >
                            <div className="flex items-center gap-3 pb-4 border-b border-slate-100 dark:border-slate-800">
                                <span className="w-1.5 h-7 rounded-full bg-gradient-to-b from-[#e81140] to-[#0C0E14] shrink-0" />
                                <div>
                                    <span className="block text-[10px] font-extrabold uppercase tracking-widest text-[#e81140]">
                                        EdGenie Overview
                                    </span>
                                    <h2 className="text-lg sm:text-xl font-black text-slate-900 dark:text-white tracking-tight">
                                        কোর্স সম্পর্কে বিস্তারিত
                                    </h2>
                                </div>
                            </div>

                            {course.description ? (
                                <MathView
                                    content={course.description}
                                    className="text-sm sm:text-[15px] text-slate-700 dark:text-slate-300 leading-relaxed"
                                />
                            ) : (
                                <p className="text-sm text-slate-500 dark:text-slate-400 leading-relaxed">
                                    এই প্রোগ্রামটি EdGenie-র অভিজ্ঞ মেন্টর প্যানেল দ্বারা একদম গোড়া থেকে অ্যাডমিশন লেভেল পর্যন্ত সাজানো হয়েছে। প্রতিটি অধ্যায়ের রেকর্ডেড ও লাইভ ক্লাস, লেকচার শিট এবং প্র্যাকটিস MCQ এক্সাম একসাথে তোমার ড্যাশবোর্ডে সাজানো থাকবে।
                                </p>
                            )}
                        </section>

                        {/* C. Interactive Timeline Curriculum (#curriculum) */}
                        <section
                            id="curriculum"
                            className="scroll-mt-24 bg-white dark:bg-slate-900 rounded-[26px] border border-slate-200/80 dark:border-slate-800 p-6 sm:p-8 shadow-xs space-y-6"
                        >
                            <div className="flex flex-wrap items-center justify-between gap-3 pb-4 border-b border-slate-100 dark:border-slate-800">
                                <div className="flex items-center gap-3">
                                    <span className="w-1.5 h-7 rounded-full bg-gradient-to-b from-[#e81140] to-[#0C0E14] shrink-0" />
                                    <div>
                                        <span className="block text-[10px] font-extrabold uppercase tracking-widest text-[#e81140]">
                                            Course Roadmap
                                        </span>
                                        <h2 className="text-lg sm:text-xl font-black text-slate-900 dark:text-white tracking-tight">
                                            ক্লাস রুটিন ও সিলেবাস
                                        </h2>
                                    </div>
                                </div>

                                <div className="flex items-center gap-2">
                                    <span className="px-3 py-1.5 rounded-xl bg-slate-100 dark:bg-slate-800 text-slate-700 dark:text-slate-200 text-xs font-extrabold">
                                        {totalSections} সেকশন • {totalLessons} লেকচার
                                    </span>
                                    {totalSections > 0 && (
                                        <button
                                            type="button"
                                            onClick={toggleAllSections}
                                            className="px-3 py-1.5 rounded-xl border border-[#e81140]/30 bg-[#fff1f4] dark:bg-[#e81140]/10 text-[#e81140] hover:bg-[#e81140] hover:text-white text-xs font-extrabold transition-colors cursor-pointer"
                                        >
                                            {allSectionsExpanded ? 'সব বন্ধ করুন' : 'সব খুলুন'}
                                        </button>
                                    )}
                                </div>
                            </div>

                            <div className="space-y-3">
                                {course.sections && course.sections.length > 0 ? (
                                    course.sections.map((section, sIndex) => {
                                        const isOpen = Boolean(openSections[section.id]);
                                        const lessonCount = section.lessons?.length || 0;
                                        return (
                                            <div
                                                key={section.id}
                                                className={`rounded-2xl border overflow-hidden transition-all ${
                                                    isOpen
                                                        ? 'border-[#e81140]/35 shadow-sm'
                                                        : 'border-slate-200/80 dark:border-slate-800 hover:border-slate-300 dark:hover:border-slate-700'
                                                }`}
                                            >
                                                <button
                                                    type="button"
                                                    onClick={() => toggleSection(section.id)}
                                                    className={`w-full px-4 sm:px-5 py-4 flex items-center justify-between gap-3 text-left transition-colors cursor-pointer ${
                                                        isOpen
                                                            ? 'bg-gradient-to-r from-[#fff1f4] via-[#fff7f9] to-white dark:from-[#e81140]/15 dark:to-slate-900'
                                                            : 'bg-slate-50/70 dark:bg-slate-800/40 hover:bg-slate-100/70 dark:hover:bg-slate-800/70'
                                                    }`}
                                                >
                                                    <div className="flex items-center gap-3.5 min-w-0">
                                                        <div
                                                            className={`w-9 h-9 rounded-xl flex items-center justify-center font-black text-xs shrink-0 transition-colors ${
                                                                isOpen
                                                                    ? 'bg-[#e81140] text-white shadow-md shadow-[#e81140]/25'
                                                                    : 'bg-[#0C0E14] text-white dark:bg-slate-800'
                                                            }`}
                                                        >
                                                            {String(sIndex + 1).padStart(2, '0')}
                                                        </div>
                                                        <div className="min-w-0">
                                                            <h4 className="text-sm sm:text-base font-extrabold text-slate-900 dark:text-white line-clamp-1">
                                                                {section.title}
                                                            </h4>
                                                            <span className="text-[11px] font-semibold text-slate-500 dark:text-slate-400">
                                                                {lessonCount}টি লেকচার ক্লাস
                                                            </span>
                                                        </div>
                                                    </div>

                                                    <span
                                                        className={`w-8 h-8 rounded-xl flex items-center justify-center shrink-0 transition-colors ${
                                                            isOpen
                                                                ? 'bg-[#e81140]/15 text-[#e81140]'
                                                                : 'bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700 text-slate-400'
                                                        }`}
                                                    >
                                                        {isOpen ? (
                                                            <ChevronUp className="w-4 h-4" />
                                                        ) : (
                                                            <ChevronDown className="w-4 h-4" />
                                                        )}
                                                    </span>
                                                </button>

                                                {isOpen && (
                                                    <div className="bg-white dark:bg-slate-900 px-4 sm:px-5 py-2 divide-y divide-slate-100 dark:divide-slate-800/80">
                                                        {section.lessons && section.lessons.length > 0 ? (
                                                            section.lessons.map((lesson, lIndex) => (
                                                                <div
                                                                    key={lesson.id}
                                                                    className="py-3 flex items-center justify-between gap-3 group/lesson"
                                                                >
                                                                    <div className="flex items-center gap-3 min-w-0">
                                                                        <span
                                                                            className={`w-7 h-7 rounded-lg flex items-center justify-center shrink-0 ${
                                                                                lesson.is_preview || isEnrolled
                                                                                    ? 'bg-[#e81140]/10 text-[#e81140]'
                                                                                    : 'bg-slate-100 dark:bg-slate-800 text-slate-400'
                                                                            }`}
                                                                        >
                                                                            {lesson.is_preview || isEnrolled ? (
                                                                                <PlayCircle className="w-4 h-4" />
                                                                            ) : (
                                                                                <Lock className="w-3.5 h-3.5" />
                                                                            )}
                                                                        </span>
                                                                        <div className="min-w-0">
                                                                            {isEnrolled ? (
                                                                                <Link
                                                                                    to={`/learning/${course.id}/lessons/${lesson.id}`}
                                                                                    className="text-xs sm:text-sm font-semibold text-slate-800 dark:text-slate-200 hover:text-[#e81140] transition-colors line-clamp-1 block"
                                                                                >
                                                                                    <span className="text-slate-400 font-bold mr-1.5">
                                                                                        {lIndex + 1}.
                                                                                    </span>
                                                                                    {lesson.title}
                                                                                </Link>
                                                                            ) : (
                                                                                <span className="text-xs sm:text-sm font-semibold text-slate-700 dark:text-slate-200 line-clamp-1 block">
                                                                                    <span className="text-slate-400 font-bold mr-1.5">
                                                                                        {lIndex + 1}.
                                                                                    </span>
                                                                                    {lesson.title}
                                                                                </span>
                                                                            )}
                                                                        </div>
                                                                    </div>

                                                                    <div className="flex items-center gap-2 shrink-0">
                                                                        {lesson.is_preview && (
                                                                            <span className="text-[10px] font-extrabold uppercase tracking-wider bg-[#e81140]/10 text-[#e81140] px-2 py-0.5 rounded-md">
                                                                                ফ্রি প্রিভিউ
                                                                            </span>
                                                                        )}
                                                                        {Number(lesson.duration_minutes) > 0 && (
                                                                            <span className="inline-flex items-center gap-1 text-[11px] font-semibold text-slate-400">
                                                                                <Clock className="w-3 h-3" />
                                                                                {lesson.duration_minutes}m
                                                                            </span>
                                                                        )}
                                                                    </div>
                                                                </div>
                                                            ))
                                                        ) : (
                                                            <p className="py-3 text-xs text-slate-400">
                                                                এই সেকশনের ক্লাসগুলো শীঘ্রই যুক্ত হবে।
                                                            </p>
                                                        )}
                                                    </div>
                                                )}
                                            </div>
                                        );
                                    })
                                ) : (
                                    <p className="text-sm text-slate-400 text-center py-8">
                                        এই কোর্সের সিলেবাস শীঘ্রই প্রকাশ করা হবে।
                                    </p>
                                )}
                            </div>
                        </section>

                        {/* D. Custom EdGenie Mentor Spotlight (#instructors) */}
                        <section
                            id="instructors"
                            className="scroll-mt-24 bg-white dark:bg-slate-900 rounded-[26px] border border-slate-200/80 dark:border-slate-800 p-6 sm:p-8 shadow-xs space-y-6"
                        >
                            <div className="flex items-center gap-3 pb-4 border-b border-slate-100 dark:border-slate-800">
                                <span className="w-1.5 h-7 rounded-full bg-gradient-to-b from-[#e81140] to-[#0C0E14] shrink-0" />
                                <div>
                                    <span className="block text-[10px] font-extrabold uppercase tracking-widest text-[#e81140]">
                                        EdGenie Faculty
                                    </span>
                                    <h2 className="text-lg sm:text-xl font-black text-slate-900 dark:text-white tracking-tight">
                                        কোর্স মেন্টর ও ইন্সট্রাক্টরবৃন্দ
                                    </h2>
                                </div>
                            </div>

                            <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                {allInstructors.length > 0 ? (
                                    allInstructors.map((teacher: any) => {
                                        const rawPhoto =
                                            teacher.photo_url ||
                                            teacher.teacher_profile?.photo_url ||
                                            teacher.teacherProfile?.photo_url ||
                                            teacher.photo ||
                                            teacher.avatar;
                                        const photoSrc = rawPhoto ? getImageUrl(rawPhoto) : '';
                                        const designation =
                                            teacher.designation ||
                                            teacher.teacher_profile?.designation ||
                                            teacher.teacherProfile?.designation ||
                                            'অনলাইন শিক্ষক ও মেন্টর';
                                        const institution =
                                            teacher.institution ||
                                            teacher.teacher_profile?.institution ||
                                            teacher.teacherProfile?.institution;

                                        return (
                                            <Link
                                                key={teacher.id}
                                                to={`/instructors/${teacher.id}`}
                                                className="group relative overflow-hidden rounded-[20px] border border-slate-200/80 dark:border-slate-800 bg-[#f8f9fb] dark:bg-slate-800/40 hover:bg-white dark:hover:bg-slate-800 hover:border-[#e81140]/50 hover:shadow-lg transition-all p-4 sm:p-5 flex items-center gap-4"
                                            >
                                                {/* Subtle Top Corner Brand Accent */}
                                                <div className="absolute top-0 right-0 w-16 h-16 bg-gradient-to-bl from-[#e81140]/12 to-transparent rounded-bl-3xl pointer-events-none" />

                                                <div className="relative w-16 h-16 sm:w-18 sm:h-18 rounded-2xl overflow-hidden shrink-0 bg-gradient-to-tr from-[#e81140] to-[#0C0E14] p-0.5 shadow-md group-hover:scale-105 transition-transform">
                                                    {photoSrc ? (
                                                        <img
                                                            src={photoSrc}
                                                            alt={teacher.name}
                                                            className="w-full h-full object-cover object-top rounded-[14px] bg-slate-200"
                                                            onError={(e) => {
                                                                (e.currentTarget as HTMLElement).style.display = 'none';
                                                                const fallback = e.currentTarget.parentElement?.querySelector(
                                                                    '.teacher-fallback-avatar'
                                                                ) as HTMLElement;
                                                                if (fallback) fallback.style.display = 'flex';
                                                            }}
                                                        />
                                                    ) : null}
                                                    <div
                                                        className={`teacher-fallback-avatar w-full h-full ${photoSrc ? 'hidden' : 'flex'} items-center justify-center rounded-[14px] bg-[#0C0E14] text-white font-black text-2xl`}
                                                    >
                                                        {teacher.name ? teacher.name.charAt(0).toUpperCase() : 'E'}
                                                    </div>
                                                </div>

                                                <div className="min-w-0 flex-1 relative z-10">
                                                    <h3 className="font-black text-slate-900 dark:text-white text-base group-hover:text-[#e81140] transition-colors line-clamp-1">
                                                        {teacher.name}
                                                    </h3>
                                                    <p className="text-xs text-[#e81140] font-bold mt-0.5 line-clamp-1">
                                                        {designation}
                                                    </p>
                                                    {institution && (
                                                        <p className="text-[11px] text-slate-500 dark:text-slate-400 font-medium mt-1 line-clamp-1">
                                                            {institution}
                                                        </p>
                                                    )}
                                                </div>
                                            </Link>
                                        );
                                    })
                                ) : (
                                    <div className="sm:col-span-2 p-5 rounded-[20px] border border-slate-200/80 dark:border-slate-800 bg-[#f8f9fb] dark:bg-slate-800/40 flex items-center gap-4">
                                        <div className="w-16 h-16 rounded-2xl bg-gradient-to-tr from-[#e81140] to-[#0C0E14] p-0.5 shadow-md shrink-0">
                                            <div className="w-full h-full rounded-[14px] bg-[#0C0E14] text-white flex items-center justify-center font-black text-2xl">
                                                E
                                            </div>
                                        </div>
                                        <div>
                                            <h4 className="font-black text-slate-900 dark:text-white text-base">
                                                EdGenie বিশেষজ্ঞ ফ্যাকাল্টি প্যানেল
                                            </h4>
                                            <p className="text-xs text-slate-500 dark:text-slate-400 font-medium mt-0.5">
                                                ঢাকা মেডিকেল ও শীর্ষ বিশ্ববিদ্যালয়ের অভিজ্ঞ মেন্টরবৃন্দ
                                            </p>
                                        </div>
                                    </div>
                                )}
                            </div>
                        </section>

                        {/* E. Signature EdGenie Ecosystem Banner (#edgenie-edge) */}
                        <section
                            id="edgenie-edge"
                            className="scroll-mt-24 relative overflow-hidden rounded-[26px] bg-gradient-to-br from-[#0C0E14] via-[#190c14] to-[#2d0a17] text-white p-6 sm:p-8 border border-[#e81140]/25 shadow-xl"
                        >
                            <div className="pointer-events-none absolute -top-20 -right-20 w-60 h-60 rounded-full bg-[#e81140]/20 blur-3xl" />

                            <div className="relative z-10 space-y-5">
                                <div className="flex flex-wrap items-center justify-between gap-3">
                                    <div>
                                        <span className="inline-flex items-center gap-1.5 text-[11px] font-extrabold uppercase tracking-wider text-[#ff5d88]">
                                            <Award className="w-3.5 h-3.5" />
                                            <span>The EdGenie Edge</span>
                                        </span>
                                        <h3 className="text-xl sm:text-2xl font-black mt-1 tracking-tight">
                                            কেন শিক্ষার্থীরা EdGenie-কে বেছে নেয়?
                                        </h3>
                                    </div>
                                    <span className="px-3 py-1 rounded-full bg-white/10 border border-white/15 text-[11px] font-bold text-slate-200">
                                        ১১,০০০+ শিক্ষার্থী
                                    </span>
                                </div>

                                <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                                    <div className="rounded-2xl bg-white/[0.06] border border-white/10 p-4 space-y-1.5">
                                        <PlayCircle className="w-5 h-5 text-[#ff5d88]" />
                                        <h4 className="text-sm font-extrabold text-white">স্ট্রাকচার্ড ক্লাস আর্কাইভ</h4>
                                        <p className="text-xs text-slate-300 leading-relaxed">
                                            অধ্যায়ভিত্তিক সাজানো HD লেকচার ও পিডিএফ নোট—যেকোনো সময় রিভিশন।
                                        </p>
                                    </div>
                                    <div className="rounded-2xl bg-white/[0.06] border border-white/10 p-4 space-y-1.5">
                                        <ClipboardList className="w-5 h-5 text-[#ff5d88]" />
                                        <h4 className="text-sm font-extrabold text-white">লাইভ MCQ এক্সাম হাব</h4>
                                        <p className="text-xs text-slate-300 leading-relaxed">
                                            নেগেটিভ মার্কিংসহ তাৎক্ষণিক রেজাল্ট, সঠিক উত্তরের ব্যাখ্যা ও মেরিট লিস্ট।
                                        </p>
                                    </div>
                                    <div className="rounded-2xl bg-white/[0.06] border border-white/10 p-4 space-y-1.5">
                                        <GraduationCap className="w-5 h-5 text-[#ff5d88]" />
                                        <h4 className="text-sm font-extrabold text-white">DMC টপার মেন্টরশিপ</h4>
                                        <p className="text-xs text-slate-300 leading-relaxed">
                                            ভর্তি পরীক্ষার সঠিক স্ট্র্যাটেজি ও নিয়মিত গাইডলাইন সেশন।
                                        </p>
                                    </div>
                                </div>
                            </div>
                        </section>
                    </div>

                    {/* RIGHT 4 COLUMNS: Bespoke EdGenie Digital Admission Pass (Sticky) */}
                    <aside className="order-1 lg:order-2 lg:col-span-4 lg:sticky lg:top-24">
                        <div className="rounded-[28px] bg-white dark:bg-slate-900 border border-slate-200/90 dark:border-slate-800 shadow-[0_24px_60px_-20px_rgba(12,14,20,0.2)] dark:shadow-black/50 overflow-hidden">
                            {/* Pass Dark Header Cap (Signature EdGenie Ticket Top) */}
                            <div className="relative overflow-hidden bg-gradient-to-br from-[#0C0E14] via-[#1b0c14] to-[#320a18] text-white px-6 pt-6 pb-7">
                                <div className="pointer-events-none absolute -top-12 -right-12 w-36 h-36 rounded-full bg-[#e81140]/30 blur-2xl" />

                                <div className="relative z-10 flex items-center justify-between gap-2 mb-4">
                                    <span className="inline-flex items-center gap-1.5 text-[10px] font-extrabold uppercase tracking-[0.16em] text-[#ff98b2]">
                                        <span className="w-2 h-2 rounded-full bg-[#e81140]" />
                                        EdGenie Admission Pass
                                    </span>
                                    {discountPercent > 0 && (
                                        <span className="px-2.5 py-0.5 rounded-full bg-[#e81140] text-white text-[10px] font-black">
                                            {discountPercent}% OFF
                                        </span>
                                    )}
                                </div>

                                {/* Price Display */}
                                <div className="relative z-10 flex items-baseline gap-3">
                                    {course.price === 0 ? (
                                        <span className="text-3xl sm:text-4xl font-black text-white tracking-tight">
                                            ফ্রি কোর্স
                                        </span>
                                    ) : (
                                        <>
                                            <span className="text-3xl sm:text-4xl font-black text-white tracking-tight">
                                                {formatBDT(effectivePrice)}
                                            </span>
                                            {hasDiscount && (
                                                <span className="text-lg font-bold text-slate-400 line-through">
                                                    {formatBDT(course.price)}
                                                </span>
                                            )}
                                        </>
                                    )}
                                </div>
                                <p className="relative z-10 text-xs text-slate-300 mt-1.5 font-medium">
                                    একবার এনরোল করলেই পুরো কোর্সের লাইফটাইম অ্যাক্সেস
                                </p>
                            </div>

                            {/* Subtle Ticket Notch Divider */}
                            <div className="relative flex items-center bg-white dark:bg-slate-900">
                                <div className="w-4 h-4 -ml-2 rounded-full bg-[#f8f9fb] dark:bg-slate-950 border-r border-slate-200 dark:border-slate-800 shrink-0" />
                                <div className="flex-1 border-t-2 border-dashed border-slate-200/80 dark:border-slate-800 mx-1" />
                                <div className="w-4 h-4 -mr-2 rounded-full bg-[#f8f9fb] dark:bg-slate-950 border-l border-slate-200 dark:border-slate-800 shrink-0" />
                            </div>

                            {/* Pass Body */}
                            <div className="p-5 sm:p-6 space-y-5">
                                {/* Quick Telemetry Strip */}
                                <div className="grid grid-cols-2 gap-2.5">
                                    <div className="rounded-2xl bg-[#fff1f4]/80 dark:bg-[#e81140]/10 border border-[#ffc5d3]/70 dark:border-[#e81140]/25 px-3.5 py-3">
                                        <span className="block text-[11px] font-bold text-slate-600 dark:text-slate-300">
                                            ভর্তি হয়েছে
                                        </span>
                                        <span className="text-lg sm:text-xl font-black text-[#e81140] leading-tight">
                                            {totalEnrolled.toLocaleString()} জন
                                        </span>
                                    </div>
                                    <div className="rounded-2xl bg-slate-50 dark:bg-slate-800/70 border border-slate-200/90 dark:border-slate-700 px-3.5 py-3">
                                        <span className="block text-[11px] font-bold text-slate-600 dark:text-slate-300">
                                            মোট লেকচার
                                        </span>
                                        <span className="text-lg sm:text-xl font-black text-slate-900 dark:text-white leading-tight">
                                            {totalLessons} টি
                                        </span>
                                    </div>
                                </div>

                                {/* Enrolled Access Key (if present) */}
                                {isEnrolled && accessKey && (
                                    <div className="rounded-2xl bg-[#0C0E14] text-white p-3.5 flex items-center justify-between gap-2">
                                        <div className="flex items-center gap-2.5 min-w-0">
                                            <div className="w-8 h-8 rounded-lg bg-[#e81140]/20 text-[#ff5d88] flex items-center justify-center shrink-0">
                                                <Key className="w-4 h-4" />
                                            </div>
                                            <div className="min-w-0">
                                                <span className="block text-[10px] uppercase tracking-wider text-slate-400 font-bold">
                                                    Access Key
                                                </span>
                                                <span className="font-mono text-xs font-black text-white truncate block">
                                                    {accessKey}
                                                </span>
                                            </div>
                                        </div>
                                        <button
                                            type="button"
                                            onClick={() => handleCopyAccessKey(accessKey)}
                                            className="p-2 rounded-lg bg-white/10 hover:bg-[#e81140] text-white transition-colors cursor-pointer shrink-0"
                                            title="Copy Access Key"
                                        >
                                            {copiedAccessKey ? (
                                                <Check className="w-4 h-4" />
                                            ) : (
                                                <Copy className="w-4 h-4" />
                                            )}
                                        </button>
                                    </div>
                                )}

                                {/* Coupon & Countdown Ticket (when active) */}
                                {isTimerActive && (
                                    <div className="rounded-2xl border-[1.5px] border-dashed border-[#e81140]/45 bg-[#fff1f4]/45 dark:bg-[#e81140]/10 p-3.5 space-y-3">
                                        <div className="flex items-center justify-between gap-2">
                                            <span className="px-2.5 py-1 rounded-lg bg-white dark:bg-slate-900 border border-[#e81140]/30 font-mono font-black text-xs text-[#e81140] truncate max-w-[130px]">
                                                {promoCoupon}
                                            </span>
                                            <span className="text-xs font-black text-slate-900 dark:text-white whitespace-nowrap">
                                                {discountText}
                                            </span>
                                            <button
                                                type="button"
                                                onClick={handleApplyCoupon}
                                                className="px-3 py-1.5 rounded-lg bg-[#0C0E14] hover:bg-[#e81140] text-white text-[11px] font-black transition-colors cursor-pointer whitespace-nowrap"
                                            >
                                                {copiedCoupon ? 'কপি হয়েছে!' : 'প্রয়োগ করো'}
                                            </button>
                                        </div>

                                        <div className="grid grid-cols-4 gap-1.5 text-center">
                                            {[
                                                { val: timeLeft.days, label: 'দিন' },
                                                { val: timeLeft.hours, label: 'ঘণ্টা' },
                                                { val: timeLeft.minutes, label: 'মিনিট' },
                                                { val: timeLeft.seconds, label: 'সেকেন্ড' },
                                            ].map((unit) => (
                                                <div
                                                    key={unit.label}
                                                    className="rounded-xl bg-[#0C0E14] text-white py-2 px-1"
                                                >
                                                    <span className="block text-sm sm:text-base font-black text-white leading-tight">
                                                        {String(unit.val).padStart(2, '0')}
                                                    </span>
                                                    <span className="text-[10px] font-semibold text-[#ff98b2]">
                                                        {unit.label}
                                                    </span>
                                                </div>
                                            ))}
                                        </div>
                                    </div>
                                )}

                                {/* Primary & Secondary CTAs */}
                                <div className="space-y-2.5">
                                    {isEnrolled ? (
                                        <Link
                                            to={
                                                firstLessonId
                                                    ? `/learning/${course.id}/lessons/${firstLessonId}`
                                                    : '/student/my-courses'
                                            }
                                            className="w-full py-4 rounded-2xl bg-[#0C0E14] hover:bg-[#e81140] text-white font-black text-base sm:text-lg flex items-center justify-center gap-2 shadow-lg shadow-slate-900/20 transition-all"
                                        >
                                            <PlayCircle className="w-5 h-5" />
                                            <span>ক্লাস শুরু করুন</span>
                                        </Link>
                                    ) : course.price === 0 ? (
                                        <button
                                            type="button"
                                            onClick={handleFreeEnroll}
                                            disabled={enrollingFree}
                                            className="w-full py-4 rounded-2xl bg-gradient-to-r from-[#e81140] to-[#c70d36] hover:from-[#c70d36] hover:to-[#a30b2d] text-white font-black text-base sm:text-lg flex items-center justify-center gap-2 shadow-xl shadow-[#e81140]/30 transition-all disabled:opacity-50 cursor-pointer"
                                        >
                                            <Zap className="w-5 h-5" />
                                            <span>{enrollingFree ? 'এনরোল হচ্ছে...' : 'ফ্রিতে ক্লাস শুরু করুন'}</span>
                                        </button>
                                    ) : (
                                        <Link
                                            to={`/checkout/${course.slug}${promoCoupon ? `?coupon=${promoCoupon}` : ''}`}
                                            className="group w-full py-4 rounded-2xl bg-gradient-to-r from-[#e81140] to-[#c70d36] hover:from-[#c70d36] hover:to-[#a30b2d] text-white font-black text-base sm:text-lg flex items-center justify-center gap-2 shadow-xl shadow-[#e81140]/30 hover:shadow-[#e81140]/45 transition-all"
                                        >
                                            <span>কোর্সটি কিনুন</span>
                                            <ArrowRight className="w-5 h-5 group-hover:translate-x-1 transition-transform" />
                                        </Link>
                                    )}

                                    <button
                                        type="button"
                                        onClick={() => setShowHowToBuyModal(true)}
                                        className="w-full py-3 px-4 rounded-2xl border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800/60 hover:bg-[#fff1f4] dark:hover:bg-slate-800 hover:border-[#e81140]/40 text-slate-700 dark:text-slate-200 hover:text-[#e81140] font-bold text-sm flex items-center justify-center gap-2 transition cursor-pointer"
                                    >
                                        <PlayCircle className="w-4 h-4 text-[#e81140]" />
                                        <span>কোর্সটি কীভাবে কিনবেন?</span>
                                    </button>

                                    {/* Custom Action Buttons */}
                                    {course.action_buttons && course.action_buttons.length > 0 && (
                                        <div className="space-y-2 pt-1">
                                            {course.action_buttons.map((btn) => (
                                                <a
                                                    key={btn.id}
                                                    href={btn.url}
                                                    target="_blank"
                                                    rel="noopener noreferrer"
                                                    className="w-full py-3 px-4 rounded-2xl border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-800/60 hover:border-[#e81140]/40 text-slate-700 dark:text-slate-200 hover:text-[#e81140] font-bold text-xs sm:text-sm flex items-center justify-center gap-2 transition"
                                                >
                                                    {btn.type === 'file' ? (
                                                        <FileText className="w-4 h-4 text-[#e81140]" />
                                                    ) : (
                                                        <ExternalLink className="w-4 h-4 text-[#e81140]" />
                                                    )}
                                                    <span>{btn.label}</span>
                                                </a>
                                            ))}
                                        </div>
                                    )}
                                </div>

                                {/* Trust Footer */}
                                <div className="pt-3 border-t border-slate-100 dark:border-slate-800 flex items-center gap-2.5 text-[11px] font-semibold text-slate-500 dark:text-slate-400">
                                    <ShieldCheck className="w-4 h-4 text-[#e81140] shrink-0" />
                                    <span>তাৎক্ষণিক অ্যাক্সেস • বিকাশ, নগদ, রকেট ও কার্ড সাপোর্টেড</span>
                                </div>
                            </div>
                        </div>
                    </aside>
                </div>
            </div>

            {/* ================================================================
             * 4. MOBILE FIXED BOTTOM ENROLL BAR (Mobile Ergonomics)
             * ================================================================ */}
            <div className="lg:hidden fixed bottom-0 inset-x-0 z-40 bg-white/95 dark:bg-[#0C0E14]/95 backdrop-blur-lg border-t border-slate-200 dark:border-slate-800 px-4 py-3 shadow-[0_-8px_30px_rgba(0,0,0,0.08)]">
                <div className="max-w-lg mx-auto flex items-center justify-between gap-4">
                    <div>
                        <span className="block text-[10px] font-bold text-slate-400 uppercase">কোর্স ফি</span>
                        <div className="flex items-baseline gap-2">
                            <span className="text-xl font-black text-[#e81140]">
                                {course.price === 0 ? 'ফ্রি' : formatBDT(effectivePrice)}
                            </span>
                            {hasDiscount && (
                                <span className="text-xs font-bold text-slate-400 line-through">
                                    {formatBDT(course.price)}
                                </span>
                            )}
                        </div>
                    </div>

                    {isEnrolled ? (
                        <Link
                            to={
                                firstLessonId
                                    ? `/learning/${course.id}/lessons/${firstLessonId}`
                                    : '/student/my-courses'
                            }
                            className="px-6 py-3 rounded-xl bg-[#0C0E14] text-white font-black text-sm flex items-center gap-1.5 shadow-md"
                        >
                            <PlayCircle className="w-4 h-4" />
                            <span>ক্লাস শুরু করুন</span>
                        </Link>
                    ) : course.price === 0 ? (
                        <button
                            type="button"
                            onClick={handleFreeEnroll}
                            disabled={enrollingFree}
                            className="px-6 py-3 rounded-xl bg-[#e81140] text-white font-black text-sm flex items-center gap-1.5 shadow-md shadow-[#e81140]/30"
                        >
                            <Zap className="w-4 h-4" />
                            <span>{enrollingFree ? 'অপেক্ষা করুন...' : 'ফ্রি এনরোল'}</span>
                        </button>
                    ) : (
                        <Link
                            to={`/checkout/${course.slug}${promoCoupon ? `?coupon=${promoCoupon}` : ''}`}
                            className="px-6 py-3 rounded-xl bg-[#e81140] text-white font-black text-sm flex items-center gap-1.5 shadow-md shadow-[#e81140]/30"
                        >
                            <span>কোর্সটি কিনুন</span>
                            <ArrowRight className="w-4 h-4" />
                        </Link>
                    )}
                </div>
            </div>

            {/* ================================================================
             * 5. HOW TO BUY MODAL
             * ================================================================ */}
            {showHowToBuyModal && (
                <div className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-[#0C0E14]/75 backdrop-blur-xs animate-in fade-in">
                    <div className="bg-white dark:bg-slate-900 rounded-[26px] max-w-lg w-full overflow-hidden shadow-2xl border border-slate-200/80 dark:border-slate-800 relative">
                        <div className="h-1.5 w-full bg-gradient-to-r from-[#e81140] via-[#ff5d88] to-[#0C0E14]" />
                        <div className="p-6 space-y-4">
                            <button
                                type="button"
                                onClick={() => setShowHowToBuyModal(false)}
                                className="absolute top-5 right-4 p-2 text-slate-400 hover:text-slate-600 dark:hover:text-white hover:bg-slate-100 dark:hover:bg-slate-800 rounded-xl transition cursor-pointer"
                            >
                                <X className="w-5 h-5" />
                            </button>

                            <div className="flex items-center gap-3">
                                <div className="w-10 h-10 rounded-xl bg-[#e81140]/12 flex items-center justify-center text-[#e81140] shrink-0">
                                    <PlayCircle className="w-6 h-6" />
                                </div>
                                <div>
                                    <h3 className="text-lg font-black text-slate-900 dark:text-white">
                                        কোর্সটি কীভাবে কিনবেন?
                                    </h3>
                                    <p className="text-xs text-slate-500 dark:text-slate-400">
                                        সহজ ৪টি ধাপে EdGenie-তে ভর্তি হোন
                                    </p>
                                </div>
                            </div>

                            {course.how_to_buy_url ? (
                                <div className="aspect-video w-full rounded-2xl overflow-hidden bg-[#0C0E14] shadow-inner">
                                    {course.how_to_buy_url.includes('youtube.com') ||
                                    course.how_to_buy_url.includes('youtu.be') ? (
                                        <iframe
                                            src={
                                                course.how_to_buy_url.includes('embed')
                                                    ? course.how_to_buy_url
                                                    : course.how_to_buy_url
                                                          .replace('watch?v=', 'embed/')
                                                          .replace('youtu.be/', 'www.youtube.com/embed/')
                                            }
                                            title="How to buy course"
                                            className="w-full h-full border-0"
                                            allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture"
                                            allowFullScreen
                                        />
                                    ) : (
                                        <video
                                            src={course.how_to_buy_url}
                                            controls
                                            className="w-full h-full object-contain"
                                        />
                                    )}
                                </div>
                            ) : (
                                <div className="space-y-2.5 py-1">
                                    {[
                                        'ডান পাশের EdGenie Admission Pass থেকে "কোর্সটি কিনুন" বাটনে ক্লিক করে চেকআউট পেজে যান।',
                                        promoCoupon
                                            ? `কুপন কোড ${promoCoupon} স্বয়ংক্রিয়ভাবে ডিসকাউন্ট প্রযোজ্য করবে।`
                                            : 'প্রয়োজনীয় তথ্য দিয়ে আপনার অর্ডারটি নিশ্চিত করুন।',
                                        'বিকাশ, নগদ, রকেট অথবা সুর্যপে এর মাধ্যমে নিরাপদে পেমেন্ট সম্পন্ন করুন।',
                                        'পেমেন্ট নিশ্চিত হওয়ার সাথে সাথে আপনার EdGenie স্টুডেন্ট ড্যাশবোর্ডে কোর্সটি চালু হয়ে যাবে।',
                                    ].map((stepText, idx) => (
                                        <div
                                            key={idx}
                                            className="flex items-start gap-3 p-3 rounded-2xl bg-[#fff1f4]/70 dark:bg-[#e81140]/10 border border-[#ffc5d3]/60 dark:border-[#e81140]/20"
                                        >
                                            <span className="w-6 h-6 rounded-lg bg-[#e81140] text-white font-black text-xs flex items-center justify-center shrink-0">
                                                {idx + 1}
                                            </span>
                                            <p className="text-xs text-slate-700 dark:text-slate-200 font-medium leading-relaxed">
                                                {stepText}
                                            </p>
                                        </div>
                                    ))}
                                </div>
                            )}

                            <div className="pt-2">
                                <Link
                                    to={`/checkout/${course.slug}${promoCoupon ? `?coupon=${promoCoupon}` : ''}`}
                                    onClick={() => setShowHowToBuyModal(false)}
                                    className="w-full py-3.5 rounded-2xl bg-gradient-to-r from-[#e81140] to-[#c70d36] hover:from-[#c70d36] hover:to-[#a30b2d] text-white font-black text-sm flex items-center justify-center gap-2 shadow-lg shadow-[#e81140]/25 transition"
                                >
                                    <span>কোর্সটি কিনুন</span>
                                    <ArrowRight className="w-4 h-4" />
                                </Link>
                            </div>
                        </div>
                    </div>
                </div>
            )}
        </div>
    );
};
