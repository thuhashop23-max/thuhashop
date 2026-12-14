import React, { useState, useEffect } from 'react';
import { apiClient } from '../../api/client';
import { 
    KeyRound, 
    Search, 
    Copy, 
    Check, 
    Users, 
    BookOpen, 
    ArrowLeft, 
    RefreshCw, 
    ShieldCheck, 
    Phone, 
    Mail, 
    ExternalLink, 
    Loader2, 
    AlertCircle, 
    CheckCircle2,
    Sparkles,
    Calendar,
    UserCheck,
    X,
    Link2,
    Clock,
    Plus,
    Edit3,
    Trash2,
    Filter
} from 'lucide-react';

interface CourseItem {
    id: number;
    title: string;
    slug: string;
    thumbnail: string | null;
    price: number;
    status: string;
    enrollments_count: number;
}

interface StudentItem {
    enrollment_id: number;
    user_id: number;
    user: {
        id: number;
        name: string;
        phone: string | null;
        email: string | null;
        registration_number?: string | null;
        status?: string;
    };
    access_key: string;
    profile_link?: string | null;
    is_verified?: boolean;
    verified_at?: string | null;
    enrolled_at: string | null;
    status: string;
}

interface VerificationResult {
    valid: boolean;
    message: string;
    enrollment?: {
        id: number;
        access_key: string;
        is_used: boolean;
        status: string;
        status_label?: string;
        profile_link?: string | null;
        verified_at?: string | null;
        enrolled_at: string;
        user: {
            id: number;
            name: string;
            phone: string | null;
            email: string | null;
            registration_number?: string | null;
        };
        course: {
            id: number;
            title: string;
            slug: string;
            thumbnail: string | null;
        };
    };
}

export const AdminAccessKeysPage: React.FC = () => {
    // Courses state
    const [courses, setCourses] = useState<CourseItem[]>([]);
    const [loadingCourses, setLoadingCourses] = useState(true);
    const [courseSearch, setCourseSearch] = useState('');

    // Selected course drill-down state
    const [selectedCourse, setSelectedCourse] = useState<CourseItem | null>(null);
    const [students, setStudents] = useState<StudentItem[]>([]);
    const [loadingStudents, setLoadingStudents] = useState(false);
    const [studentSearch, setStudentSearch] = useState('');
    const [statusFilter, setStatusFilter] = useState<'all' | 'verified' | 'available'>('all');
    const [currentPage, setCurrentPage] = useState(1);
    const [pagination, setPagination] = useState({
        total: 0,
        current_page: 1,
        last_page: 1,
        per_page: 50
    });
    const [courseStats, setCourseStats] = useState({
        total: 0,
        verified: 0,
        available: 0
    });

    // Quick verification state
    const [verifyKeyInput, setVerifyKeyInput] = useState('');
    const [verifying, setVerifying] = useState(false);
    const [verifyResult, setVerifyResult] = useState<VerificationResult | null>(null);
    const [showVerifyModal, setShowVerifyModal] = useState(false);
    const [modalProfileInput, setModalProfileInput] = useState('');
    const [modalLinking, setModalLinking] = useState(false);

    // Profile Link Add/Edit Modal
    const [profileModalStudent, setProfileModalStudent] = useState<StudentItem | null>(null);
    const [profileLinkInput, setProfileLinkInput] = useState('');
    const [savingProfile, setSavingProfile] = useState(false);

    // Copy tracking
    const [copiedKey, setCopiedKey] = useState<string | null>(null);
    const [copiedProfile, setCopiedProfile] = useState(false);
    const [regeneratingId, setRegeneratingId] = useState<number | null>(null);

    // Fetch all courses
    const fetchCourses = async (search = '') => {
        setLoadingCourses(true);
        try {
            const { data } = await apiClient.get('/admin/access-keys/courses', {
                params: { search: search.trim() || undefined }
            });
            setCourses(data.courses || []);
        } catch (err) {
            console.error('Failed to load courses for access keys', err);
        } finally {
            setLoadingCourses(false);
        }
    };

    // Fetch students of selected course
    const fetchCourseStudents = async (courseId: number, page = 1, search = '', filter = statusFilter) => {
        setLoadingStudents(true);
        try {
            const { data } = await apiClient.get(`/admin/access-keys/courses/${courseId}`, {
                params: {
                    page,
                    search: search.trim() || undefined,
                    status_filter: filter !== 'all' ? filter : undefined,
                    per_page: 50
                }
            });
            setStudents(data.students || []);
            setPagination(data.pagination || {
                total: 0,
                current_page: 1,
                last_page: 1,
                per_page: 50
            });
            if (data.course) {
                setCourseStats({
                    total: data.course.total_enrolled || 0,
                    verified: data.course.verified_count || 0,
                    available: data.course.available_count || 0
                });
            }
            setCurrentPage(page);
        } catch (err) {
            console.error('Failed to load course students', err);
        } finally {
            setLoadingStudents(false);
        }
    };

    useEffect(() => {
        fetchCourses();
    }, []);

    // Course search with debounce
    useEffect(() => {
        const timer = setTimeout(() => {
            fetchCourses(courseSearch);
        }, 300);
        return () => clearTimeout(timer);
    }, [courseSearch]);

    // Student search with debounce
    useEffect(() => {
        if (!selectedCourse) return;
        const timer = setTimeout(() => {
            fetchCourseStudents(selectedCourse.id, 1, studentSearch, statusFilter);
        }, 300);
        return () => clearTimeout(timer);
    }, [studentSearch, statusFilter]);

    const handleSelectCourse = (course: CourseItem) => {
        setSelectedCourse(course);
        setStudentSearch('');
        setStatusFilter('all');
        setCurrentPage(1);
        fetchCourseStudents(course.id, 1, '', 'all');
    };

    const handleBackToCourses = () => {
        setSelectedCourse(null);
        setStudents([]);
        setStudentSearch('');
    };

    const handleCopy = (key: string) => {
        navigator.clipboard.writeText(key);
        setCopiedKey(key);
        setTimeout(() => {
            setCopiedKey(null);
        }, 2000);
    };

    const handleCopyText = (text: string) => {
        navigator.clipboard.writeText(text);
        setCopiedProfile(true);
        setTimeout(() => {
            setCopiedProfile(false);
        }, 2000);
    };

    // Quick Verify Key Search
    const handleVerifyKey = async (e?: React.FormEvent) => {
        if (e) e.preventDefault();
        const trimmed = verifyKeyInput.trim();
        if (!trimmed) return;

        setVerifying(true);
        setModalProfileInput('');
        try {
            const { data } = await apiClient.post('/admin/access-keys/verify', { key: trimmed });
            setVerifyResult({
                valid: data.found ?? true,
                message: data.found ? 'অ্যাক্সেস কি তথ্য পাওয়া গিয়েছে।' : (data.message || 'অ্যাক্সেস কি পাওয়া যায়নি।'),
                enrollment: data.found ? {
                    id: data.enrollment_id,
                    access_key: data.access_key,
                    is_used: Boolean(data.is_used),
                    status: data.status,
                    status_label: data.status_label,
                    profile_link: data.profile_link,
                    verified_at: data.verified_at,
                    enrolled_at: data.enrolled_at,
                    user: data.user,
                    course: data.course
                } : undefined
            });
            setShowVerifyModal(true);
        } catch (err: any) {
            setVerifyResult({
                valid: false,
                message: err.response?.data?.message || 'অ্যাক্সেস কি পাওয়া যায়নি অথবা সঠিক নয়।'
            });
            setShowVerifyModal(true);
        } finally {
            setVerifying(false);
        }
    };

    // Link profile from inside the Verify Modal
    const handleLinkProfileInModal = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!verifyResult?.enrollment) return;

        const trimmed = modalProfileInput.trim();
        if (!trimmed) {
            alert('অনুগ্রহ করে শিক্ষার্থীর প্রোফাইল লিংক প্রবেশ করান।');
            return;
        }

        setModalLinking(true);
        try {
            const { data } = await apiClient.post(`/admin/access-keys/${verifyResult.enrollment.id}/link-profile`, {
                profile_link: trimmed
            });

            // Update verification result state in place
            setVerifyResult(prev => {
                if (!prev || !prev.enrollment) return prev;
                return {
                    ...prev,
                    enrollment: {
                        ...prev.enrollment,
                        is_used: true,
                        status: 'already_used',
                        status_label: 'Already Used (ইতিমধ্যে ব্যবহৃত)',
                        profile_link: data.profile_link,
                        verified_at: data.verified_at
                    }
                };
            });

            // Update student list if loaded
            setStudents(prev => prev.map(s => 
                s.enrollment_id === verifyResult.enrollment?.id
                    ? { ...s, profile_link: data.profile_link, is_verified: true, verified_at: data.verified_at }
                    : s
            ));

            setModalProfileInput('');
        } catch (err: any) {
            alert(err.response?.data?.message || 'প্রোফাইল লিংক লিঙ্ক করতে সমস্যা হয়েছে।');
        } finally {
            setModalLinking(false);
        }
    };

    // Unlink profile from inside the Verify Modal
    const handleUnlinkProfileInModal = async () => {
        if (!verifyResult?.enrollment) return;
        if (!confirm('আপনি কি এই প্রোফাইল লিংক বাতিল করতে চান? এতে কি-টি পুনরায় ব্যবহারের উপযোগী (Available) হবে।')) {
            return;
        }

        setModalLinking(true);
        try {
            await apiClient.delete(`/admin/access-keys/${verifyResult.enrollment.id}/unlink-profile`);

            setVerifyResult(prev => {
                if (!prev || !prev.enrollment) return prev;
                return {
                    ...prev,
                    enrollment: {
                        ...prev.enrollment,
                        is_used: false,
                        status: 'available',
                        status_label: 'Available (ব্যবহারের জন্য প্রস্তুত)',
                        profile_link: null,
                        verified_at: null
                    }
                };
            });

            setStudents(prev => prev.map(s => 
                s.enrollment_id === verifyResult.enrollment?.id
                    ? { ...s, profile_link: null, is_verified: false, verified_at: null }
                    : s
            ));
        } catch (err: any) {
            alert(err.response?.data?.message || 'প্রোফাইল লিংক বাতিল করতে সমস্যা হয়েছে।');
        } finally {
            setModalLinking(false);
        }
    };

    // Open Profile Modal from table
    const handleOpenProfileModal = (student: StudentItem) => {
        setProfileModalStudent(student);
        setProfileLinkInput(student.profile_link || '');
    };

    // Save profile link from dedicated modal
    const handleSaveProfile = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!profileModalStudent) return;

        const trimmed = profileLinkInput.trim();
        if (!trimmed) {
            alert('অনুগ্রহ করে প্রোফাইল লিংক দিন।');
            return;
        }

        setSavingProfile(true);
        try {
            const { data } = await apiClient.post(`/admin/access-keys/${profileModalStudent.enrollment_id}/link-profile`, {
                profile_link: trimmed
            });

            setStudents(prev => prev.map(s => 
                s.enrollment_id === profileModalStudent.enrollment_id
                    ? { ...s, profile_link: data.profile_link, is_verified: true, verified_at: data.verified_at }
                    : s
            ));

            if (selectedCourse) {
                setCourseStats(prev => ({
                    ...prev,
                    verified: prev.verified + (profileModalStudent.profile_link ? 0 : 1),
                    available: prev.available - (profileModalStudent.profile_link ? 0 : 1)
                }));
            }

            setProfileModalStudent(null);
        } catch (err: any) {
            alert(err.response?.data?.message || 'প্রোফাইল লিংক সংরক্ষণ করতে সমস্যা হয়েছে।');
        } finally {
            setSavingProfile(false);
        }
    };

    // Unlink profile from dedicated modal
    const handleUnlinkProfile = async () => {
        if (!profileModalStudent) return;
        if (!confirm('আপনি কি এই প্রোফাইল লিংক বাতিল করতে চান? এতে কি-টি পুনরায় ব্যবহারের উপযোগী (Available) হবে।')) {
            return;
        }

        setSavingProfile(true);
        try {
            await apiClient.delete(`/admin/access-keys/${profileModalStudent.enrollment_id}/unlink-profile`);

            setStudents(prev => prev.map(s => 
                s.enrollment_id === profileModalStudent.enrollment_id
                    ? { ...s, profile_link: null, is_verified: false, verified_at: null }
                    : s
            ));

            if (selectedCourse) {
                setCourseStats(prev => ({
                    ...prev,
                    verified: Math.max(0, prev.verified - 1),
                    available: prev.available + 1
                }));
            }

            setProfileModalStudent(null);
        } catch (err: any) {
            alert(err.response?.data?.message || 'প্রোফাইল লিংক বাতিল করতে সমস্যা হয়েছে।');
        } finally {
            setSavingProfile(false);
        }
    };

    // Regenerate student access key
    const handleRegenerateKey = async (enrollmentId: number) => {
        if (!confirm('আপনি কি এই শিক্ষার্থীর জন্য নতুন অ্যাক্সেস কি তৈরি করতে চান? পূর্বের কি বাতিল হয়ে যাবে।')) {
            return;
        }

        setRegeneratingId(enrollmentId);
        try {
            const { data } = await apiClient.post(`/admin/access-keys/${enrollmentId}/regenerate`);
            if (data.access_key) {
                setStudents(prev => prev.map(s => 
                    s.enrollment_id === enrollmentId 
                        ? { ...s, access_key: data.access_key }
                        : s
                ));
            }
        } catch (err: any) {
            alert(err.response?.data?.message || 'অ্যাক্সেস কি তৈরি করতে সমস্যা হয়েছে।');
        } finally {
            setRegeneratingId(null);
        }
    };

    return (
        <div className="space-y-6 max-w-7xl mx-auto pb-12">
            {/* Header */}
            <div className="flex flex-col md:flex-row md:items-center justify-between gap-4 bg-gradient-to-r from-sky-600 to-indigo-700 dark:from-slate-900 dark:to-indigo-950 p-6 rounded-2xl text-white shadow-lg">
                <div>
                    <div className="flex items-center gap-2.5">
                        <div className="p-2.5 bg-white/10 rounded-xl backdrop-blur-xs border border-white/20">
                            <KeyRound className="w-6 h-6 text-sky-200" />
                        </div>
                        <h1 className="text-2xl font-bold tracking-tight">Access Key ও প্রোফাইল ভেরিফিকেশন</h1>
                    </div>
                    <p className="text-sky-100 text-sm mt-2 max-w-2xl leading-relaxed">
                        ফেসবুক গ্রুপ বা প্রাইভেট কমিউনিটিতে রিকোয়েস্ট দেওয়া শিক্ষার্থীর অ্যাক্সেস কি সার্চ করে ভেরিফাই করুন, কোর্স চেক করুন এবং আইডি লিংক সংযুক্ত করে ভেরিফাইড হিসেবে সংরক্ষণ করুন।
                    </p>
                </div>
            </div>

            {/* Quick Access Key Verification Card */}
            <div className="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl p-5 shadow-xs">
                <div className="flex items-center justify-between gap-2 mb-3">
                    <div className="flex items-center gap-2">
                        <ShieldCheck className="w-5 h-5 text-emerald-500" />
                        <h2 className="font-bold text-slate-800 dark:text-slate-100 text-sm">
                            গ্রুপ রিকোয়েস্ট অ্যাক্সেস কি সার্চ ও ভেরিফিকেশন (Quick Key Verifier)
                        </h2>
                    </div>
                    <span className="text-[11px] font-bold text-slate-400 dark:text-slate-500 hidden sm:inline">
                        সার্চ করলে কোর্স নাম, স্ট্যাটাস (Available / Already Used) ও প্রোফাইল লিংক দেখাবে
                    </span>
                </div>
                <form onSubmit={handleVerifyKey} className="flex flex-col sm:flex-row gap-3">
                    <div className="relative flex-1">
                        <KeyRound className="absolute left-3.5 top-1/2 -translate-y-1/2 w-4 h-4 text-slate-400" />
                        <input
                            type="text"
                            value={verifyKeyInput}
                            onChange={(e) => setVerifyKeyInput(e.target.value.toUpperCase())}
                            placeholder="গ্রুপে শিক্ষার্থীর দেওয়া অ্যাক্সেস কি পেস্ট করুন (যেমন: MN-ABCD-1234)..."
                            className="w-full pl-10 pr-4 py-2.5 rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-800/60 text-slate-900 dark:text-white font-mono text-sm placeholder:text-slate-400 focus:outline-hidden focus:ring-2 focus:ring-sky-500"
                        />
                    </div>
                    <button
                        type="submit"
                        disabled={verifying || !verifyKeyInput.trim()}
                        className="inline-flex items-center justify-center gap-2 px-6 py-2.5 rounded-xl bg-emerald-600 hover:bg-emerald-500 text-white font-bold text-sm shadow-sm transition-all disabled:opacity-50 cursor-pointer shrink-0"
                    >
                        {verifying ? (
                            <Loader2 className="w-4 h-4 animate-spin" />
                        ) : (
                            <Search className="w-4 h-4" />
                        )}
                        <span>অ্যাক্সেস কি সার্চ করুন</span>
                    </button>
                </form>
            </div>

            {/* VIEW 1: SELECTED COURSE DRILL-DOWN */}
            {selectedCourse ? (
                <div className="space-y-6">
                    {/* Top Bar with Back Button & Stats */}
                    <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                        <button
                            type="button"
                            onClick={handleBackToCourses}
                            className="inline-flex items-center gap-2 px-4 py-2.5 rounded-xl bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 text-slate-700 dark:text-slate-300 hover:text-sky-600 dark:hover:text-sky-400 font-semibold text-sm transition-all shadow-xs cursor-pointer w-fit"
                        >
                            <ArrowLeft className="w-4 h-4" />
                            <span>সকল কোর্সে ফিরে যান</span>
                        </button>

                        <div className="flex items-center gap-3 text-xs">
                            <span className="px-3 py-1.5 rounded-xl bg-slate-100 dark:bg-slate-800 text-slate-700 dark:text-slate-300 font-bold border border-slate-200 dark:border-slate-700">
                                মোট শিক্ষার্থী: {courseStats.total}
                            </span>
                            <span className="px-3 py-1.5 rounded-xl bg-emerald-50 dark:bg-emerald-950/50 text-emerald-700 dark:text-emerald-300 font-bold border border-emerald-200 dark:border-emerald-800">
                                ভেরিফাইড (Verified): {courseStats.verified}
                            </span>
                            <span className="px-3 py-1.5 rounded-xl bg-amber-50 dark:bg-amber-950/50 text-amber-700 dark:text-amber-300 font-bold border border-amber-200 dark:border-amber-800">
                                অব্যবহৃত (Available): {courseStats.available}
                            </span>
                        </div>
                    </div>

                    {/* Course Header Banner */}
                    <div className="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl p-5 shadow-xs flex flex-col md:flex-row items-start md:items-center justify-between gap-4">
                        <div className="flex items-center gap-4">
                            {selectedCourse.thumbnail ? (
                                <img
                                    src={selectedCourse.thumbnail}
                                    alt={selectedCourse.title}
                                    className="w-16 h-12 object-cover rounded-xl border border-slate-200 dark:border-slate-800 shrink-0"
                                />
                            ) : (
                                <div className="w-16 h-12 bg-sky-100 dark:bg-sky-950/60 rounded-xl flex items-center justify-center text-sky-600 shrink-0">
                                    <BookOpen className="w-6 h-6" />
                                </div>
                            )}
                            <div>
                                <h2 className="text-lg font-bold text-slate-900 dark:text-white">
                                    {selectedCourse.title}
                                </h2>
                                <p className="text-xs text-slate-500 dark:text-slate-400 mt-0.5">
                                    কোর্সের প্রতিটি শিক্ষার্থীর অ্যাক্সেস কি ও ভেরিফাইড প্রোফাইল লিংক নিচে প্রদর্শিত হচ্ছে।
                                </p>
                            </div>
                        </div>

                        {/* Search & Filter Controls */}
                        <div className="flex flex-col sm:flex-row items-center gap-2.5 w-full md:w-auto">
                            {/* Filter Dropdown */}
                            <div className="relative w-full sm:w-44">
                                <select
                                    value={statusFilter}
                                    onChange={(e) => setStatusFilter(e.target.value as any)}
                                    className="w-full px-3 py-2 rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-800/60 text-slate-800 dark:text-slate-200 text-xs font-bold focus:outline-hidden focus:ring-2 focus:ring-sky-500"
                                >
                                    <option value="all">সব শিক্ষার্থী ({pagination.total})</option>
                                    <option value="verified">শুধুমাত্র Verified</option>
                                    <option value="available">শুধুমাত্র Available</option>
                                </select>
                            </div>

                            {/* Search Input for Students */}
                            <div className="relative w-full sm:w-64">
                                <Search className="absolute left-3 top-1/2 -translate-y-1/2 w-3.5 h-3.5 text-slate-400" />
                                <input
                                    type="text"
                                    value={studentSearch}
                                    onChange={(e) => setStudentSearch(e.target.value)}
                                    placeholder="নাম, ফোন, কি বা লিংক খুঁজুন..."
                                    className="w-full pl-9 pr-3 py-2 rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-800/60 text-slate-900 dark:text-white text-xs placeholder:text-slate-400 focus:outline-hidden focus:ring-2 focus:ring-sky-500"
                                />
                            </div>
                        </div>
                    </div>

                    {/* Students Table */}
                    <div className="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl overflow-hidden shadow-xs">
                        {loadingStudents ? (
                            <div className="py-20 flex flex-col items-center justify-center text-slate-400 space-y-3">
                                <Loader2 className="w-8 h-8 animate-spin text-sky-500" />
                                <p className="text-sm font-semibold">শিক্ষার্থীদের অ্যাক্সেস কি তালিকা লোড হচ্ছে...</p>
                            </div>
                        ) : students.length === 0 ? (
                            <div className="py-20 text-center px-4">
                                <div className="w-16 h-16 rounded-full bg-slate-100 dark:bg-slate-800 flex items-center justify-center text-slate-400 mx-auto mb-4">
                                    <Users className="w-8 h-8" />
                                </div>
                                <h3 className="text-lg font-bold text-slate-800 dark:text-slate-200">
                                    {studentSearch || statusFilter !== 'all' ? 'কোনো ফলাফল পাওয়া যায়নি' : 'এই কোর্সে এখনো কোনো শিক্ষার্থী নেই'}
                                </h3>
                                <p className="text-sm text-slate-500 dark:text-slate-400 mt-1 max-w-sm mx-auto">
                                    ফিল্টার পরিবর্তন করে আবার চেষ্টা করুন অথবা শিক্ষার্থীরা এনরোল হলে তাদের অ্যাক্সেস কি স্বয়ংক্রিয়ভাবে তৈরি হবে।
                                </p>
                            </div>
                        ) : (
                            <div className="overflow-x-auto">
                                <table className="w-full text-left border-collapse">
                                    <thead>
                                        <tr className="border-b border-slate-200 dark:border-slate-800 bg-slate-50/75 dark:bg-slate-850/50 text-xs uppercase tracking-wider text-slate-500 dark:text-slate-400 font-bold">
                                            <th className="py-3.5 px-4 w-12 text-center">#</th>
                                            <th className="py-3.5 px-4">শিক্ষার্থী (Student)</th>
                                            <th className="py-3.5 px-4">মোবাইল ও ইমেইল</th>
                                            <th className="py-3.5 px-4">অ্যাক্সেস কি (Access Key)</th>
                                            <th className="py-3.5 px-4">স্ট্যাটাস (Status)</th>
                                            <th className="py-3.5 px-4">প্রোফাইল লিংক (Profile)</th>
                                            <th className="py-3.5 px-4">এনরোল তারিখ</th>
                                            <th className="py-3.5 px-4 text-right">নতুন কি</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-slate-100 dark:divide-slate-800/60 text-sm">
                                        {students.map((student, idx) => {
                                            const serialNo = (currentPage - 1) * pagination.per_page + idx + 1;
                                            const isCopied = copiedKey === student.access_key;
                                            const isVerified = Boolean(student.profile_link);

                                            return (
                                                <tr key={student.enrollment_id} className="hover:bg-slate-50/60 dark:hover:bg-slate-850/40 transition-colors">
                                                    <td className="py-3.5 px-4 text-center font-bold text-xs text-slate-400">
                                                        {serialNo}
                                                    </td>
                                                    <td className="py-3.5 px-4">
                                                        <div className="flex items-center gap-3">
                                                            <div className="w-9 h-9 rounded-full bg-gradient-to-br from-sky-400 to-indigo-500 flex items-center justify-center text-white font-bold text-xs shrink-0 shadow-xs">
                                                                {student.user.name?.charAt(0)?.toUpperCase() || 'S'}
                                                            </div>
                                                            <div className="min-w-0">
                                                                <div className="font-bold text-slate-900 dark:text-white truncate">
                                                                    {student.user.name}
                                                                </div>
                                                                <div className="text-xs text-slate-400 font-mono">
                                                                    {student.user.registration_number || `ID: #${student.user_id}`}
                                                                </div>
                                                            </div>
                                                        </div>
                                                    </td>
                                                    <td className="py-3.5 px-4">
                                                        <div className="space-y-0.5 text-xs">
                                                            {student.user.phone ? (
                                                                <div className="font-semibold text-slate-700 dark:text-slate-300 flex items-center gap-1.5">
                                                                    <Phone className="w-3.5 h-3.5 text-slate-400" />
                                                                    <span>{student.user.phone}</span>
                                                                </div>
                                                            ) : null}
                                                            {student.user.email ? (
                                                                <div className="text-slate-500 dark:text-slate-400 flex items-center gap-1.5 truncate">
                                                                    <Mail className="w-3.5 h-3.5 text-slate-400 shrink-0" />
                                                                    <span className="truncate">{student.user.email}</span>
                                                                </div>
                                                            ) : null}
                                                        </div>
                                                    </td>
                                                    <td className="py-3.5 px-4">
                                                        <div className="inline-flex items-center gap-2 bg-sky-50 dark:bg-sky-950/50 border border-sky-200 dark:border-sky-800/60 px-3 py-1.5 rounded-xl">
                                                            <KeyRound className="w-4 h-4 text-sky-600 dark:text-sky-400 shrink-0" />
                                                            <span className="font-mono font-bold tracking-wider text-sky-700 dark:text-sky-300 text-sm select-all">
                                                                {student.access_key}
                                                            </span>
                                                            <button
                                                                type="button"
                                                                onClick={() => handleCopy(student.access_key)}
                                                                className={`p-1.5 rounded-lg text-xs font-semibold transition-all cursor-pointer flex items-center gap-1 ${
                                                                    isCopied
                                                                        ? 'bg-emerald-600 text-white'
                                                                        : 'bg-white dark:bg-slate-800 text-slate-600 dark:text-slate-300 hover:bg-sky-100 dark:hover:bg-slate-700 border border-slate-200 dark:border-slate-700'
                                                                }`}
                                                                title="অ্যাক্সেস কি কপি করুন"
                                                            >
                                                                {isCopied ? (
                                                                    <>
                                                                        <Check className="w-3.5 h-3.5" />
                                                                        <span className="text-[11px] font-bold">কপি</span>
                                                                    </>
                                                                ) : (
                                                                    <>
                                                                        <Copy className="w-3.5 h-3.5" />
                                                                        <span className="text-[11px]">কপি</span>
                                                                    </>
                                                                )}
                                                            </button>
                                                        </div>
                                                    </td>
                                                    {/* Status Column */}
                                                    <td className="py-3.5 px-4">
                                                        {isVerified ? (
                                                            <span className="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-xs font-bold bg-emerald-50 dark:bg-emerald-950/60 text-emerald-700 dark:text-emerald-300 border border-emerald-200 dark:border-emerald-800">
                                                                <CheckCircle2 className="w-3.5 h-3.5 text-emerald-600 dark:text-emerald-400" />
                                                                <span>Verified</span>
                                                            </span>
                                                        ) : (
                                                            <span className="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-xs font-bold bg-amber-50 dark:bg-amber-950/60 text-amber-700 dark:text-amber-300 border border-amber-200 dark:border-amber-800">
                                                                <Clock className="w-3.5 h-3.5 text-amber-600 dark:text-amber-400" />
                                                                <span>Available</span>
                                                            </span>
                                                        )}
                                                    </td>
                                                    {/* Profile Link Column */}
                                                    <td className="py-3.5 px-4">
                                                        {isVerified && student.profile_link ? (
                                                            <div className="flex items-center gap-1.5">
                                                                <button
                                                                    type="button"
                                                                    onClick={() => handleOpenProfileModal(student)}
                                                                    className="inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-lg bg-sky-50 hover:bg-sky-100 dark:bg-sky-950/60 dark:hover:bg-sky-900 border border-sky-200 dark:border-sky-800 text-sky-700 dark:text-sky-300 text-xs font-bold transition-all cursor-pointer"
                                                                    title="প্রোফাইল ও বিস্তারিত দেখুন"
                                                                >
                                                                    <UserCheck className="w-3.5 h-3.5" />
                                                                    <span>প্রোফাইল দেখুন</span>
                                                                </button>
                                                                <a
                                                                    href={student.profile_link.startsWith('http') ? student.profile_link : `https://${student.profile_link}`}
                                                                    target="_blank"
                                                                    rel="noopener noreferrer"
                                                                    className="p-1.5 rounded-lg text-slate-500 hover:text-sky-600 hover:bg-slate-100 dark:hover:bg-slate-800 border border-slate-200 dark:border-slate-700 transition-colors"
                                                                    title="নতুন ট্যাবে ওপেন করুন"
                                                                >
                                                                    <ExternalLink className="w-3.5 h-3.5" />
                                                                </a>
                                                            </div>
                                                        ) : (
                                                            <button
                                                                type="button"
                                                                onClick={() => handleOpenProfileModal(student)}
                                                                className="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg bg-emerald-50 hover:bg-emerald-100 dark:bg-emerald-950/60 dark:hover:bg-emerald-900 border border-emerald-200 dark:border-emerald-800 text-emerald-700 dark:text-emerald-300 text-xs font-bold transition-all cursor-pointer"
                                                            >
                                                                <Plus className="w-3.5 h-3.5" />
                                                                <span>+ লিংক যুক্ত করুন</span>
                                                            </button>
                                                        )}
                                                    </td>
                                                    <td className="py-3.5 px-4 text-xs text-slate-600 dark:text-slate-400 whitespace-nowrap">
                                                        {student.enrolled_at ? new Date(student.enrolled_at).toLocaleDateString('bn-BD', {
                                                            day: 'numeric',
                                                            month: 'short',
                                                            year: 'numeric'
                                                        }) : '—'}
                                                    </td>
                                                    <td className="py-3.5 px-4 text-right">
                                                        <button
                                                            type="button"
                                                            onClick={() => handleRegenerateKey(student.enrollment_id)}
                                                            disabled={regeneratingId === student.enrollment_id}
                                                            className="inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-lg text-xs font-medium text-slate-600 dark:text-slate-300 hover:bg-slate-100 dark:hover:bg-slate-800 border border-slate-200 dark:border-slate-700 transition-all cursor-pointer disabled:opacity-50"
                                                            title="নতুন অ্যাক্সেস কি জেনারেট করুন"
                                                        >
                                                            <RefreshCw className={`w-3.5 h-3.5 ${regeneratingId === student.enrollment_id ? 'animate-spin' : ''}`} />
                                                            <span>নতুন কি</span>
                                                        </button>
                                                    </td>
                                                </tr>
                                            );
                                        })}
                                    </tbody>
                                </table>
                            </div>
                        )}

                        {/* Pagination */}
                        {pagination.last_page > 1 && (
                            <div className="flex items-center justify-between px-6 py-4 border-t border-slate-200 dark:border-slate-800 bg-slate-50/50 dark:bg-slate-850/50 text-xs text-slate-500">
                                <div>
                                    পৃষ্ঠা {pagination.current_page} / {pagination.last_page} (মোট {pagination.total} জন)
                                </div>
                                <div className="flex items-center gap-2">
                                    <button
                                        type="button"
                                        disabled={pagination.current_page <= 1}
                                        onClick={() => fetchCourseStudents(selectedCourse.id, pagination.current_page - 1, studentSearch, statusFilter)}
                                        className="px-3 py-1.5 rounded-lg border border-slate-200 dark:border-slate-700 font-semibold disabled:opacity-40 cursor-pointer"
                                    >
                                        পূর্ববর্তী
                                    </button>
                                    <button
                                        type="button"
                                        disabled={pagination.current_page >= pagination.last_page}
                                        onClick={() => fetchCourseStudents(selectedCourse.id, pagination.current_page + 1, studentSearch, statusFilter)}
                                        className="px-3 py-1.5 rounded-lg border border-slate-200 dark:border-slate-700 font-semibold disabled:opacity-40 cursor-pointer"
                                    >
                                        পরবর্তী
                                    </button>
                                </div>
                            </div>
                        )}
                    </div>
                </div>
            ) : (
                /* VIEW 2: COURSES LIST & SEARCH */
                <div className="space-y-6">
                    {/* Courses Search Bar */}
                    <div className="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl p-4 shadow-xs flex flex-col sm:flex-row items-center justify-between gap-4">
                        <div className="relative w-full sm:w-96">
                            <Search className="absolute left-3.5 top-1/2 -translate-y-1/2 w-4 h-4 text-slate-400" />
                            <input
                                type="text"
                                value={courseSearch}
                                onChange={(e) => setCourseSearch(e.target.value)}
                                placeholder="কোর্সের নাম দিয়ে খুঁজুন..."
                                className="w-full pl-10 pr-4 py-2.5 rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-800/60 text-slate-900 dark:text-white text-sm placeholder:text-slate-400 focus:outline-hidden focus:ring-2 focus:ring-sky-500"
                            />
                        </div>

                        <div className="text-xs text-slate-500 dark:text-slate-400 font-semibold">
                            মোট কোর্স: <span className="text-slate-800 dark:text-slate-200 font-bold">{courses.length}</span> টি
                        </div>
                    </div>

                    {/* Courses Grid */}
                    {loadingCourses ? (
                        <div className="py-20 flex flex-col items-center justify-center text-slate-400 space-y-3">
                            <Loader2 className="w-8 h-8 animate-spin text-sky-500" />
                            <p className="text-sm font-semibold">কোর্স তালিকা লোড হচ্ছে...</p>
                        </div>
                    ) : courses.length === 0 ? (
                        <div className="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl py-20 text-center px-4">
                            <BookOpen className="w-12 h-12 text-slate-400 mx-auto mb-3" />
                            <h3 className="text-base font-bold text-slate-700 dark:text-slate-300">
                                কোনো কোর্স পাওয়া যায়নি
                            </h3>
                            <p className="text-xs text-slate-500 dark:text-slate-400 mt-1">
                                অন্য কোনো নাম লিখে আবার সার্চ করুন।
                            </p>
                        </div>
                    ) : (
                        <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-5">
                            {courses.map((course) => (
                                <div
                                    key={course.id}
                                    className="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl overflow-hidden shadow-xs hover:shadow-md hover:border-sky-300 dark:hover:border-sky-700 transition-all flex flex-col"
                                >
                                    {course.thumbnail ? (
                                        <div className="h-44 w-full bg-slate-100 dark:bg-slate-800 relative overflow-hidden">
                                            <img
                                                src={course.thumbnail}
                                                alt={course.title}
                                                className="w-full h-full object-cover"
                                            />
                                            <div className="absolute top-3 right-3 px-2.5 py-1 rounded-full bg-slate-900/80 backdrop-blur-xs text-white text-xs font-bold">
                                                {course.enrollments_count || 0} জন শিক্ষার্থী
                                            </div>
                                        </div>
                                    ) : (
                                        <div className="h-44 w-full bg-gradient-to-br from-sky-50 to-indigo-50 dark:from-slate-850 dark:to-indigo-950/40 flex items-center justify-center text-sky-500 relative">
                                            <BookOpen className="w-12 h-12 stroke-1" />
                                            <div className="absolute top-3 right-3 px-2.5 py-1 rounded-full bg-slate-900/80 backdrop-blur-xs text-white text-xs font-bold">
                                                {course.enrollments_count || 0} জন শিক্ষার্থী
                                            </div>
                                        </div>
                                    )}

                                    <div className="p-5 flex-1 flex flex-col justify-between space-y-4">
                                        <div>
                                            <h3 className="font-bold text-slate-900 dark:text-white text-base line-clamp-2">
                                                {course.title}
                                            </h3>
                                        </div>

                                        <button
                                            type="button"
                                            onClick={() => handleSelectCourse(course)}
                                            className="w-full py-2.5 px-4 rounded-xl bg-sky-600 hover:bg-sky-500 text-white font-bold text-xs flex items-center justify-center gap-2 transition-all cursor-pointer shadow-xs"
                                        >
                                            <KeyRound className="w-4 h-4" />
                                            <span>অ্যাক্সেস কি তালিকা দেখুন</span>
                                        </button>
                                    </div>
                                </div>
                            ))}
                        </div>
                    )}
                </div>
            )}

            {/* MODAL 1: QUICK ACCESS KEY VERIFICATION & SEARCH MODAL */}
            {showVerifyModal && verifyResult && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/60 backdrop-blur-xs p-4 overflow-y-auto">
                    <div className="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-3xl w-full max-w-lg shadow-2xl overflow-hidden animate-in fade-in zoom-in-95 duration-150 my-6">
                        {/* Header */}
                        <div className={`p-5 flex items-center justify-between text-white ${
                            !verifyResult.valid 
                                ? 'bg-rose-600' 
                                : verifyResult.enrollment?.is_used 
                                    ? 'bg-amber-600' 
                                    : 'bg-emerald-600'
                        }`}>
                            <div className="flex items-center gap-2.5">
                                {!verifyResult.valid ? (
                                    <AlertCircle className="w-6 h-6" />
                                ) : verifyResult.enrollment?.is_used ? (
                                    <Clock className="w-6 h-6" />
                                ) : (
                                    <CheckCircle2 className="w-6 h-6" />
                                )}
                                <div>
                                    <h3 className="font-bold text-base">
                                        {!verifyResult.valid 
                                            ? 'অকার্যকর কি (Invalid Key)' 
                                            : verifyResult.enrollment?.is_used 
                                                ? 'Already Used (ইতিমধ্যে ব্যবহৃত)' 
                                                : 'Available (ব্যবহারের জন্য প্রস্তুত)'}
                                    </h3>
                                    <p className="text-xs text-white/85">
                                        {!verifyResult.valid 
                                            ? 'কোনো ম্যাচ পাওয়া যায়নি' 
                                            : verifyResult.enrollment?.is_used 
                                                ? 'এই কি-টি ইতিমধ্যে একটি প্রোফাইলে ভেরিফাই হয়েছে' 
                                                : 'এই কি-টি বৈধ এবং এখনো ফ্রি রয়েছে'}
                                    </p>
                                </div>
                            </div>
                            <button
                                type="button"
                                onClick={() => setShowVerifyModal(false)}
                                className="p-1 rounded-lg hover:bg-white/20 transition-colors cursor-pointer"
                            >
                                <X className="w-5 h-5" />
                            </button>
                        </div>

                        <div className="p-6 space-y-4 max-h-[80vh] overflow-y-auto">
                            {!verifyResult.valid ? (
                                <div className="p-4 rounded-xl bg-rose-50 dark:bg-rose-950/40 border border-rose-200 dark:border-rose-800 text-rose-800 dark:text-rose-300 text-sm font-semibold">
                                    {verifyResult.message}
                                </div>
                            ) : verifyResult.enrollment && (
                                <div className="space-y-4">
                                    {/* Course Badge Card */}
                                    <div className="bg-sky-50 dark:bg-sky-950/50 rounded-2xl p-4 border border-sky-200 dark:border-sky-800 flex items-center gap-3">
                                        {verifyResult.enrollment.course.thumbnail ? (
                                            <img
                                                src={verifyResult.enrollment.course.thumbnail}
                                                alt={verifyResult.enrollment.course.title}
                                                className="w-14 h-12 object-cover rounded-xl shrink-0"
                                            />
                                        ) : (
                                            <div className="w-14 h-12 bg-sky-200 dark:bg-sky-900 rounded-xl flex items-center justify-center text-sky-700 dark:text-sky-300 shrink-0">
                                                <BookOpen className="w-6 h-6" />
                                            </div>
                                        )}
                                        <div className="min-w-0">
                                            <div className="text-[11px] font-bold text-sky-600 dark:text-sky-400 uppercase tracking-wider">
                                                কোর্সের নাম
                                            </div>
                                            <div className="font-bold text-slate-900 dark:text-white text-sm truncate">
                                                {verifyResult.enrollment.course.title}
                                            </div>
                                        </div>
                                    </div>

                                    {/* Student Info Card */}
                                    <div className="bg-slate-50 dark:bg-slate-800/60 rounded-2xl p-4 border border-slate-200 dark:border-slate-700 space-y-3">
                                        <div className="flex items-center justify-between border-b border-slate-200 dark:border-slate-700 pb-2">
                                            <span className="text-xs font-semibold text-slate-500">অ্যাক্সেস কি:</span>
                                            <span className="font-mono font-bold text-sky-600 dark:text-sky-400 text-sm">
                                                {verifyResult.enrollment.access_key}
                                            </span>
                                        </div>

                                        <div>
                                            <div className="text-xs text-slate-400">শিক্ষার্থীর নাম:</div>
                                            <div className="font-bold text-slate-900 dark:text-white text-base">
                                                {verifyResult.enrollment.user.name}
                                            </div>
                                            {verifyResult.enrollment.user.registration_number && (
                                                <div className="text-xs font-mono text-slate-500">
                                                    রেজিস্ট্রেশন: {verifyResult.enrollment.user.registration_number}
                                                </div>
                                            )}
                                        </div>

                                        <div className="grid grid-cols-2 gap-2 text-xs">
                                            <div>
                                                <span className="text-slate-400">মোবাইল: </span>
                                                <span className="font-semibold text-slate-700 dark:text-slate-300">
                                                    {verifyResult.enrollment.user.phone || '—'}
                                                </span>
                                            </div>
                                            <div>
                                                <span className="text-slate-400">ইমেইল: </span>
                                                <span className="font-semibold text-slate-700 dark:text-slate-300 truncate block">
                                                    {verifyResult.enrollment.user.email || '—'}
                                                </span>
                                            </div>
                                        </div>

                                        <div className="text-[11px] text-slate-500 border-t border-slate-200 dark:border-slate-700 pt-2">
                                            এনরোলমেন্ট তারিখ: {new Date(verifyResult.enrollment.enrolled_at).toLocaleDateString('bn-BD', {
                                                day: 'numeric',
                                                month: 'short',
                                                year: 'numeric'
                                            })}
                                        </div>
                                    </div>

                                    {/* CASE 1: ALREADY USED */}
                                    {verifyResult.enrollment.is_used ? (
                                        <div className="bg-amber-50 dark:bg-amber-950/40 rounded-2xl p-4 border border-amber-200 dark:border-amber-800 space-y-3">
                                            <div className="flex items-center gap-2 text-amber-800 dark:text-amber-300 font-bold text-xs uppercase tracking-wider">
                                                <AlertCircle className="w-4 h-4 text-amber-600" />
                                                <span>সংযুক্ত সোশ্যাল / ফেসবুক প্রোফাইল</span>
                                            </div>

                                            <div className="p-3 bg-white dark:bg-slate-900 rounded-xl border border-amber-200/80 dark:border-amber-900/60 flex items-center justify-between gap-2">
                                                <span className="text-xs font-mono text-slate-800 dark:text-slate-200 truncate select-all">
                                                    {verifyResult.enrollment.profile_link}
                                                </span>
                                                <div className="flex items-center gap-1 shrink-0">
                                                    <button
                                                        type="button"
                                                        onClick={() => handleCopyText(verifyResult.enrollment?.profile_link || '')}
                                                        className="p-1.5 rounded-lg text-slate-500 hover:text-sky-600 hover:bg-slate-100 dark:hover:bg-slate-800 transition-colors"
                                                        title="লিংক কপি করুন"
                                                    >
                                                        {copiedProfile ? <Check className="w-3.5 h-3.5 text-emerald-600" /> : <Copy className="w-3.5 h-3.5" />}
                                                    </button>
                                                    <a
                                                        href={verifyResult.enrollment.profile_link?.startsWith('http') ? verifyResult.enrollment.profile_link : `https://${verifyResult.enrollment.profile_link}`}
                                                        target="_blank"
                                                        rel="noopener noreferrer"
                                                        className="p-1.5 rounded-lg text-sky-600 hover:bg-sky-50 dark:hover:bg-sky-950/60 transition-colors"
                                                        title="প্রোফাইল ওপেন করুন"
                                                    >
                                                        <ExternalLink className="w-3.5 h-3.5" />
                                                    </a>
                                                </div>
                                            </div>

                                            {verifyResult.enrollment.verified_at && (
                                                <div className="text-[11px] text-amber-700 dark:text-amber-400">
                                                    ভেরিফিকেশনের তারিখ: {new Date(verifyResult.enrollment.verified_at).toLocaleString('bn-BD')}
                                                </div>
                                            )}

                                            <div className="pt-1 flex items-center justify-end">
                                                <button
                                                    type="button"
                                                    onClick={handleUnlinkProfileInModal}
                                                    disabled={modalLinking}
                                                    className="text-xs font-bold text-rose-600 hover:text-rose-700 dark:text-rose-400 hover:underline cursor-pointer disabled:opacity-50"
                                                >
                                                    {modalLinking ? 'বাতিল হচ্ছে...' : 'প্রোফাইল লিংক আনলিঙ্ক / বাতিল করুন'}
                                                </button>
                                            </div>
                                        </div>
                                    ) : (
                                        /* CASE 2: AVAILABLE - FORM TO LINK & VERIFY */
                                        <div className="bg-emerald-50 dark:bg-emerald-950/40 rounded-2xl p-4 border border-emerald-200 dark:border-emerald-800 space-y-3">
                                            <div className="flex items-center gap-2 text-emerald-800 dark:text-emerald-300 font-bold text-xs">
                                                <CheckCircle2 className="w-4 h-4 text-emerald-600" />
                                                <span>গ্রুপ রিকোয়েস্টের ফেসবুক/প্রোফাইল আইডি লিংক দিয়ে ভেরিফাই করুন:</span>
                                            </div>

                                            <form onSubmit={handleLinkProfileInModal} className="space-y-3">
                                                <div className="relative">
                                                    <Link2 className="absolute left-3.5 top-1/2 -translate-y-1/2 w-4 h-4 text-slate-400" />
                                                    <input
                                                        type="text"
                                                        value={modalProfileInput}
                                                        onChange={(e) => setModalProfileInput(e.target.value)}
                                                        placeholder="যেমন: https://www.facebook.com/username..."
                                                        className="w-full pl-10 pr-4 py-2.5 rounded-xl border border-emerald-300 dark:border-emerald-700 bg-white dark:bg-slate-900 text-slate-900 dark:text-white text-xs placeholder:text-slate-400 focus:outline-hidden focus:ring-2 focus:ring-emerald-500 font-mono"
                                                    />
                                                </div>

                                                <button
                                                    type="submit"
                                                    disabled={modalLinking || !modalProfileInput.trim()}
                                                    className="w-full py-2.5 rounded-xl bg-emerald-600 hover:bg-emerald-500 text-white font-bold text-xs flex items-center justify-center gap-2 shadow-md transition-all cursor-pointer disabled:opacity-50"
                                                >
                                                    {modalLinking ? (
                                                        <Loader2 className="w-4 h-4 animate-spin" />
                                                    ) : (
                                                        <Check className="w-4 h-4" />
                                                    )}
                                                    <span>ভেরিফাই ও প্রোফাইল যুক্ত করুন</span>
                                                </button>
                                            </form>
                                        </div>
                                    )}
                                </div>
                            )}

                            <button
                                type="button"
                                onClick={() => setShowVerifyModal(false)}
                                className="w-full py-2.5 rounded-xl bg-slate-100 hover:bg-slate-200 dark:bg-slate-800 dark:hover:bg-slate-700 text-slate-800 dark:text-slate-200 font-bold text-xs cursor-pointer transition-colors"
                            >
                                বন্ধ করুন
                            </button>
                        </div>
                    </div>
                </div>
            )}

            {/* MODAL 2: DEDICATED PROFILE LINK VIEW / EDIT / ADD MODAL */}
            {profileModalStudent && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/60 backdrop-blur-xs p-4">
                    <div className="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-3xl w-full max-w-md shadow-2xl overflow-hidden animate-in fade-in zoom-in-95 duration-150">
                        <div className="p-5 bg-sky-600 text-white flex items-center justify-between">
                            <div className="flex items-center gap-2">
                                <Link2 className="w-5 h-5" />
                                <h3 className="font-bold text-base">
                                    {profileModalStudent.profile_link ? 'প্রোফাইল লিংক ও ভেরিফিকেশন' : 'নতুন প্রোফাইল লিংক যুক্ত করুন'}
                                </h3>
                            </div>
                            <button
                                type="button"
                                onClick={() => setProfileModalStudent(null)}
                                className="p-1 rounded-lg hover:bg-white/20 transition-colors cursor-pointer"
                            >
                                <X className="w-5 h-5" />
                            </button>
                        </div>

                        <div className="p-6 space-y-4">
                            {/* Student Preview Info */}
                            <div className="p-3.5 bg-slate-50 dark:bg-slate-800/60 rounded-xl border border-slate-200 dark:border-slate-700 text-xs space-y-1">
                                <div className="font-bold text-slate-900 dark:text-white text-sm">
                                    {profileModalStudent.user.name}
                                </div>
                                <div className="text-slate-500 font-mono">
                                    অ্যাক্সেস কি: <span className="font-bold text-sky-600 dark:text-sky-400">{profileModalStudent.access_key}</span>
                                </div>
                                {profileModalStudent.user.phone && (
                                    <div className="text-slate-500">
                                        ফোন: {profileModalStudent.user.phone}
                                    </div>
                                )}
                            </div>

                            {/* Form */}
                            <form onSubmit={handleSaveProfile} className="space-y-4">
                                <div className="space-y-1.5">
                                    <label className="block text-xs font-bold text-slate-700 dark:text-slate-300">
                                        শিক্ষার্থীর ফেসবুক বা সোশ্যাল প্রোফাইল লিংক:
                                    </label>
                                    <div className="relative">
                                        <Link2 className="absolute left-3.5 top-1/2 -translate-y-1/2 w-4 h-4 text-slate-400" />
                                        <input
                                            type="text"
                                            value={profileLinkInput}
                                            onChange={(e) => setProfileLinkInput(e.target.value)}
                                            placeholder="https://facebook.com/username..."
                                            className="w-full pl-10 pr-4 py-2.5 rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-800/60 text-slate-900 dark:text-white text-xs font-mono focus:outline-hidden focus:ring-2 focus:ring-sky-500"
                                        />
                                    </div>
                                    <p className="text-[11px] text-slate-400">
                                        লিংক সংরক্ষণ করলে স্ট্যাটাস স্বয়ংক্রিয়ভাবে "Verified" হয়ে যাবে।
                                    </p>
                                </div>

                                <div className="flex items-center gap-2">
                                    <button
                                        type="submit"
                                        disabled={savingProfile || !profileLinkInput.trim()}
                                        className="flex-1 py-2.5 rounded-xl bg-sky-600 hover:bg-sky-500 text-white font-bold text-xs flex items-center justify-center gap-2 transition-all cursor-pointer disabled:opacity-50 shadow-xs"
                                    >
                                        {savingProfile ? (
                                            <Loader2 className="w-4 h-4 animate-spin" />
                                        ) : (
                                            <Check className="w-4 h-4" />
                                        )}
                                        <span>{profileModalStudent.profile_link ? 'আপডেট করুন' : 'সংরক্ষণ ও ভেরিফাই করুন'}</span>
                                    </button>

                                    {profileModalStudent.profile_link && (
                                        <button
                                            type="button"
                                            onClick={handleUnlinkProfile}
                                            disabled={savingProfile}
                                            className="px-3.5 py-2.5 rounded-xl bg-rose-50 hover:bg-rose-100 dark:bg-rose-950/40 text-rose-600 dark:text-rose-400 border border-rose-200 dark:border-rose-800 font-bold text-xs transition-colors cursor-pointer"
                                            title="প্রোফাইল লিংক মুছে ফেলুন"
                                        >
                                            <Trash2 className="w-4 h-4" />
                                        </button>
                                    )}
                                </div>
                            </form>
                        </div>
                    </div>
                </div>
            )}
        </div>
    );
};
