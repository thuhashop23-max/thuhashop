import React, { useEffect, useMemo, useState } from 'react';
import { apiClient, getImageUrl } from '../../api/client';
import { Course } from '../../types';
import { BATCH_TABS, BatchTabKey } from '../home/HomeSections';
import { ArrowDown, ArrowUp, Plus, Search, Trash2, Loader2, RotateCcw } from 'lucide-react';

interface HomeProgramsTabsEditorProps {
    tabCourses: Partial<Record<BatchTabKey, number[]>>;
    onChange: (next: Partial<Record<BatchTabKey, number[]>>) => void;
}

export const HomeProgramsTabsEditor: React.FC<HomeProgramsTabsEditorProps> = ({
    tabCourses,
    onChange,
}) => {
    const [activeTab, setActiveTab] = useState<BatchTabKey>('highlight');
    const [allCourses, setAllCourses] = useState<Course[]>([]);
    const [loading, setLoading] = useState(false);
    const [searchQuery, setSearchQuery] = useState('');

    useEffect(() => {
        let cancelled = false;
        setLoading(true);
        apiClient
            .get('/admin/courses?per_page=200&status=published')
            .then((res) => {
                if (cancelled) return;
                const list = Array.isArray(res.data?.data) ? res.data.data : [];
                setAllCourses(list);
            })
            .catch(() => {
                apiClient
                    .get('/courses?per_page=200')
                    .then((res) => {
                        if (cancelled) return;
                        const list = Array.isArray(res.data?.data) ? res.data.data : [];
                        setAllCourses(list);
                    })
                    .catch(() => {});
            })
            .finally(() => {
                if (!cancelled) setLoading(false);
            });
        return () => {
            cancelled = true;
        };
    }, []);

    const courseById = useMemo(() => {
        const map = new Map<number, Course>();
        for (const c of allCourses) {
            map.set(c.id, c);
        }
        return map;
    }, [allCourses]);

    const currentIds: number[] = Array.isArray(tabCourses?.[activeTab]) ? tabCourses[activeTab]! : [];
    const isCustomized = Array.isArray(tabCourses?.[activeTab]);

    const filteredCourses = useMemo(() => {
        const q = searchQuery.trim().toLowerCase();
        return allCourses
            .filter((c) => !currentIds.includes(c.id))
            .filter((c) => !q || c.title.toLowerCase().includes(q) || c.slug.toLowerCase().includes(q))
            .slice(0, 20);
    }, [allCourses, currentIds, searchQuery]);

    const setTabIds = (nextIds: number[]) => {
        onChange({
            ...(tabCourses || {}),
            [activeTab]: nextIds,
        });
    };

    const handleAddCourse = (courseId: number) => {
        if (currentIds.includes(courseId)) return;
        setTabIds([...currentIds, courseId]);
    };

    const handleRemoveCourse = (courseId: number) => {
        setTabIds(currentIds.filter((id) => id !== courseId));
    };

    const handleMoveCourse = (index: number, direction: 'up' | 'down') => {
        const target = direction === 'up' ? index - 1 : index + 1;
        if (target < 0 || target >= currentIds.length) return;
        const next = [...currentIds];
        const tmp = next[index];
        next[index] = next[target];
        next[target] = tmp;
        setTabIds(next);
    };

    const handleResetTab = () => {
        const next = { ...(tabCourses || {}) };
        delete next[activeTab];
        onChange(next);
    };

    return (
        <div className="pt-3 border-t border-slate-700/70 space-y-3 text-xs">
            <div className="flex items-center justify-between gap-2">
                <span className="font-bold text-slate-200">ট্যাব অনুযায়ী কোর্স নির্বাচন ও সাজানো</span>
                {isCustomized && (
                    <button
                        type="button"
                        onClick={handleResetTab}
                        className="inline-flex items-center gap-1 text-[10px] font-bold text-amber-400 hover:text-amber-300 cursor-pointer"
                        title="এই ট্যাবের ডিফল্ট কোর্সে ফিরে যান"
                    >
                        <RotateCcw className="w-3 h-3" />
                        <span>Reset</span>
                    </button>
                )}
            </div>

            {/* Tab Selector */}
            <div className="flex flex-wrap gap-1.5">
                {BATCH_TABS.map((tab) => {
                    const count = Array.isArray(tabCourses?.[tab.key]) ? tabCourses[tab.key]!.length : null;
                    const active = activeTab === tab.key;
                    return (
                        <button
                            key={tab.key}
                            type="button"
                            onClick={() => setActiveTab(tab.key)}
                            className={`px-2.5 py-1 rounded-lg text-[10px] font-bold border transition-colors cursor-pointer ${
                                active
                                    ? 'bg-[#e81140] text-white border-[#e81140]'
                                    : 'bg-slate-900 text-slate-300 border-slate-700 hover:border-slate-500'
                            }`}
                        >
                            {tab.label}{count !== null ? ` (${count})` : ''}
                        </button>
                    );
                })}
            </div>

            {/* Selected Courses List (Reorderable) */}
            <div className="space-y-1.5">
                <div className="flex items-center justify-between text-[10px] text-slate-400 font-semibold">
                    <span>নির্বাচিত কোর্স ({isCustomized ? currentIds.length : 'ডিফল্ট'})</span>
                    {!isCustomized && <span className="text-slate-500">কোর্স যোগ করলে কাস্টম লিস্ট চালু হবে</span>}
                </div>

                {currentIds.length > 0 && (
                    <div className="space-y-1.5 max-h-56 overflow-y-auto pr-0.5">
                        {currentIds.map((courseId, idx) => {
                            const c = courseById.get(courseId);
                            const thumb = c ? getImageUrl(c.thumbnail || (c as any).thumbnail_url) : '';
                            return (
                                <div
                                    key={courseId}
                                    className="flex items-center gap-2 p-2 rounded-lg bg-slate-900 border border-slate-700/80"
                                >
                                    <span className="text-[10px] font-black text-slate-500 w-4 shrink-0 text-center">
                                        {idx + 1}
                                    </span>
                                    {thumb ? (
                                        <img src={thumb} alt={c?.title || ''} className="w-10 h-6 rounded object-cover shrink-0 bg-slate-800" />
                                    ) : (
                                        <div className="w-10 h-6 rounded bg-slate-800 shrink-0" />
                                    )}
                                    <span className="flex-1 min-w-0 truncate text-[11px] font-semibold text-white">
                                        {c?.title || `Course #${courseId}`}
                                    </span>
                                    <div className="flex items-center gap-0.5 shrink-0">
                                        <button
                                            type="button"
                                            disabled={idx === 0}
                                            onClick={() => handleMoveCourse(idx, 'up')}
                                            className="p-1 text-slate-400 hover:text-white disabled:opacity-25 cursor-pointer"
                                            title="উপরে নিন"
                                        >
                                            <ArrowUp className="w-3 h-3" />
                                        </button>
                                        <button
                                            type="button"
                                            disabled={idx === currentIds.length - 1}
                                            onClick={() => handleMoveCourse(idx, 'down')}
                                            className="p-1 text-slate-400 hover:text-white disabled:opacity-25 cursor-pointer"
                                            title="নিচে নিন"
                                        >
                                            <ArrowDown className="w-3 h-3" />
                                        </button>
                                        <button
                                            type="button"
                                            onClick={() => handleRemoveCourse(courseId)}
                                            className="p-1 text-rose-400 hover:text-rose-300 cursor-pointer"
                                            title="বাদ দিন"
                                        >
                                            <Trash2 className="w-3 h-3" />
                                        </button>
                                    </div>
                                </div>
                            );
                        })}
                    </div>
                )}
            </div>

            {/* Add Course Search */}
            <div className="space-y-1.5">
                <div className="relative">
                    <Search className="w-3.5 h-3.5 text-slate-400 absolute left-2.5 top-1/2 -translate-y-1/2" />
                    <input
                        type="text"
                        value={searchQuery}
                        onChange={(e) => setSearchQuery(e.target.value)}
                        placeholder={`${BATCH_TABS.find((t) => t.key === activeTab)?.label || ''} ট্যাবে কোর্স সার্চ করে যোগ করুন...`}
                        className="w-full pl-8 pr-2.5 py-1.5 bg-slate-950 border border-slate-700 rounded-lg text-[11px] text-white placeholder:text-slate-500"
                    />
                </div>

                <div className="max-h-44 overflow-y-auto rounded-lg border border-slate-700/80 bg-slate-950 divide-y divide-slate-800">
                    {loading ? (
                        <div className="flex items-center justify-center gap-1.5 py-3 text-[11px] text-slate-400">
                            <Loader2 className="w-3.5 h-3.5 animate-spin text-sky-500" />
                            <span>কোর্স লোড হচ্ছে...</span>
                        </div>
                    ) : filteredCourses.length > 0 ? (
                        filteredCourses.map((c) => (
                            <button
                                key={c.id}
                                type="button"
                                onClick={() => handleAddCourse(c.id)}
                                className="w-full flex items-center justify-between gap-2 px-2.5 py-2 text-left hover:bg-slate-900 transition-colors cursor-pointer"
                            >
                                <span className="truncate text-[11px] text-slate-200 font-medium">{c.title}</span>
                                <span className="inline-flex items-center gap-0.5 shrink-0 px-2 py-0.5 rounded bg-sky-600/20 text-sky-400 text-[10px] font-bold">
                                    <Plus className="w-3 h-3" /> যোগ
                                </span>
                            </button>
                        ))
                    ) : (
                        <div className="py-3 text-center text-[11px] text-slate-500">
                            কোনো কোর্স পাওয়া যায়নি
                        </div>
                    )}
                </div>
            </div>
        </div>
    );
};
