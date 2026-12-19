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
    ArrowRight,
    Calendar,
    FileText,
    ExternalLink,
    X,
    Copy,
    Check,
    Key,
} from 'lucide-react';

const DEFAULT_FEATURES = [
    'Full HD রেকর্ডেড ও লাইভ লেকচার',
    'অধ্যায়ভিত্তিক লেকচার শিট ও পিডিএফ নোট',
    'অনলাইন MCQ এক্সাম ও লাইভ মেরিট লিস্ট',
    'যেকোনো ডিভাইস থেকে আনলিমিটেড অ্যাক্সেস',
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
    const [openSectionId, setOpenSectionId] = useState<number | null>(null);
    const [openFaqIndex, setOpenFaqIndex] = useState<number | null>(0);
    const [enrollingFree, setEnrollingFree] = useState(false);
    const [copiedCoupon, setCopiedCoupon] = useState(false);
    const [showHowToBuyModal, setShowHowToBuyModal] = useState(false);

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
                }
                setTimeLeft({ days: 0, hours: 0, minutes: 0, seconds: 0 });
                return;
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
                if (data.course?.sections && data.course.sections.length > 0) {
                    setOpenSectionId(data.course.sections[0].id);
                } else {
                    setOpenSectionId(null);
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
        setOpenSectionId((prev) => (prev === id ? null : id));
    };

    const toggleFaq = (idx: number) => {
        setOpenFaqIndex((prev) => (prev === idx ? null : idx));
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
                <div className="bg-[#0C0E14] py-14">
                    <div className="max-w-6xl mx-auto px-4 sm:px-6 lg:px-8 animate-pulse space-y-4">
                        <div className="h-4 bg-white/10 rounded w-32" />
                        <div className="h-10 bg-white/10 rounded-xl w-2/3" />
                        <div className="h-4 bg-white/10 rounded w-1/2" />
                    </div>
                </div>
                <div className="max-w-6xl mx-auto px-4 sm:px-6 lg:px-8 py-10 animate-pulse grid grid-cols-1 lg:grid-cols-12 gap-8">
                    <div className="lg:col-span-8 h-80 bg-slate-200 dark:bg-slate-800 rounded-3xl" />
                    <div className="lg:col-span-4 h-80 bg-slate-200 dark:bg-slate-800 rounded-3xl" />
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
    const courseFaqs = Array.isArray(course.faqs)
        ? course.faqs.filter((f) => f && f.question?.trim() && f.answer?.trim())
        : [];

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
            {/* Clean Minimal EdGenie Hero with Subtle Architectural Grid */}
            <section className="relative overflow-hidden bg-gradient-to-br from-[#0C0E14] via-[#130d12] to-[#1e0a12] text-white pt-8 pb-14 lg:pt-12 lg:pb-24 border-b border-white/10">
                <div
                    className="pointer-events-none absolute inset-0 opacity-[0.07]"
                    style={{
                        backgroundImage:
                            'linear-gradient(to right, #ffffff 1px, transparent 1px), linear-gradient(to bottom, #ffffff 1px, transparent 1px)',
                        backgroundSize: '40px 40px',
                    }}
                />
                <div className="relative z-10 max-w-6xl mx-auto px-4 sm:px-6 lg:px-8">
                    <div className="grid grid-cols-1 lg:grid-cols-12 gap-8 items-center">
                        <div className="lg:col-span-8 space-y-4">
                            {/* Simple Breadcrumb */}
                            <div className="flex items-center gap-1.5 text-xs text-slate-400">
                                <Link to="/" className="hover:text-white transition-colors">
                                    হোম
                                </Link>
                                <ChevronRight className="w-3.5 h-3.5 text-slate-600" />
                                <Link to="/courses" className="hover:text-white transition-colors">
                                    কোর্সসমূহ
                                </Link>
                                <ChevronRight className="w-3.5 h-3.5 text-slate-600" />
                                <span className="text-[#ff5d88] font-semibold">EdGenie Batch</span>
                            </div>

                            {/* Title */}
                            <h1 className="text-2xl sm:text-3xl lg:text-4xl font-black tracking-tight leading-snug text-white">
                                {course.title}
                            </h1>

                            {/* Subtitle */}
                            {course.short_description && (
                                <p className="text-sm sm:text-base text-slate-300 leading-relaxed max-w-2xl">
                                    {course.short_description}
                                </p>
                            )}

                            {/* Single Clean Metadata Line */}
                            <div className="flex flex-wrap items-center gap-x-5 gap-y-2 pt-2 text-xs sm:text-sm text-slate-300 font-medium">
                                <span className="inline-flex items-center gap-1.5">
                                    <BookOpen className="w-4 h-4 text-[#e81140]" />
                                    {totalLessons} টি লেকচার
                                </span>
                                <span className="inline-flex items-center gap-1.5">
                                    <Users className="w-4 h-4 text-[#e81140]" />
                                    {totalEnrolled.toLocaleString()} শিক্ষার্থী
                                </span>
                                {course.class_starts_at && (
                                    <span className="inline-flex items-center gap-1.5">
                                        <Calendar className="w-4 h-4 text-[#e81140]" />
                                        ক্লাস শুরু: {course.class_starts_at}
                                    </span>
                                )}
                            </div>
                        </div>
                        <div className="hidden lg:block lg:col-span-4" />
                    </div>
                </div>
            </section>

            {/* Spacious 2-Column Main Content */}
            <div className="max-w-6xl mx-auto px-4 sm:px-6 lg:px-8">
                <div className="grid grid-cols-1 lg:grid-cols-12 gap-8 lg:gap-10 items-start">
                    {/* LEFT 8 COLS: Clean, Breathable Sections */}
                    <div className="order-2 lg:order-1 lg:col-span-8 space-y-6 pt-8 lg:pt-10">
                        {/* 1. Course Overview */}
                        <section className="bg-white dark:bg-slate-900 rounded-3xl border border-slate-200/80 dark:border-slate-800 p-6 sm:p-8 space-y-4">
                            <h2 className="text-lg sm:text-xl font-extrabold text-slate-900 dark:text-white flex items-center gap-2.5">
                                <span className="w-2 h-2 rounded-full bg-[#e81140]" />
                                <span>কোর্স সম্পর্কে বিস্তারিত</span>
                            </h2>
                            {course.description ? (
                                <MathView
                                    content={course.description}
                                    className="text-sm sm:text-[15px] text-slate-600 dark:text-slate-300 leading-relaxed"
                                />
                            ) : (
                                <p className="text-sm text-slate-500 dark:text-slate-400 leading-relaxed">
                                    এই প্রোগ্রামটি EdGenie-র অভিজ্ঞ মেন্টরদের তত্ত্বাবধানে সম্পূর্ণ সিলেবাস অনুযায়ী সাজানো হয়েছে।
                                </p>
                            )}
                        </section>

                        {/* 2. Mentors */}
                        <section className="bg-white dark:bg-slate-900 rounded-3xl border border-slate-200/80 dark:border-slate-800 p-6 sm:p-8 space-y-5">
                            <h2 className="text-lg sm:text-xl font-extrabold text-slate-900 dark:text-white flex items-center gap-2.5">
                                <span className="w-2 h-2 rounded-full bg-[#e81140]" />
                                <span>মেন্টর সমূহ</span>
                            </h2>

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
                                                className="group p-4 rounded-2xl border border-slate-200/80 dark:border-slate-800 hover:border-[#e81140]/40 bg-[#f8f9fb] dark:bg-slate-800/40 hover:bg-white dark:hover:bg-slate-800 transition-all flex items-center gap-3.5"
                                            >
                                                <div className="w-14 h-14 rounded-2xl overflow-hidden shrink-0 bg-[#0C0E14] text-white flex items-center justify-center font-black text-lg">
                                                    {photoSrc ? (
                                                        <img
                                                            src={photoSrc}
                                                            alt={teacher.name}
                                                            className="w-full h-full object-cover object-top"
                                                            onError={(e) => {
                                                                (e.currentTarget as HTMLElement).style.display = 'none';
                                                            }}
                                                        />
                                                    ) : (
                                                        <span>
                                                            {teacher.name ? teacher.name.charAt(0).toUpperCase() : 'E'}
                                                        </span>
                                                    )}
                                                </div>
                                                <div className="min-w-0">
                                                    <h3 className="font-bold text-slate-900 dark:text-white text-sm sm:text-base group-hover:text-[#e81140] transition-colors truncate">
                                                        {teacher.name}
                                                    </h3>
                                                    <p className="text-xs text-[#e81140] font-semibold truncate">
                                                        {designation}
                                                    </p>
                                                    {institution && (
                                                        <p className="text-[11px] text-slate-500 dark:text-slate-400 truncate mt-0.5">
                                                            {institution}
                                                        </p>
                                                    )}
                                                </div>
                                            </Link>
                                        );
                                    })
                                ) : (
                                    <div className="sm:col-span-2 p-4 rounded-2xl border border-slate-200/80 dark:border-slate-800 bg-[#f8f9fb] dark:bg-slate-800/40 flex items-center gap-3.5">
                                        <div className="w-14 h-14 rounded-2xl bg-[#0C0E14] text-white flex items-center justify-center font-black text-xl shrink-0">
                                            E
                                        </div>
                                        <div>
                                            <h4 className="font-bold text-slate-900 dark:text-white text-sm sm:text-base">
                                                EdGenie ফ্যাকাল্টি প্যানেল
                                            </h4>
                                            <p className="text-xs text-slate-500 dark:text-slate-400 mt-0.5">
                                                অভিজ্ঞ একাডেমিক ও অ্যাডমিশন মেন্টর সমূহ
                                            </p>
                                        </div>
                                    </div>
                                )}
                            </div>
                        </section>

                        {/* 3. FAQ */}
                        {courseFaqs.length > 0 && (
                            <section className="bg-white dark:bg-slate-900 rounded-3xl border border-slate-200/80 dark:border-slate-800 p-6 sm:p-8 space-y-5">
                                <h2 className="text-lg sm:text-xl font-extrabold text-slate-900 dark:text-white flex items-center gap-2.5">
                                    <span className="w-2 h-2 rounded-full bg-[#e81140]" />
                                    <span>FAQ</span>
                                </h2>

                                <div className="space-y-2.5">
                                    {courseFaqs.map((faq, idx) => {
                                        const isOpen = openFaqIndex === idx;
                                        return (
                                            <div
                                                key={idx}
                                                className={`rounded-2xl border overflow-hidden transition-colors ${
                                                    isOpen
                                                        ? 'border-[#e81140]/30'
                                                        : 'border-slate-200/80 dark:border-slate-800'
                                                }`}
                                            >
                                                <button
                                                    type="button"
                                                    onClick={() => toggleFaq(idx)}
                                                    className={`w-full px-4 sm:px-5 py-3.5 flex items-center justify-between gap-3 text-left transition-colors cursor-pointer ${
                                                        isOpen
                                                            ? 'bg-[#fff1f4]/60 dark:bg-[#e81140]/10'
                                                            : 'bg-slate-50/70 dark:bg-slate-800/40 hover:bg-slate-100/70 dark:hover:bg-slate-800/70'
                                                    }`}
                                                >
                                                    <h4 className="text-sm sm:text-base font-bold text-slate-900 dark:text-white">
                                                        {faq.question}
                                                    </h4>
                                                    {isOpen ? (
                                                        <ChevronUp className="w-4 h-4 text-[#e81140] shrink-0" />
                                                    ) : (
                                                        <ChevronDown className="w-4 h-4 text-slate-400 shrink-0" />
                                                    )}
                                                </button>

                                                {isOpen && (
                                                    <div className="bg-white dark:bg-slate-900 px-4 sm:px-5 py-3.5 text-sm text-slate-600 dark:text-slate-300 leading-relaxed whitespace-pre-line">
                                                        {faq.answer}
                                                    </div>
                                                )}
                                            </div>
                                        );
                                    })}
                                </div>
                            </section>
                        )}

                        {/* 4. Course Curriculum */}
                        <section className="bg-white dark:bg-slate-900 rounded-3xl border border-slate-200/80 dark:border-slate-800 p-6 sm:p-8 space-y-5">
                            <div className="flex flex-wrap items-center justify-between gap-3">
                                <div>
                                    <h2 className="text-lg sm:text-xl font-extrabold text-slate-900 dark:text-white flex items-center gap-2.5">
                                        <span className="w-2 h-2 rounded-full bg-[#e81140]" />
                                        <span>সিলেবাস ও ক্লাসসমূহ</span>
                                    </h2>
                                    <p className="text-xs text-slate-500 dark:text-slate-400 mt-1 pl-4">
                                        মোট {totalSections} টি অধ্যায় • {totalLessons} টি লেকচার
                                    </p>
                                </div>
                            </div>

                            <div className="space-y-2.5">
                                {course.sections && course.sections.length > 0 ? (
                                    course.sections.map((section, sIndex) => {
                                        const isOpen = openSectionId === section.id;
                                        return (
                                            <div
                                                key={section.id}
                                                className={`rounded-2xl border overflow-hidden transition-colors ${
                                                    isOpen
                                                        ? 'border-[#e81140]/30'
                                                        : 'border-slate-200/80 dark:border-slate-800'
                                                }`}
                                            >
                                                <button
                                                    type="button"
                                                    onClick={() => toggleSection(section.id)}
                                                    className={`w-full px-4 sm:px-5 py-3.5 flex items-center justify-between gap-3 text-left transition-colors cursor-pointer ${
                                                        isOpen
                                                            ? 'bg-[#fff1f4]/60 dark:bg-[#e81140]/10'
                                                            : 'bg-slate-50/70 dark:bg-slate-800/40 hover:bg-slate-100/70 dark:hover:bg-slate-800/70'
                                                    }`}
                                                >
                                                    <div className="flex items-center gap-3 min-w-0">
                                                        <span className="text-xs font-black text-[#e81140] w-6 shrink-0">
                                                            {String(sIndex + 1).padStart(2, '0')}
                                                        </span>
                                                        <h4 className="text-sm sm:text-base font-bold text-slate-900 dark:text-white truncate">
                                                            {section.title}
                                                        </h4>
                                                    </div>
                                                    <div className="flex items-center gap-2.5 text-xs text-slate-500 dark:text-slate-400 shrink-0">
                                                        <span>{section.lessons?.length || 0} ক্লাস</span>
                                                        {isOpen ? (
                                                            <ChevronUp className="w-4 h-4 text-[#e81140]" />
                                                        ) : (
                                                            <ChevronDown className="w-4 h-4 text-slate-400" />
                                                        )}
                                                    </div>
                                                </button>

                                                {isOpen && (
                                                    <div className="divide-y divide-slate-100 dark:divide-slate-800/80 bg-white dark:bg-slate-900 px-4 sm:px-5">
                                                        {section.lessons && section.lessons.length > 0 ? (
                                                            section.lessons.map((lesson, lIndex) => (
                                                                <div
                                                                    key={lesson.id}
                                                                    className="py-3 flex items-center justify-between gap-3 text-sm"
                                                                >
                                                                    <div className="flex items-center gap-2.5 min-w-0">
                                                                        {lesson.is_preview || isEnrolled ? (
                                                                            <PlayCircle className="w-4 h-4 text-[#e81140] shrink-0" />
                                                                        ) : (
                                                                            <Lock className="w-3.5 h-3.5 text-slate-400 shrink-0" />
                                                                        )}
                                                                        {isEnrolled ? (
                                                                            <Link
                                                                                to={`/learning/${course.id}/lessons/${lesson.id}`}
                                                                                className="text-slate-700 dark:text-slate-200 hover:text-[#e81140] font-medium truncate"
                                                                            >
                                                                                {lIndex + 1}. {lesson.title}
                                                                            </Link>
                                                                        ) : (
                                                                            <span className="text-slate-700 dark:text-slate-200 font-medium truncate">
                                                                                {lIndex + 1}. {lesson.title}
                                                                            </span>
                                                                        )}
                                                                    </div>

                                                                    <div className="flex items-center gap-2 shrink-0">
                                                                        {lesson.is_preview && (
                                                                            <span className="text-[10px] font-bold text-[#e81140] bg-[#e81140]/10 px-2 py-0.5 rounded-md">
                                                                                ফ্রি
                                                                            </span>
                                                                        )}
                                                                        {Number(lesson.duration_minutes) > 0 && (
                                                                            <span className="inline-flex items-center gap-1 text-xs text-slate-400">
                                                                                <Clock className="w-3 h-3" />
                                                                                {lesson.duration_minutes}m
                                                                            </span>
                                                                        )}
                                                                    </div>
                                                                </div>
                                                            ))
                                                        ) : (
                                                            <p className="py-3 text-xs text-slate-400">
                                                                ক্লাসগুলো শীঘ্রই যুক্ত হবে।
                                                            </p>
                                                        )}
                                                    </div>
                                                )}
                                            </div>
                                        );
                                    })
                                ) : (
                                    <p className="text-sm text-slate-400 text-center py-6">
                                        সিলেবাস শীঘ্রই প্রকাশ করা হবে।
                                    </p>
                                )}
                            </div>
                        </section>
                    </div>

                    {/* RIGHT 4 COLS: One Clean, Minimal Sticky EdGenie Card */}
                    <aside className="order-1 lg:order-2 lg:col-span-4 -mt-8 lg:-mt-40 relative z-20 lg:sticky lg:top-24">
                        <div className="bg-white dark:bg-slate-900 rounded-3xl border border-slate-200/90 dark:border-slate-800 shadow-[0_20px_50px_-20px_rgba(12,14,20,0.18)] dark:shadow-black/50 overflow-hidden">
                            {/* Subtle EdGenie Top Accent Line */}
                            <div className="h-1 w-full bg-[#e81140]" />

                            <div className="p-5 sm:p-6 space-y-5">
                                {/* Clean Thumbnail */}
                                <div className="aspect-video rounded-2xl overflow-hidden bg-[#0C0E14]">
                                    {thumbSrc ? (
                                        <img
                                            src={getImageUrl(thumbSrc)}
                                            alt={course.title}
                                            className="w-full h-full object-cover"
                                            onError={(e) => {
                                                (e.currentTarget as HTMLElement).style.display = 'none';
                                                const fallback = e.currentTarget.parentElement?.querySelector(
                                                    '.course-thumb-fallback'
                                                ) as HTMLElement;
                                                if (fallback) fallback.style.display = 'flex';
                                            }}
                                        />
                                    ) : null}
                                    <div
                                        className={`course-thumb-fallback w-full h-full ${thumbSrc ? 'hidden' : 'flex'} items-center justify-center bg-[#0C0E14] text-[#e81140]`}
                                    >
                                        <BookOpen className="w-10 h-10 opacity-70" />
                                    </div>
                                </div>

                                {/* Price Row */}
                                <div className="flex items-center justify-between gap-3">
                                    <div className="flex items-baseline gap-2.5">
                                        {course.price === 0 ? (
                                            <span className="text-3xl font-black text-[#e81140]">ফ্রি</span>
                                        ) : (
                                            <>
                                                <span className="text-3xl font-black text-slate-900 dark:text-white tracking-tight">
                                                    {formatBDT(effectivePrice)}
                                                </span>
                                                {hasDiscount && (
                                                    <span className="text-base font-bold text-slate-400 line-through">
                                                        {formatBDT(course.price)}
                                                    </span>
                                                )}
                                            </>
                                        )}
                                    </div>
                                    {discountPercent > 0 && (
                                        <span className="px-2.5 py-1 rounded-lg bg-[#e81140]/10 text-[#e81140] text-xs font-extrabold">
                                            {discountPercent}% ছাড়
                                        </span>
                                    )}
                                </div>

                                {/* Enrolled Access Key (only if enrolled & key exists) */}
                                {isEnrolled && accessKey && (
                                    <div className="rounded-2xl bg-slate-50 dark:bg-slate-800/70 border border-slate-200/80 dark:border-slate-700 px-3.5 py-2.5 flex items-center justify-between gap-2">
                                        <div className="flex items-center gap-2 min-w-0">
                                            <Key className="w-4 h-4 text-[#e81140] shrink-0" />
                                            <span className="font-mono text-xs font-bold text-slate-800 dark:text-slate-100 truncate">
                                                {accessKey}
                                            </span>
                                        </div>
                                        <button
                                            type="button"
                                            onClick={() => handleCopyAccessKey(accessKey)}
                                            className="text-slate-500 hover:text-[#e81140] p-1 cursor-pointer"
                                            title="Copy Access Key"
                                        >
                                            {copiedAccessKey ? (
                                                <Check className="w-4 h-4 text-[#e81140]" />
                                            ) : (
                                                <Copy className="w-4 h-4" />
                                            )}
                                        </button>
                                    </div>
                                )}

                                {/* Coupon & Countdown (only when enabled) */}
                                {isTimerActive && (
                                    <div className="rounded-2xl border border-dashed border-[#e81140]/40 bg-[#fff1f4]/40 dark:bg-[#e81140]/10 p-3.5 space-y-2.5">
                                        <div className="flex items-center justify-between gap-2">
                                            <span className="font-mono text-xs font-extrabold text-[#e81140] truncate">
                                                {promoCoupon}
                                            </span>
                                            <span className="text-xs font-bold text-slate-700 dark:text-slate-200">
                                                {discountText}
                                            </span>
                                            <button
                                                type="button"
                                                onClick={handleApplyCoupon}
                                                className="px-2.5 py-1 rounded-lg bg-[#0C0E14] hover:bg-[#e81140] text-white text-[11px] font-bold transition-colors cursor-pointer"
                                            >
                                                {copiedCoupon ? 'কপি হয়েছে' : 'প্রয়োগ'}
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
                                                    className="rounded-xl bg-white dark:bg-slate-900 py-1.5 border border-slate-200/70 dark:border-slate-800"
                                                >
                                                    <span className="block text-sm font-black text-slate-900 dark:text-white leading-tight">
                                                        {String(unit.val).padStart(2, '0')}
                                                    </span>
                                                    <span className="text-[10px] font-medium text-slate-500">
                                                        {unit.label}
                                                    </span>
                                                </div>
                                            ))}
                                        </div>
                                    </div>
                                )}

                                {/* Primary Action Button */}
                                <div className="space-y-2.5">
                                    {isEnrolled ? (
                                        <Link
                                            to={
                                                firstLessonId
                                                    ? `/learning/${course.id}/lessons/${firstLessonId}`
                                                    : '/student/my-courses'
                                            }
                                            className="w-full py-3.5 rounded-2xl bg-[#0C0E14] hover:bg-[#e81140] text-white font-bold text-base flex items-center justify-center gap-2 transition-colors"
                                        >
                                            <PlayCircle className="w-5 h-5" />
                                            <span>ক্লাস শুরু করুন</span>
                                        </Link>
                                    ) : course.price === 0 ? (
                                        <button
                                            type="button"
                                            onClick={handleFreeEnroll}
                                            disabled={enrollingFree}
                                            className="w-full py-3.5 rounded-2xl bg-[#e81140] hover:bg-[#c70d36] text-white font-bold text-base flex items-center justify-center gap-2 shadow-lg shadow-[#e81140]/20 transition-all disabled:opacity-50 cursor-pointer"
                                        >
                                            <Zap className="w-4 h-4" />
                                            <span>{enrollingFree ? 'এনরোল হচ্ছে...' : 'ফ্রিতে ক্লাস শুরু করুন'}</span>
                                        </button>
                                    ) : (
                                        <Link
                                            to={`/checkout/${course.slug}${promoCoupon ? `?coupon=${promoCoupon}` : ''}`}
                                            className="group w-full py-3.5 rounded-2xl bg-[#e81140] hover:bg-[#c70d36] text-white font-bold text-base flex items-center justify-center gap-2 shadow-lg shadow-[#e81140]/20 transition-all"
                                        >
                                            <span>কোর্সটি কিনুন</span>
                                            <ArrowRight className="w-4 h-4 group-hover:translate-x-0.5 transition-transform" />
                                        </Link>
                                    )}

                                    <button
                                        type="button"
                                        onClick={() => setShowHowToBuyModal(true)}
                                        className="w-full py-2.5 px-4 rounded-2xl border border-slate-200 dark:border-slate-800 hover:border-[#e81140]/40 text-slate-600 dark:text-slate-300 hover:text-[#e81140] font-semibold text-sm flex items-center justify-center gap-2 transition-colors cursor-pointer"
                                    >
                                        <PlayCircle className="w-4 h-4" />
                                        <span>কীভাবে ভর্তি হবেন?</span>
                                    </button>

                                    {course.action_buttons && course.action_buttons.length > 0 && (
                                        <div className="space-y-2 pt-1">
                                            {course.action_buttons.map((btn) => (
                                                <a
                                                    key={btn.id}
                                                    href={btn.url}
                                                    target="_blank"
                                                    rel="noopener noreferrer"
                                                    className="w-full py-2.5 px-4 rounded-2xl border border-slate-200 dark:border-slate-800 hover:border-[#e81140]/40 text-slate-700 dark:text-slate-200 hover:text-[#e81140] font-semibold text-xs sm:text-sm flex items-center justify-center gap-2 transition-colors"
                                                >
                                                    {btn.type === 'file' ? (
                                                        <FileText className="w-4 h-4" />
                                                    ) : (
                                                        <ExternalLink className="w-4 h-4" />
                                                    )}
                                                    <span>{btn.label}</span>
                                                </a>
                                            ))}
                                        </div>
                                    )}
                                </div>

                                {/* Simple Feature List */}
                                <div className="pt-4 border-t border-slate-100 dark:border-slate-800 space-y-2.5">
                                    <p className="text-xs font-bold text-slate-900 dark:text-white">
                                        এই কোর্সে যা থাকছে
                                    </p>
                                    {courseFeatures.map((feat, idx) => (
                                        <div key={idx} className="flex items-start gap-2.5 text-xs text-slate-600 dark:text-slate-300">
                                            <CheckCircle2 className="w-4 h-4 text-[#e81140] shrink-0 mt-0.5" />
                                            <span className="leading-snug">{feat}</span>
                                        </div>
                                    ))}
                                </div>
                            </div>
                        </div>
                    </aside>
                </div>
            </div>

            {/* Minimal Mobile Sticky Bottom Enroll Bar */}
            <div className="lg:hidden fixed bottom-0 inset-x-0 z-40 bg-white/95 dark:bg-[#0C0E14]/95 backdrop-blur-md border-t border-slate-200 dark:border-slate-800 px-4 py-3">
                <div className="max-w-lg mx-auto flex items-center justify-between gap-4">
                    <div className="flex items-baseline gap-2">
                        <span className="text-xl font-black text-slate-900 dark:text-white">
                            {course.price === 0 ? 'ফ্রি' : formatBDT(effectivePrice)}
                        </span>
                        {hasDiscount && (
                            <span className="text-xs font-bold text-slate-400 line-through">
                                {formatBDT(course.price)}
                            </span>
                        )}
                    </div>

                    {isEnrolled ? (
                        <Link
                            to={
                                firstLessonId
                                    ? `/learning/${course.id}/lessons/${firstLessonId}`
                                    : '/student/my-courses'
                            }
                            className="px-5 py-2.5 rounded-xl bg-[#0C0E14] text-white font-bold text-sm"
                        >
                            ক্লাস শুরু করুন
                        </Link>
                    ) : course.price === 0 ? (
                        <button
                            type="button"
                            onClick={handleFreeEnroll}
                            disabled={enrollingFree}
                            className="px-5 py-2.5 rounded-xl bg-[#e81140] text-white font-bold text-sm"
                        >
                            {enrollingFree ? 'অপেক্ষা করুন...' : 'ফ্রি এনরোল'}
                        </button>
                    ) : (
                        <Link
                            to={`/checkout/${course.slug}${promoCoupon ? `?coupon=${promoCoupon}` : ''}`}
                            className="px-5 py-2.5 rounded-xl bg-[#e81140] text-white font-bold text-sm flex items-center gap-1.5"
                        >
                            <span>কোর্সটি কিনুন</span>
                            <ArrowRight className="w-4 h-4" />
                        </Link>
                    )}
                </div>
            </div>

            {/* Clean How to Buy Modal */}
            {showHowToBuyModal && (
                <div className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-[#0C0E14]/70 backdrop-blur-xs">
                    <div className="bg-white dark:bg-slate-900 rounded-3xl max-w-lg w-full overflow-hidden shadow-2xl border border-slate-200/80 dark:border-slate-800 p-6 space-y-4 relative">
                        <button
                            type="button"
                            onClick={() => setShowHowToBuyModal(false)}
                            className="absolute top-4 right-4 p-2 text-slate-400 hover:text-slate-700 dark:hover:text-white rounded-xl transition cursor-pointer"
                        >
                            <X className="w-5 h-5" />
                        </button>

                        <div>
                            <h3 className="text-lg font-extrabold text-slate-900 dark:text-white">
                                কীভাবে ভর্তি হবেন?
                            </h3>
                            <p className="text-xs text-slate-500 dark:text-slate-400 mt-0.5">
                                সহজ ৪টি ধাপে EdGenie-তে এনরোল করুন
                            </p>
                        </div>

                        {course.how_to_buy_url ? (
                            <div className="aspect-video w-full rounded-2xl overflow-hidden bg-[#0C0E14]">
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
                            <div className="space-y-2.5">
                                {[
                                    '"কোর্সটি কিনুন" বাটনে ক্লিক করে চেকআউট পেজে যান।',
                                    promoCoupon
                                        ? `কুপন কোড ${promoCoupon} স্বয়ংক্রিয়ভাবে ডিসকাউন্ট দেবে।`
                                        : 'আপনার তথ্য দিয়ে অর্ডারটি নিশ্চিত করুন।',
                                    'বিকাশ, নগদ, রকেট বা কার্ডের মাধ্যমে পেমেন্ট সম্পন্ন করুন।',
                                    'পেমেন্ট শেষ হলেই ড্যাশবোর্ডে কোর্সটি চালু হয়ে যাবে।',
                                ].map((step, idx) => (
                                    <div
                                        key={idx}
                                        className="flex items-start gap-3 p-3 rounded-2xl bg-slate-50 dark:bg-slate-800/50 text-xs text-slate-700 dark:text-slate-200 font-medium"
                                    >
                                        <span className="w-5 h-5 rounded-md bg-[#e81140] text-white font-bold text-[11px] flex items-center justify-center shrink-0">
                                            {idx + 1}
                                        </span>
                                        <span>{step}</span>
                                    </div>
                                ))}
                            </div>
                        )}

                        <Link
                            to={`/checkout/${course.slug}${promoCoupon ? `?coupon=${promoCoupon}` : ''}`}
                            onClick={() => setShowHowToBuyModal(false)}
                            className="w-full py-3 rounded-2xl bg-[#e81140] hover:bg-[#c70d36] text-white font-bold text-sm flex items-center justify-center gap-2 transition"
                        >
                            <span>কোর্সটি কিনুন</span>
                            <ArrowRight className="w-4 h-4" />
                        </Link>
                    </div>
                </div>
            )}
        </div>
    );
};
