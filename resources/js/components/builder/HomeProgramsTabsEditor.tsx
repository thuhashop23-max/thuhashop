import React, { useEffect, useMemo, useState } from 'react';
import { apiClient, getImageUrl } from '../../api/client';
import { Course } from '../../types';
import { BATCH_TABS } from '../home/HomeSections';
import { ArrowDown, ArrowUp, Plus, Search, Trash2, Loader2, RotateCcw, Edit2, Check } from 'lucide-react';

export interface HomeTabDef {
    key: string;
    label: string;
}

interface HomeProgramsTabsEditorProps {
    tabs?: HomeTabDef[];
    tabCourses: Record<string, number[]>;
    onChangeAll: (patch: { tabs: HomeTabDef[]; tabCourses: Record<string, number[]> }) => void;
}

function slugifyTabKey(label: string, existingKeys: Set<string>): string {
    const base = label
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, '')
        .slice(0, 24) || 'tab';
    let key = base;
    let i = 2;
    while (existingKeys.has(key)) {
        key = `${base}${i++}`;
    }
    return key;
}

export const HomeProgramsTabsEditor: React.FC<HomeProgramsTabsEditorProps> = ({
    tabs,
    tabCourses,
    onChangeAll,
}) => {
    const resolvedTabs: HomeTabDef[] = useMemo(
        () => (Array.isArray(tabs) && tabs.length > 0 ? tabs : [...BATCH_TABS]),
        [tabs]
    );

    const [activeTab, setActiveTab] = useState<string>(resolvedTabs[0]?.key || 'highlight');
    const [allCourses, setAllCourses] = useState<Course[]>([]);
    const [loading, setLoading] = useState(false);
    const [loadError, setLoadError] = useState('');
    const [searchQuery, setSearchQuery] = useState('');
    const [newTabLabel, setNewTabLabel] = useState('');
    const [renamingKey, setRenamingKey] = useState<string | null>(null);
    const [renameValue, setRenameValue] = useState('');

    // Keep activeTab valid if tabs list changes
    useEffect(() => {
        if (resolvedTabs.length > 0 && !resolvedTabs.some((t) => t.key === activeTab)) {
            setActiveTab(resolvedTabs[0].key);
        }
    }, [resolvedTabs, activeTab]);

    useEffect(() => {
        let cancelled = false;
        setLoading(true);
        setLoadError('');

        const fetchCourses = async () => {
            try {
                const res = await apiClient.get('/courses?per_page=200');
                const pubList: Course[] = Array.isArray(res.data?.data) ? res.data.data : [];
                if (!cancelled && pubList.length > 0) {
                    setAllCourses(pubList);
                    return;
                }
            } catch {
                // fallback below
            }

            try {
                const res = await apiClient.get('/admin/courses?per_page=200');
                const adminList: Course[] = Array.isArray(res.data?.data) ? res.data.data : [];
                if (!cancelled) {
                    setAllCourses(adminList);
                }
            } catch {
                if (!cancelled) {
                    setLoadError('কোর্স লিস্ট লোড করা যায়নি।');
                }
            }
        };

        fetchCourses().finally(() => {
            if (!cancelled) setLoading(false);
        });

        return () => {
            cancelled = true;
        };
    }, []);

    const courseById = useMemo(() => {
        const map = new Map<number, Course>();
        for (const c of allCourses) {
            map.set(Number(c.id), c);
        }
        return map;
    }, [allCourses]);

    const currentIds: number[] = Array.isArray(tabCourses?.[activeTab])
        ? tabCourses[activeTab].map((id) => Number(id))
        : [];
    const isCustomized = Array.isArray(tabCourses?.[activeTab]);

    const filteredCourses = useMemo(() => {
        const q = searchQuery.trim().toLowerCase();
        return allCourses
            .filter((c) => !currentIds.includes(Number(c.id)))
            .filter((c) => !q || c.title.toLowerCase().includes(q) || c.slug.toLowerCase().includes(q))
            .slice(0, 30);
    }, [allCourses, currentIds, searchQuery]);

    const emit = (nextTabs: HomeTabDef[], nextTabCourses: Record<string, number[]>) => {
        onChangeAll({ tabs: nextTabs, tabCourses: nextTabCourses });
    };

    const setTabIds = (nextIds: number[]) => {
        emit(resolvedTabs, {
            ...(tabCourses || {}),
            [activeTab]: nextIds,
        });
    };

    const handleAddTab = () => {
        const label = newTabLabel.trim();
        if (!label) return;
        const existingKeys = new Set(resolvedTabs.map((t) => t.key));
        const key = slugifyTabKey(label, existingKeys);
        const nextTabs = [...resolvedTabs, { key, label }];
        const nextTabCourses = { ...(tabCourses || {}), [key]: [] };
        setNewTabLabel('');
        setActiveTab(key);
        emit(nextTabs, nextTabCourses);
    };

    const handleRemoveTab = (key: string) => {
        if (resolvedTabs.length <= 1) {
            alert('অন্তত একটি ট্যাব থাকতে হবে।');
            return;
        }
        const tabObj = resolvedTabs.find((t) => t.key === key);
        if (!window.confirm(`"${tabObj?.label || key}" ট্যাবটি মুছে ফেলতে চান?`)) return;
        const nextTabs = resolvedTabs.filter((t) => t.key !== key);
        const nextTabCourses = { ...(tabCourses || {}) };
        delete nextTabCourses[key];
        if (activeTab === key) {
            setActiveTab(nextTabs[0]?.key || 'highlight');
        }
        emit(nextTabs, nextTabCourses);
    };

    const handleMoveTab = (index: number, direction: 'up' | 'down') => {
        const target = direction === 'up' ? index - 1 : index + 1;
        if (target < 0 || target >= resolvedTabs.length) return;
        const nextTabs = [...resolvedTabs];
        const tmp = nextTabs[index];
        nextTabs[index] = nextTabs[target];
        nextTabs[target] = tmp;
        emit(nextTabs, { ...(tabCourses || {}) });
    };

    const handleCommitRename = () => {
        if (!renamingKey) return;
        const label = renameValue.trim();
        if (label) {
            const nextTabs = resolvedTabs.map((t) => (t.key === renamingKey ? { ...t, label } : t));
            emit(nextTabs, { ...(tabCourses || {}) });
        }
        setRenamingKey(null);
        setRenameValue('');
    };

    const handleAddCourse = (courseId: number) => {
        const cid = Number(courseId);
        if (currentIds.includes(cid)) return;
        setTabIds([...currentIds, cid]);
    };

    const handleRemoveCourse = (courseId: number) => {
        const cid = Number(courseId);
        setTabIds(currentIds.filter((id) => id !== cid));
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

    const handleResetTabCourses = () => {
        const next = { ...(tabCourses || {}) };
        delete next[activeTab];
        emit(resolvedTabs, next);
    };

    const activeTabObj = resolvedTabs.find((t) => t.key === activeTab);

    return (
        <div className="pt-3 border-t border-slate-700/70 space-y-4 text-xs">
            {/* Section 1: Manage Tabs (Add, Rename, Reorder, Delete) */}
            <div className="space-y-2">
                <div className="flex items-center justify-between">
                    <span className="font-bold text-slate-200">ট্যাব ম্যানেজমেন্ট ({resolvedTabs.length})</span>
                </div>

                <div className="space-y-1.5">
                    {resolvedTabs.map((tab, idx) => {
                        const isActive = activeTab === tab.key;
                        const isRenaming = renamingKey === tab.key;
                        const customCount = Array.isArray(tabCourses?.[tab.key])
                            ? tabCourses[tab.key].length
                            : null;

                        return (
                            <div
                                key={tab.key}
                                className={`flex items-center gap-1.5 px-2 py-1.5 rounded-lg border transition-colors ${
                                    isActive
                                        ? 'bg-[#e81140]/15 border-[#e81140]/60 text-white'
                                        : 'bg-slate-900 border-slate-700/80 text-slate-300'
                                }`}
                            >
                                {isRenaming ? (
                                    <div className="flex items-center gap-1 flex-1 min-w-0">
                                        <input
                                            type="text"
                                            value={renameValue}
                                            autoFocus
                                            onChange={(e) => setRenameValue(e.target.value)}
                                            onKeyDown={(e) => {
                                                if (e.key === 'Enter') {
                                                    e.preventDefault();
                                                    handleCommitRename();
                                                }
                                            }}
                                            className="flex-1 min-w-0 px-2 py-0.5 bg-slate-950 border border-sky-500 rounded text-[11px] text-white"
                                        />
                                        <button
                                            type="button"
                                            onClick={handleCommitRename}
                                            className="p-1 text-emerald-400 hover:text-emerald-300 cursor-pointer"
                                            title="Save name"
                                        >
                                            <Check className="w-3.5 h-3.5" />
                                        </button>
                                    </div>
                                ) : (
                                    <button
                                        type="button"
                                        onClick={() => setActiveTab(tab.key)}
                                        className="flex-1 min-w-0 text-left truncate font-bold text-[11px] cursor-pointer"
                                    >
                                        {tab.label}
                                        {customCount !== null && (
                                            <span className="ml-1.5 text-[10px] font-semibold text-sky-400">
                                                ({customCount})
                                            </span>
                                        )}
                                    </button>
                                )}

                                <div className="flex items-center gap-0.5 shrink-0">
                                    <button
                                        type="button"
                                        disabled={idx === 0}
                                        onClick={() => handleMoveTab(idx, 'up')}
                                        className="p-1 text-slate-400 hover:text-white disabled:opacity-25 cursor-pointer"
                                        title="উপরে নিন"
                                    >
                                        <ArrowUp className="w-3 h-3" />
                                    </button>
                                    <button
                                        type="button"
                                        disabled={idx === resolvedTabs.length - 1}
                                        onClick={() => handleMoveTab(idx, 'down')}
                                        className="p-1 text-slate-400 hover:text-white disabled:opacity-25 cursor-pointer"
                                        title="নিচে নিন"
                                    >
                                        <ArrowDown className="w-3 h-3" />
                                    </button>
                                    <button
                                        type="button"
                                        onClick={() => {
                                            setRenamingKey(tab.key);
                                            setRenameValue(tab.label);
                                        }}
                                        className="p-1 text-slate-400 hover:text-sky-400 cursor-pointer"
                                        title="নাম বদলান"
                                    >
                                        <Edit2 className="w-3 h-3" />
                                    </button>
                                    <button
                                        type="button"
                                        onClick={() => handleRemoveTab(tab.key)}
                                        className="p-1 text-rose-400 hover:text-rose-300 cursor-pointer"
                                        title="ট্যাব মুছুন"
                                    >
                                        <Trash2 className="w-3 h-3" />
                                    </button>
                                </div>
                            </div>
                        );
                    })}
                </div>

                {/* Add New Tab */}
                <div className="flex items-center gap-1.5">
                    <input
                        type="text"
                        value={newTabLabel}
                        onChange={(e) => setNewTabLabel(e.target.value)}
                        onKeyDown={(e) => {
                            if (e.key === 'Enter') {
                                e.preventDefault();
                                handleAddTab();
                            }
                        }}
                        placeholder="নতুন ট্যাবের নাম (যেমন: HSC'29)"
                        className="flex-1 min-w-0 px-2.5 py-1.5 bg-slate-950 border border-slate-700 rounded-lg text-[11px] text-white placeholder:text-slate-500"
                    />
                    <button
                        type="button"
                        onClick={handleAddTab}
                        disabled={!newTabLabel.trim()}
                        className="px-2.5 py-1.5 rounded-lg bg-emerald-600 hover:bg-emerald-500 disabled:opacity-40 text-white text-[11px] font-bold flex items-center gap-1 cursor-pointer shrink-0"
                    >
                        <Plus className="w-3.5 h-3.5" />
                        <span>Add</span>
                    </button>
                </div>
            </div>

            {/* Section 2: Courses inside Selected Tab */}
            <div className="pt-3 border-t border-slate-700/70 space-y-2.5">
                <div className="flex items-center justify-between gap-2">
                    <span className="font-bold text-slate-200 truncate">
                        "{activeTabObj?.label || activeTab}" ট্যাবের কোর্সসমূহ
                    </span>
                    {isCustomized && (
                        <button
                            type="button"
                            onClick={handleResetTabCourses}
                            className="inline-flex items-center gap-1 text-[10px] font-bold text-amber-400 hover:text-amber-300 cursor-pointer shrink-0"
                            title="এই ট্যাবের ডিফল্ট কোর্সে ফিরে যান"
                        >
                            <RotateCcw className="w-3 h-3" />
                            <span>Reset</span>
                        </button>
                    )}
                </div>

                {/* Selected Courses List */}
                <div className="space-y-1.5">
                    <div className="flex items-center justify-between text-[10px] text-slate-400 font-semibold">
                        <span>নির্বাচিত ({isCustomized ? currentIds.length : 'ডিফল্ট'})</span>
                        {!isCustomized && <span className="text-slate-500">নিচে ক্লিক করে কোর্স যোগ করুন</span>}
                    </div>

                    {currentIds.length > 0 ? (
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
                    ) : isCustomized ? (
                        <div className="p-2.5 rounded-lg border border-dashed border-slate-700 text-center text-[11px] text-slate-500">
                            এই ট্যাবে এখনো কোনো কোর্স যোগ করা হয়নি।
                        </div>
                    ) : null}
                </div>

                {/* Add Course Search */}
                <div className="space-y-1.5">
                    <div className="relative">
                        <Search className="w-3.5 h-3.5 text-slate-400 absolute left-2.5 top-1/2 -translate-y-1/2" />
                        <input
                            type="text"
                            value={searchQuery}
                            onChange={(e) => setSearchQuery(e.target.value)}
                            placeholder="কোর্স সার্চ করে যোগ করুন..."
                            className="w-full pl-8 pr-2.5 py-1.5 bg-slate-950 border border-slate-700 rounded-lg text-[11px] text-white placeholder:text-slate-500"
                        />
                    </div>

                    <div className="max-h-52 overflow-y-auto rounded-lg border border-slate-700/80 bg-slate-950 divide-y divide-slate-800">
                        {loading ? (
                            <div className="flex items-center justify-center gap-1.5 py-3 text-[11px] text-slate-400">
                                <Loader2 className="w-3.5 h-3.5 animate-spin text-sky-500" />
                                <span>কোর্স লোড হচ্ছে...</span>
                            </div>
                        ) : loadError ? (
                            <div className="py-3 text-center text-[11px] text-rose-400">{loadError}</div>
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
        </div>
    );
};
