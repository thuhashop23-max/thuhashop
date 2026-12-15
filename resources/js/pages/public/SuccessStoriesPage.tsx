import React, { useEffect, useMemo, useRef, useState } from 'react';
import { Link } from 'react-router-dom';
import { Award, ArrowLeft, GraduationCap, Search, UserCheck, X } from 'lucide-react';
import { SUCCESS_STORIES } from '../../data/successStories';

const BATCH_SIZE = 24;

export const SuccessStoriesPage: React.FC = () => {
    const [searchQuery, setSearchQuery] = useState('');
    const [collegeFilter, setCollegeFilter] = useState<'all' | 'dmc'>('all');
    const [visibleCount, setVisibleCount] = useState(BATCH_SIZE);
    const loadMoreRef = useRef<HTMLDivElement | null>(null);

    const dmcCount = useMemo(
        () => SUCCESS_STORIES.filter((s) => s.college.toLowerCase().includes('dhaka medical')).length,
        []
    );

    const filteredStories = useMemo(() => {
        const q = searchQuery.trim().toLowerCase();
        return SUCCESS_STORIES.filter((student) => {
            if (collegeFilter === 'dmc' && !student.college.toLowerCase().includes('dhaka medical')) {
                return false;
            }
            if (!q) {
                return true;
            }
            return (
                student.name.toLowerCase().includes(q) ||
                student.merit.toLowerCase().includes(q) ||
                student.college.toLowerCase().includes(q) ||
                student.session.toLowerCase().includes(q)
            );
        });
    }, [searchQuery, collegeFilter]);

    useEffect(() => {
        setVisibleCount(BATCH_SIZE);
    }, [searchQuery, collegeFilter]);

    const visibleStories = useMemo(
        () => filteredStories.slice(0, visibleCount),
        [filteredStories, visibleCount]
    );
    const hasMore = visibleCount < filteredStories.length;

    useEffect(() => {
        const sentinel = loadMoreRef.current;
        if (!sentinel || !hasMore) {
            return;
        }
        const observer = new IntersectionObserver(
            (entries) => {
                if (entries[0]?.isIntersecting) {
                    setVisibleCount((prev) => Math.min(filteredStories.length, prev + BATCH_SIZE));
                }
            },
            { rootMargin: '150px 0px', threshold: 0.01 }
        );
        observer.observe(sentinel);
        return () => observer.disconnect();
    }, [hasMore, filteredStories.length]);

    return (
        <div className="min-h-screen bg-[#F8FAFC] dark:bg-slate-950 pb-20">
            {/* Hero Header */}
            <section className="bg-gradient-to-br from-[#0C0E14] via-[#1b1019] to-[#2d0a16] text-white border-b border-slate-800">
                <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-12 sm:py-16">
                    <Link
                        to="/"
                        className="inline-flex items-center gap-1.5 text-xs font-bold text-slate-300 hover:text-white transition-colors mb-5"
                    >
                        <ArrowLeft className="w-4 h-4" />
                        <span>হোমে ফিরে যান</span>
                    </Link>

                    <div className="flex flex-col lg:flex-row lg:items-end justify-between gap-6">
                        <div>
                            <span className="inline-flex items-center gap-1.5 px-3.5 py-1 rounded-full bg-[#e81140]/20 text-[#ff4d73] text-xs font-bold mb-3">
                                <Award className="w-3.5 h-3.5" />
                                <span>এক নজরে সকল শিক্ষার্থী</span>
                            </span>
                            <h1 className="text-3xl sm:text-5xl font-extrabold tracking-tight">
                                সাফল্যের সংক্ষিপ্ত চিত্র
                            </h1>
                            <p className="mt-2.5 text-sm sm:text-base text-slate-300 max-w-2xl">
                                মেডিকেল ভর্তি পরীক্ষায় (Session: 2025-26) EdGenie-র {SUCCESS_STORIES.length} জন কৃতি শিক্ষার্থীর গর্বিত অর্জন
                            </p>
                        </div>

                        <div className="flex flex-wrap items-center gap-3">
                            <div className="px-4 py-2.5 rounded-2xl bg-white/10 border border-white/10 backdrop-blur-xs text-center">
                                <div className="text-xl sm:text-2xl font-black text-white">{SUCCESS_STORIES.length}</div>
                                <div className="text-[11px] font-semibold text-slate-300">মোট কৃতি শিক্ষার্থী</div>
                            </div>
                            <div className="px-4 py-2.5 rounded-2xl bg-[#e81140]/20 border border-[#e81140]/30 text-center">
                                <div className="text-xl sm:text-2xl font-black text-[#ff4d73]">{dmcCount}</div>
                                <div className="text-[11px] font-semibold text-slate-200">DMC Toppers</div>
                            </div>
                        </div>
                    </div>
                </div>
            </section>

            {/* Filter & Live Search Bar */}
            <section className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 pt-8 sm:pt-10">
                <div className="flex flex-col md:flex-row md:items-center justify-between gap-4 mb-8">
                    <div className="flex flex-wrap items-center gap-2">
                        <button
                            type="button"
                            onClick={() => setCollegeFilter('all')}
                            className={`px-4 py-2 rounded-xl text-xs sm:text-sm font-bold transition-all cursor-pointer ${
                                collegeFilter === 'all'
                                    ? 'bg-[#e81140] text-white shadow-md shadow-[#e81140]/25'
                                    : 'bg-white dark:bg-slate-900 text-slate-700 dark:text-slate-300 border border-slate-200 dark:border-slate-800 hover:border-[#e81140]'
                            }`}
                        >
                            সকল শিক্ষার্থী ({SUCCESS_STORIES.length})
                        </button>
                        <button
                            type="button"
                            onClick={() => setCollegeFilter('dmc')}
                            className={`px-4 py-2 rounded-xl text-xs sm:text-sm font-bold transition-all cursor-pointer inline-flex items-center gap-1.5 ${
                                collegeFilter === 'dmc'
                                    ? 'bg-[#e81140] text-white shadow-md shadow-[#e81140]/25'
                                    : 'bg-white dark:bg-slate-900 text-slate-700 dark:text-slate-300 border border-slate-200 dark:border-slate-800 hover:border-[#e81140]'
                            }`}
                        >
                            <GraduationCap className="w-4 h-4" />
                            <span>Dhaka Medical College ({dmcCount})</span>
                        </button>
                    </div>

                    <div className="relative w-full md:w-80">
                        <Search className="w-4 h-4 text-slate-400 absolute left-3.5 top-1/2 -translate-y-1/2" />
                        <input
                            type="text"
                            value={searchQuery}
                            onChange={(e) => setSearchQuery(e.target.value)}
                            placeholder="নাম, মেরিট পজিশন বা কলেজ দিয়ে খুঁজুন..."
                            className="w-full pl-10 pr-9 py-2.5 bg-white dark:bg-slate-900 text-slate-900 dark:text-slate-100 rounded-xl border border-slate-200 dark:border-slate-800 focus:outline-hidden focus:ring-2 focus:ring-[#e81140] text-sm"
                        />
                        {searchQuery && (
                            <button
                                type="button"
                                onClick={() => setSearchQuery('')}
                                className="absolute right-3 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-600 cursor-pointer"
                                aria-label="Clear search"
                            >
                                <X className="w-4 h-4" />
                            </button>
                        )}
                    </div>
                </div>

                {/* Cards Grid */}
                {visibleStories.length === 0 ? (
                    <div className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200/80 dark:border-slate-800 p-12 text-center space-y-2">
                        <UserCheck className="w-10 h-10 text-slate-300 dark:text-slate-600 mx-auto" />
                        <p className="text-sm font-bold text-slate-700 dark:text-slate-200">
                            কোনো শিক্ষার্থীর তথ্য পাওয়া যায়নি
                        </p>
                    </div>
                ) : (
                    <>
                        <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 gap-4 sm:gap-6">
                            {visibleStories.map((student) => (
                                <article
                                    key={student.id}
                                    className="group bg-white dark:bg-slate-900 rounded-2xl border border-slate-200/80 dark:border-slate-800 overflow-hidden shadow-sm hover:shadow-xl hover:border-[#e81140]/40 transition-all duration-300 flex flex-col text-center"
                                >
                                    <div className="relative aspect-square overflow-hidden bg-slate-100 dark:bg-slate-800">
                                        <img
                                            src={student.image}
                                            alt={student.name}
                                            loading="lazy"
                                            className="w-full h-full object-cover object-top group-hover:scale-105 transition-transform duration-500"
                                            onError={(e) => {
                                                (e.currentTarget as HTMLElement).style.display = 'none';
                                                const fallback = e.currentTarget.parentElement?.querySelector('.avatar-fallback') as HTMLElement | null;
                                                if (fallback) fallback.style.display = 'flex';
                                            }}
                                        />
                                        <div className="avatar-fallback hidden w-full h-full items-center justify-center bg-slate-200 dark:bg-slate-800 text-slate-400">
                                            <GraduationCap className="w-12 h-12" />
                                        </div>
                                        {student.merit && (
                                            <span className="absolute bottom-2.5 left-1/2 -translate-x-1/2 whitespace-nowrap px-3 py-1 rounded-full bg-[#e81140] text-white text-[11px] font-bold shadow-md">
                                                {student.merit}
                                            </span>
                                        )}
                                    </div>
                                    <div className="p-4 flex-1 flex flex-col justify-center">
                                        <h3 className="text-sm sm:text-base font-extrabold text-slate-900 dark:text-white line-clamp-2">
                                            {student.name}
                                        </h3>
                                        {student.college && (
                                            <p className="text-xs sm:text-sm font-semibold text-[#e81140] mt-0.5">
                                                {student.college}
                                            </p>
                                        )}
                                        {student.session && (
                                            <p className="text-[11px] text-slate-500 dark:text-slate-400 mt-1">
                                                {student.session}
                                            </p>
                                        )}
                                    </div>
                                </article>
                            ))}
                        </div>

                        {hasMore ? (
                            <div ref={loadMoreRef} className="py-8 text-center text-xs font-semibold text-slate-400">
                                আরও শিক্ষার্থী লোড হচ্ছে... ({visibleStories.length} / {filteredStories.length})
                            </div>
                        ) : (
                            <p className="pt-8 text-center text-xs font-semibold text-slate-400 dark:text-slate-500">
                                সর্বমোট {filteredStories.length} জন শিক্ষার্থীর তথ্য দেখানো হয়েছে
                            </p>
                        )}
                    </>
                )}
            </section>
        </div>
    );
};
