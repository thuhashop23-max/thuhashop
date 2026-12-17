import React, { useCallback, useEffect, useRef, useState } from 'react';
import { Link } from 'react-router-dom';
import { apiClient, formatBDT } from '../../api/client';
import { Course } from '../../types';
import { 
    Plus, 
    Search, 
    Edit, 
    Layers, 
    Trash2, 
    BookOpen, 
    RotateCcw,
    Loader2
} from 'lucide-react';

const PER_PAGE = 25;

export const AdminCoursesPage: React.FC = () => {
    const [courses, setCourses] = useState<Course[]>([]);
    const [loading, setLoading] = useState(true);
    const [loadingMore, setLoadingMore] = useState(false);
    const [searchInput, setSearchInput] = useState('');
    const [search, setSearch] = useState('');
    const [currentPage, setCurrentPage] = useState(1);
    const [lastPage, setLastPage] = useState(1);
    const [totalCourses, setTotalCourses] = useState(0);
    const [updatingStatusId, setUpdatingStatusId] = useState<number | null>(null);
    const [statusFilter, setStatusFilter] = useState(() => {
        const p = new URLSearchParams(window.location.search);
        return p.get('status') || '';
    });

    const loadMoreRef = useRef<HTMLDivElement | null>(null);
    const loadingMoreRef = useRef(false);
    const requestSeqRef = useRef(0);

    // Debounce live search input
    useEffect(() => {
        const timer = window.setTimeout(() => {
            setSearch(searchInput.trim());
        }, 220);
        return () => window.clearTimeout(timer);
    }, [searchInput]);

    const fetchCoursesPage = useCallback(async (pageNum: number, append: boolean) => {
        const seq = ++requestSeqRef.current;
        if (append) {
            loadingMoreRef.current = true;
            setLoadingMore(true);
        } else {
            loadingMoreRef.current = false;
            setLoading(true);
        }

        try {
            const params = new URLSearchParams();
            params.append('per_page', String(PER_PAGE));
            params.append('page', String(pageNum));
            if (search) params.append('search', search);
            if (statusFilter) params.append('status', statusFilter);

            const { data } = await apiClient.get(`/admin/courses?${params.toString()}`);
            if (seq !== requestSeqRef.current) {
                return;
            }

            const incoming: Course[] = data.data || [];
            setCourses((prev) => {
                if (!append) {
                    return incoming;
                }
                const seen = new Set(prev.map((c) => c.id));
                const next = [...prev];
                for (const item of incoming) {
                    if (!seen.has(item.id)) {
                        seen.add(item.id);
                        next.push(item);
                    }
                }
                return next;
            });
            setCurrentPage(data.current_page || pageNum);
            setLastPage(data.last_page || 1);
            setTotalCourses(data.total ?? incoming.length);
        } catch {
            // handle error
        } finally {
            if (seq === requestSeqRef.current) {
                setLoading(false);
                setLoadingMore(false);
                loadingMoreRef.current = false;
            }
        }
    }, [search, statusFilter]);

    useEffect(() => {
        setCourses([]);
        setCurrentPage(1);
        setLastPage(1);
        fetchCoursesPage(1, false);
    }, [fetchCoursesPage]);

    const hasMore = currentPage < lastPage;
    useEffect(() => {
        const sentinel = loadMoreRef.current;
        if (!sentinel || loading || !hasMore) {
            return;
        }
        const observer = new IntersectionObserver(
            (entries) => {
                if (entries[0]?.isIntersecting && !loadingMoreRef.current && currentPage < lastPage) {
                    fetchCoursesPage(currentPage + 1, true);
                }
            },
            { rootMargin: '180px 0px', threshold: 0.01 }
        );
        observer.observe(sentinel);
        return () => observer.disconnect();
    }, [loading, hasMore, currentPage, lastPage, fetchCoursesPage]);

    const handleDeleteCourse = async (courseId: number) => {
        if (!window.confirm('আপনি কি নিশ্চিতভাবে এই কোর্সটি ট্র্যাশে সরাতে চান? পরবর্তীতে ট্র্যাশ থেকে এটি যেকোনো সময় পুনরুদ্ধার করা যাবে।')) return;

        try {
            await apiClient.delete(`/admin/courses/${courseId}`);
            setCourses(prev => prev.filter(c => c.id !== courseId));
            setTotalCourses(prev => Math.max(0, prev - 1));
        } catch (err: any) {
            alert(err.response?.data?.message || 'Failed to delete course.');
        }
    };

    const handleRestoreCourse = async (courseId: number) => {
        try {
            await apiClient.post(`/admin/courses/${courseId}/restore`);
            setCourses(prev => prev.filter(c => c.id !== courseId));
            setTotalCourses(prev => Math.max(0, prev - 1));
            alert('কোর্সটি সফলভাবে পুনরুদ্ধার করা হয়েছে!');
        } catch (err: any) {
            alert(err.response?.data?.message || 'Failed to restore course.');
        }
    };

    const handleForceDeleteCourse = async (courseId: number) => {
        if (!window.confirm('সতর্কতা: আপনি কি নিশ্চিতভাবে কোর্সটি স্থায়ীভাবে মুছে ফেলতে চান? এটি আর কখনোই পুনরুদ্ধার করা যাবে না!')) return;

        try {
            await apiClient.delete(`/admin/courses/${courseId}/force-delete`);
            setCourses(prev => prev.filter(c => c.id !== courseId));
            setTotalCourses(prev => Math.max(0, prev - 1));
        } catch (err: any) {
            alert(err.response?.data?.message || 'Failed to permanently delete course.');
        }
    };

    const handleChangeCourseStatus = async (course: Course, nextStatus: string) => {
        const currentRowStatus = statusFilter === 'trashed' ? 'trashed' : course.status;
        if (nextStatus === currentRowStatus) {
            return;
        }
        if (nextStatus === 'trashed') {
            if (!window.confirm(`"${course.title}" কোর্সটি ট্র্যাশে সরাতে চান?`)) {
                return;
            }
        }

        setUpdatingStatusId(course.id);
        try {
            await apiClient.patch(`/admin/courses/${course.id}/status`, { status: nextStatus });

            if (statusFilter === 'trashed' && nextStatus !== 'trashed') {
                setCourses(prev => prev.filter(c => c.id !== course.id));
                setTotalCourses(prev => Math.max(0, prev - 1));
            } else if (statusFilter !== 'trashed' && nextStatus === 'trashed') {
                setCourses(prev => prev.filter(c => c.id !== course.id));
                setTotalCourses(prev => Math.max(0, prev - 1));
            } else if (statusFilter !== '' && statusFilter !== nextStatus) {
                setCourses(prev => prev.filter(c => c.id !== course.id));
                setTotalCourses(prev => Math.max(0, prev - 1));
            } else {
                setCourses(prev => prev.map(c => c.id === course.id ? { ...c, status: nextStatus as Course['status'] } : c));
            }
        } catch (err: any) {
            alert(err.response?.data?.message || 'স্ট্যাটাস আপডেট করা যায়নি।');
        } finally {
            setUpdatingStatusId(null);
        }
    };

    return (
        <div className="space-y-6 max-w-7xl">
            {/* Header */}
            <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                <div>
                    <h2 className="text-2xl font-black text-slate-900 tracking-tight">
                        Course Management {totalCourses > 0 ? `(${totalCourses})` : ''}
                    </h2>
                    <p className="text-xs text-slate-500 mt-0.5">Manage all courses, curriculum visual builder, and course details</p>
                </div>
                <Link
                    to="/admin/courses/create"
                    className="px-5 py-3 bg-sky-600 hover:bg-sky-700 text-white font-bold text-sm rounded-xl shadow-md shadow-sky-600/30 flex items-center gap-2 transition-all"
                >
                    <Plus className="w-4 h-4" />
                    <span>Create New Course</span>
                </Link>
            </div>

            {/* Filter & Search Bar */}
            <div className="bg-white p-4 rounded-2xl border border-slate-200/80 shadow-2xs flex flex-col sm:flex-row items-center justify-between gap-4">
                <div className="relative w-full sm:max-w-md">
                    <input
                        type="text"
                        value={searchInput}
                        onChange={(e) => setSearchInput(e.target.value)}
                        placeholder="Search courses by name..."
                        className="w-full pl-10 pr-4 py-2.5 bg-slate-50 border border-slate-200 rounded-xl text-xs sm:text-sm focus:outline-hidden focus:ring-2 focus:ring-sky-500"
                    />
                    <Search className="w-4 h-4 text-slate-400 absolute left-3.5 top-3" />
                </div>

                <div className="flex items-center gap-2 w-full sm:w-auto">
                    <select
                        value={statusFilter}
                        onChange={(e) => setStatusFilter(e.target.value)}
                        className={`w-full sm:w-auto bg-slate-50 border rounded-xl px-4 py-2.5 text-xs sm:text-sm font-semibold ${
                            statusFilter === 'trashed' ? 'border-rose-300 text-rose-700 bg-rose-50' : 'border-slate-200 text-slate-700'
                        }`}
                    >
                        <option value="">All Statuses (সকল স্ট্যাটাস)</option>
                        <option value="published">Published</option>
                        <option value="draft">Draft</option>
                        <option value="archived">Archived</option>
                        <option value="trashed">🗑️ ট্র্যাশ (Trash)</option>
                    </select>

                    <button
                        type="button"
                        onClick={() => setStatusFilter(prev => prev === 'trashed' ? '' : 'trashed')}
                        className={`px-3.5 py-2.5 rounded-xl text-xs font-bold transition-all flex items-center gap-1.5 cursor-pointer shrink-0 ${
                            statusFilter === 'trashed'
                                ? 'bg-rose-100 text-rose-800 border border-rose-300'
                                : 'bg-slate-100 text-slate-600 hover:bg-slate-200 border border-slate-200'
                        }`}
                        title="Trash / রিসাইকেল বিন"
                    >
                        <Trash2 className="w-3.5 h-3.5 text-rose-500" />
                        <span>{statusFilter === 'trashed' ? 'সব কোর্সে ফিরুন' : 'ট্র্যাশ (Trash)'}</span>
                    </button>
                </div>
            </div>

            {/* Trash Mode Notice */}
            {statusFilter === 'trashed' && (
                <div className="p-3.5 bg-rose-50 border border-rose-200 rounded-2xl flex items-center gap-2 text-xs text-rose-800">
                    <Trash2 className="w-4 h-4 text-rose-600 shrink-0" />
                    <span className="font-semibold">
                        ট্র্যাশ মোড (Trash Bin): এখানে পূর্বে মুছে ফেলা কোর্সগুলো সংরক্ষিত আছে। আপনি যেকোনো সময় কোর্স পুনরুদ্ধার (Restore) করতে পারেন অথবা ডাটাবেজ থেকে স্থায়ীভাবে মুছে ফেলতে পারেন।
                    </span>
                </div>
            )}

            {/* Table */}
            <div className="bg-white rounded-3xl border border-slate-200/80 shadow-xs overflow-hidden">
                <div className="overflow-x-auto">
                    <table className="w-full text-left text-xs">
                        <thead className="bg-slate-50 text-slate-500 font-bold uppercase tracking-wider border-b border-slate-100">
                            <tr>
                                <th className="py-4 px-6">Course</th>
                                <th className="py-4 px-4">Instructors</th>
                                <th className="py-4 px-4">Price</th>
                                <th className="py-4 px-4">Lessons & Enrolled</th>
                                <th className="py-4 px-4">Status</th>
                                <th className="py-4 px-6 text-right">Action</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100 text-slate-700 font-medium">
                            {loading ? (
                                <tr>
                                    <td colSpan={6} className="py-12 text-center text-slate-400">
                                        Loading courses...
                                    </td>
                                </tr>
                            ) : courses.length === 0 ? (
                                <tr>
                                    <td colSpan={6} className="py-12 text-center text-slate-400">
                                        No courses found.
                                    </td>
                                </tr>
                            ) : (
                                courses.map((course) => (
                                    <tr key={course.id} className="hover:bg-slate-50/60 transition-colors">
                                        {/* Course Info */}
                                        <td className="py-4 px-6">
                                            <div className="flex items-center gap-3">
                                                <a
                                                    href={`/courses/${course.slug}`}
                                                    target="_blank"
                                                    rel="noopener noreferrer"
                                                    className="w-14 h-10 rounded-lg bg-slate-900 overflow-hidden shrink-0 block cursor-pointer group"
                                                    title="View course details"
                                                >
                                                    {course.thumbnail ? (
                                                        <img src={course.thumbnail} alt={course.title} className="w-full h-full object-cover group-hover:scale-105 transition-transform" />
                                                    ) : (
                                                        <div className="w-full h-full flex items-center justify-center text-white">
                                                            <BookOpen className="w-4 h-4 text-sky-400" />
                                                        </div>
                                                    )}
                                                </a>
                                                <div className="max-w-xs">
                                                    <a
                                                        href={`/courses/${course.slug}`}
                                                        target="_blank"
                                                        rel="noopener noreferrer"
                                                        className="font-bold text-slate-900 hover:text-sky-600 text-sm truncate block transition-colors"
                                                        title="View course details"
                                                    >
                                                        {course.title}
                                                    </a>
                                                    <span className="text-[11px] text-slate-400 font-mono">/{course.slug}</span>
                                                </div>
                                            </div>
                                        </td>

                                        {/* Instructors */}
                                        <td className="py-4 px-4">
                                            <div className="text-slate-800 font-semibold max-w-[150px] truncate">
                                                {course.instructors && course.instructors.length > 0
                                                    ? course.instructors.map(i => i.name).join(', ')
                                                    : 'No instructors assigned'}
                                            </div>
                                        </td>

                                        {/* Pricing */}
                                        <td className="py-4 px-4">
                                            {course.price === 0 ? (
                                                <span className="font-bold text-emerald-600">Free</span>
                                            ) : (
                                                <div>
                                                    <span className="font-bold text-slate-900">
                                                        {formatBDT(course.sale_price || course.price)}
                                                    </span>
                                                    {course.sale_price && course.sale_price < course.price && (
                                                        <span className="block text-[10px] text-slate-400 line-through">
                                                            {formatBDT(course.price)}
                                                        </span>
                                                    )}
                                                </div>
                                            )}
                                        </td>

                                        {/* Stats */}
                                        <td className="py-4 px-4">
                                            <div className="text-slate-600 space-y-0.5">
                                                <div>{course.lessons_count || 0} Lessons</div>
                                                <div className="text-slate-400">{course.enrollments_count || 0} Students</div>
                                            </div>
                                        </td>

                                        {/* Status */}
                                        <td className="py-4 px-4">
                                            <div className="inline-flex items-center gap-1.5">
                                                <select
                                                    value={statusFilter === 'trashed' ? 'trashed' : course.status}
                                                    disabled={updatingStatusId === course.id}
                                                    onChange={(e) => handleChangeCourseStatus(course, e.target.value)}
                                                    aria-label={`Change status for ${course.title}`}
                                                    className={`px-2.5 py-1.5 rounded-xl text-[11px] font-bold border cursor-pointer focus:outline-hidden focus:ring-2 focus:ring-sky-500 transition-colors disabled:opacity-50 ${
                                                        statusFilter === 'trashed'
                                                            ? 'bg-rose-50 text-rose-800 border-rose-200'
                                                            : course.status === 'published'
                                                                ? 'bg-emerald-50 text-emerald-800 border-emerald-200'
                                                                : course.status === 'draft'
                                                                    ? 'bg-slate-100 text-slate-700 border-slate-200'
                                                                    : 'bg-amber-50 text-amber-800 border-amber-200'
                                                    }`}
                                                >
                                                    <option value="published">Published</option>
                                                    <option value="draft">Draft</option>
                                                    <option value="archived">Archived</option>
                                                    <option value="trashed">Trash (ট্র্যাশ)</option>
                                                </select>
                                                {updatingStatusId === course.id && (
                                                    <Loader2 className="w-3.5 h-3.5 animate-spin text-sky-600 shrink-0" />
                                                )}
                                            </div>
                                        </td>

                                        {/* Actions */}
                                        <td className="py-4 px-6 text-right">
                                            <div className="inline-flex items-center gap-1.5">
                                                {statusFilter === 'trashed' ? (
                                                    <>
                                                        <button
                                                            onClick={() => handleRestoreCourse(course.id)}
                                                            title="পুনরুদ্ধার করুন (Restore)"
                                                            className="px-3 py-1.5 bg-emerald-50 hover:bg-emerald-100 text-emerald-700 font-bold rounded-lg flex items-center gap-1 text-xs transition-colors cursor-pointer border border-emerald-200"
                                                        >
                                                            <RotateCcw className="w-3.5 h-3.5" />
                                                            <span>পুনরুদ্ধার</span>
                                                        </button>
                                                        <button
                                                            onClick={() => handleForceDeleteCourse(course.id)}
                                                            title="স্থায়ীভাবে মুছুন (Permanent Delete)"
                                                            className="px-3 py-1.5 bg-rose-50 hover:bg-rose-100 text-rose-700 font-bold rounded-lg flex items-center gap-1 text-xs transition-colors cursor-pointer border border-rose-200"
                                                        >
                                                            <Trash2 className="w-3.5 h-3.5" />
                                                            <span>স্থায়ী মুছুন</span>
                                                        </button>
                                                    </>
                                                ) : (
                                                    <>
                                                        <Link
                                                            to={`/admin/courses/${course.id}/builder`}
                                                            title="Open Course Builder"
                                                            className="px-3 py-1.5 bg-sky-50 hover:bg-sky-100 text-sky-700 font-bold rounded-lg flex items-center gap-1 text-xs transition-colors"
                                                        >
                                                            <Layers className="w-3.5 h-3.5" />
                                                            <span>Builder</span>
                                                        </Link>
                                                        <Link
                                                            to={`/admin/courses/${course.id}/edit`}
                                                            title="Edit Course"
                                                            className="p-1.5 hover:bg-slate-100 text-slate-600 rounded-lg transition-colors"
                                                        >
                                                            <Edit className="w-4 h-4" />
                                                        </Link>
                                                        <button
                                                            onClick={() => handleDeleteCourse(course.id)}
                                                            title="Delete Course"
                                                            className="p-1.5 hover:bg-rose-50 text-rose-500 rounded-lg transition-colors cursor-pointer"
                                                        >
                                                            <Trash2 className="w-4 h-4" />
                                                        </button>
                                                    </>
                                                )}
                                            </div>
                                        </td>
                                    </tr>
                                ))
                            )}
                        </tbody>
                    </table>
                </div>
            </div>

            {/* Infinite Scroll / Load More Status */}
            {!loading && courses.length > 0 && (
                <div className="flex flex-col items-center gap-2 py-2">
                    {loadingMore && (
                        <div className="flex items-center gap-2 text-xs font-semibold text-slate-500">
                            <Loader2 className="w-4 h-4 animate-spin text-sky-600" />
                            <span>আরও কোর্স লোড হচ্ছে... ({courses.length} / {totalCourses})</span>
                        </div>
                    )}
                    {hasMore ? (
                        <div ref={loadMoreRef} className="flex items-center justify-center py-2">
                            {!loadingMore && (
                                <button
                                    type="button"
                                    onClick={() => fetchCoursesPage(currentPage + 1, true)}
                                    className="px-4 py-2 rounded-xl border border-slate-200 bg-white hover:bg-slate-50 text-xs font-bold text-slate-700 cursor-pointer transition-colors"
                                >
                                    আরও দেখুন ({courses.length} / {totalCourses})
                                </button>
                            )}
                        </div>
                    ) : (
                        <p className="text-xs font-semibold text-slate-400">
                            মোট {totalCourses}টি কোর্সের সবগুলো দেখানো হয়েছে
                        </p>
                    )}
                </div>
            )}
        </div>
    );
};
