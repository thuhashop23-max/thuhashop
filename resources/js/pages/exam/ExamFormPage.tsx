import React, { useState, useEffect } from 'react';
import { useNavigate, useParams, Link } from 'react-router-dom';
import { useAuth } from '../../context/AuthContext';
import { apiClient } from '../../api/client';
import {
    ClipboardList,
    ArrowLeft,
    Save,
    BookOpen,
    Clock,
    Award,
    AlertCircle,
    CheckCircle2,
    Wrench,
    Loader2,
    GraduationCap,
    ShieldCheck,
    ShieldAlert
} from 'lucide-react';

export const ExamFormPage: React.FC = () => {
    const { id } = useParams<{ id?: string }>();
    const isEdit = Boolean(id);
    const { user } = useAuth();
    const navigate = useNavigate();

    const isTeacher = user?.role === 'teacher';
    const basePath = isTeacher ? '/teacher/exams' : '/admin/exams';

    const [loading, setLoading] = useState(isEdit);
    const [submitting, setSubmitting] = useState(false);
    const [attachedCourses, setAttachedCourses] = useState<any[]>([]);
    const [configuredPenaltyMarks, setConfiguredPenaltyMarks] = useState<number>(5);

    const [formData, setFormData] = useState({
        title: '',
        description: '',
        exam_type: 'practice' as 'practice' | 'live',
        total_marks: 100,
        pass_marks: 33,
        has_negative_marking: false,
        negative_marks: 0.25,
        enable_second_timer_deduction: false,
        duration_minutes: 30,
        status: 'published',
        start_time: '',
        end_time: '',
        one_attempt_only: false,
        require_phone_verification: false,
        randomize_questions: true,
        randomize_options: true,
        enforce_single_device: true,
        detect_tab_switching: true,
        max_tab_switches: 3,
        require_admin_verification: false,
    });

    const [error, setError] = useState<string | null>(null);

    useEffect(() => {
        apiClient.get('/exams/config')
            .then((res) => {
                if (res.data?.second_timer_penalty_marks !== undefined) {
                    setConfiguredPenaltyMarks(Number(res.data.second_timer_penalty_marks));
                }
            })
            .catch(() => {});
        if (isEdit) {
            fetchExamDetails();
        }
    }, [id]);

    const fetchExamDetails = async () => {
        try {
            setLoading(true);
            const res = await apiClient.get(`/exams/${id}`);
            const data = res.data;
            if (data.courses && Array.isArray(data.courses)) {
                setAttachedCourses(data.courses);
            } else if (data.course) {
                setAttachedCourses([data.course]);
            }
            setFormData({
                title: data.title || '',
                description: data.description || '',
                exam_type: data.exam_type || 'practice',
                total_marks: data.total_marks || 0,
                pass_marks: data.pass_marks || 0,
                has_negative_marking: Boolean(data.has_negative_marking),
                negative_marks: data.negative_marks || 0,
                enable_second_timer_deduction: Boolean(data.enable_second_timer_deduction),
                duration_minutes: data.duration_minutes || 30,
                status: data.status || 'published',
                start_time: data.start_time ? data.start_time.substring(0, 16) : '',
                end_time: data.end_time ? data.end_time.substring(0, 16) : '',
                one_attempt_only: data.one_attempt_only !== undefined ? Boolean(data.one_attempt_only) : (data.exam_type === 'live'),
                require_phone_verification: Boolean(data.require_phone_verification),
                randomize_questions: data.randomize_questions !== undefined ? Boolean(data.randomize_questions) : true,
                randomize_options: data.randomize_options !== undefined ? Boolean(data.randomize_options) : true,
                enforce_single_device: data.enforce_single_device !== undefined ? Boolean(data.enforce_single_device) : true,
                detect_tab_switching: data.detect_tab_switching !== undefined ? Boolean(data.detect_tab_switching) : true,
                max_tab_switches: data.max_tab_switches !== undefined ? Number(data.max_tab_switches) : 3,
                require_admin_verification: Boolean(data.require_admin_verification),
            });
        } catch (err: any) {
            setError(err.response?.data?.message || 'Failed to load exam details.');
        } finally {
            setLoading(false);
        }
    };

    const handleSubmit = async (e: React.FormEvent) => {
        e.preventDefault();
        setError(null);

        if (!formData.title.trim()) {
            setError('Please enter the exam title.');
            return;
        }

        try {
            setSubmitting(true);
            const payload = {
                ...formData,
                total_marks: Number(formData.total_marks),
                pass_marks: Number(formData.pass_marks),
                negative_marks: formData.has_negative_marking ? Number(formData.negative_marks) : 0,
                enable_second_timer_deduction: Boolean(formData.enable_second_timer_deduction),
                duration_minutes: Number(formData.duration_minutes),
                start_time: formData.start_time || null,
                end_time: formData.end_time || null,
                one_attempt_only: Boolean(formData.one_attempt_only),
                require_phone_verification: Boolean(formData.require_phone_verification),
                randomize_questions: Boolean(formData.randomize_questions),
                randomize_options: Boolean(formData.randomize_options),
                enforce_single_device: Boolean(formData.enforce_single_device),
                detect_tab_switching: Boolean(formData.detect_tab_switching),
                max_tab_switches: Math.max(0, Math.min(50, Number(formData.max_tab_switches) || 0)),
                require_admin_verification: Boolean(formData.require_admin_verification),
            };

            if (isEdit) {
                await apiClient.put(`/exams/${id}`, payload);
                navigate(basePath);
            } else {
                const res = await apiClient.post('/exams', payload);
                const newExamId = res.data.data.id;
                // Directly redirect to Exam Builder so teacher/admin can start adding questions right away!
                navigate(`${basePath}/${newExamId}/builder`);
            }
        } catch (err: any) {
            setError(err.response?.data?.message || 'Failed to save exam.');
        } finally {
            setSubmitting(false);
        }
    };

    if (loading) {
        return (
            <div className="p-16 flex flex-col items-center justify-center text-slate-400">
                <Loader2 className="w-8 h-8 animate-spin text-sky-500 mb-3" />
                <p className="text-sm">Loading exam information...</p>
            </div>
        );
    }

    return (
        <div className="p-6 max-w-4xl mx-auto space-y-6">
            {/* Top Bar */}
            <div className="flex items-center justify-between">
                <div className="flex items-center gap-3">
                    <Link
                        to={basePath}
                        className="p-2 rounded-xl border border-slate-200 dark:border-slate-800 hover:bg-slate-100 dark:hover:bg-slate-800 text-slate-500 transition-colors"
                    >
                        <ArrowLeft className="w-5 h-5" />
                    </Link>
                    <div>
                        <h1 className="text-2xl font-bold tracking-tight text-slate-900 dark:text-white flex items-center gap-2">
                            <ClipboardList className="w-6 h-6 text-sky-500" />
                            <span>{isEdit ? 'Edit Exam' : 'Create New Exam'}</span>
                        </h1>
                        <p className="text-xs text-slate-500 dark:text-slate-400 mt-0.5">
                            Configure basic exam information, duration, courses, and negative marking.
                        </p>
                    </div>
                </div>
            </div>

            {error && (
                <div className="p-4 rounded-xl bg-rose-50 dark:bg-rose-950/50 border border-rose-200 dark:border-rose-900 text-rose-700 dark:text-rose-300 text-sm flex items-center gap-3">
                    <AlertCircle className="w-5 h-5 shrink-0" />
                    <span>{error}</span>
                </div>
            )}

            {/* Form */}
            <form onSubmit={handleSubmit} className="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl p-6 shadow-sm space-y-6">
                {/* 1. Exam Title */}
                <div>
                    <label className="block text-sm font-semibold text-slate-900 dark:text-white mb-1.5">
                        Exam Title <span className="text-rose-500">*</span>
                    </label>
                    <input
                        type="text"
                        required
                        value={formData.title}
                        onChange={e => setFormData({ ...formData, title: e.target.value })}
                        placeholder="e.g. Physics Paper 1 - Chapter 2 Model Test"
                        className="w-full px-4 py-2.5 rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-800/60 text-slate-900 dark:text-white text-sm focus:outline-none focus:ring-2 focus:ring-sky-500"
                    />
                </div>

                {/* 2. Course Assignment Info Notice */}
                <div className="p-4 rounded-2xl bg-sky-50/80 dark:bg-sky-950/30 border border-sky-100 dark:border-sky-900/60 space-y-2">
                    <div className="flex items-start gap-3">
                        <GraduationCap className="w-5 h-5 text-sky-600 dark:text-sky-400 shrink-0 mt-0.5" />
                        <div className="space-y-1">
                            <h4 className="text-sm font-bold text-sky-900 dark:text-sky-200">
                                Course Assignment Guidelines
                            </h4>
                            <p className="text-xs text-sky-800/80 dark:text-sky-300/80 leading-relaxed">
                                You don't need to select a course while creating the exam. After creating the exam, you can attach it to one or multiple courses inside any course's <strong>Course Builder</strong> under the <strong>"Exams"</strong> tab.
                            </p>
                        </div>
                    </div>

                    {isEdit && attachedCourses.length > 0 && (
                        <div className="pt-2 border-t border-sky-100 dark:border-sky-900/40">
                            <p className="text-[11px] font-semibold text-slate-600 dark:text-slate-400 mb-1.5">
                                Currently Attached Courses ({attachedCourses.length}):
                            </p>
                            <div className="flex flex-wrap gap-1.5">
                                {attachedCourses.map((c: any) => (
                                    <span
                                        key={c.id}
                                        className="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg bg-white dark:bg-slate-800 text-sky-700 dark:text-sky-300 text-xs font-semibold shadow-xs border border-sky-200 dark:border-slate-700"
                                    >
                                        <BookOpen className="w-3.5 h-3.5 text-sky-500" />
                                        {c.title}
                                    </span>
                                ))}
                            </div>
                        </div>
                    )}
                </div>

                {/* Exam Type Selector (Practice Exam vs Live Exam) */}
                <div className="p-4 rounded-2xl bg-slate-50 dark:bg-slate-800/60 border border-slate-200 dark:border-slate-700 space-y-3">
                    <label className="block text-sm font-bold text-slate-900 dark:text-white">
                        পরীক্ষার ধরন
                    </label>
                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <label className={`p-3.5 rounded-xl border flex items-start gap-3 cursor-pointer transition-all ${
                            formData.exam_type === 'practice'
                                ? 'bg-sky-50/70 border-sky-500 text-sky-950 dark:bg-sky-950/40 dark:text-sky-200'
                                : 'border-slate-200 hover:bg-slate-100 dark:border-slate-700'
                        }`}>
                            <input
                                type="radio"
                                name="exam_type"
                                value="practice"
                                checked={formData.exam_type === 'practice'}
                                onChange={() => setFormData({ ...formData, exam_type: 'practice', one_attempt_only: false })}
                                className="mt-1 text-sky-600 focus:ring-sky-500"
                            />
                            <div>
                                <span className="text-sm font-bold block">📝 প্র্যাকটিস এক্সাম</span>
                                <span className="text-xs text-slate-500 dark:text-slate-400 mt-0.5 block">
                                    শিক্ষার্থীরা যেকোনো সময় অনুশীলনের অংশ হিসেবে এই পরীক্ষা দিতে পারবে।
                                </span>
                            </div>
                        </label>

                        <label className={`p-3.5 rounded-xl border flex items-start gap-3 cursor-pointer transition-all ${
                            formData.exam_type === 'live'
                                ? 'bg-amber-50/70 border-amber-500 text-amber-950 dark:bg-amber-950/40 dark:text-amber-200'
                                : 'border-slate-200 hover:bg-slate-100 dark:border-slate-700'
                        }`}>
                            <input
                                type="radio"
                                name="exam_type"
                                value="live"
                                checked={formData.exam_type === 'live'}
                                onChange={() => setFormData({ ...formData, exam_type: 'live', one_attempt_only: true })}
                                className="mt-1 text-amber-600 focus:ring-amber-500"
                            />
                            <div>
                                <span className="text-sm font-bold block">⏰ লাইভ এক্সাম</span>
                                <span className="text-xs text-slate-500 dark:text-slate-400 mt-0.5 block">
                                    নির্দিষ্ট সময়সীমার মধ্যে লাইভ চলবে। সময় শেষ হলে স্বয়ংক্রিয়ভাবে প্র্যাকটিস এক্সামে চলে যাবে।
                                </span>
                            </div>
                        </label>
                    </div>

                    {formData.exam_type === 'live' && (
                        <div className="pt-2 border-t border-slate-200 dark:border-slate-700 space-y-3">
                            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                <div>
                                    <label className="block text-xs font-bold text-slate-700 dark:text-slate-300 mb-1">
                                        লাইভ শুরুর সময় <span className="text-rose-500">*</span>
                                    </label>
                                    <input
                                        type="datetime-local"
                                        required={formData.exam_type === 'live'}
                                        value={formData.start_time}
                                        onChange={e => setFormData({ ...formData, start_time: e.target.value })}
                                        className="w-full px-3 py-2 bg-white dark:bg-slate-900 border border-slate-300 dark:border-slate-600 rounded-xl text-xs text-slate-900 dark:text-white"
                                    />
                                </div>
                                <div>
                                    <label className="block text-xs font-bold text-slate-700 dark:text-slate-300 mb-1">
                                        লাইভ শেষের সময় <span className="text-rose-500">*</span>
                                    </label>
                                    <input
                                        type="datetime-local"
                                        required={formData.exam_type === 'live'}
                                        value={formData.end_time}
                                        onChange={e => setFormData({ ...formData, end_time: e.target.value })}
                                        className="w-full px-3 py-2 bg-white dark:bg-slate-900 border border-slate-300 dark:border-slate-600 rounded-xl text-xs text-slate-900 dark:text-white"
                                    />
                                </div>
                            </div>
                            <p className="text-[11px] text-amber-700 dark:text-amber-400">
                                💡 নির্ধারিত শেষের সময় অতিক্রম করলে সিস্টেম স্বয়ংক্রিয়ভাবে এটিকে প্র্যাকটিস এক্সামে রূপান্তর করবে।
                            </p>
                        </div>
                    )}
                </div>

                {/* 3. Description / Instructions */}
                <div>
                    <label className="block text-sm font-semibold text-slate-900 dark:text-white mb-1.5">
                        Description & Instructions
                    </label>
                    <textarea
                        rows={3}
                        value={formData.description}
                        onChange={e => setFormData({ ...formData, description: e.target.value })}
                        placeholder="Write exam instructions and guidelines here..."
                        className="w-full px-4 py-2.5 rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-800/60 text-slate-900 dark:text-white text-sm focus:outline-none focus:ring-2 focus:ring-sky-500"
                    />
                </div>

                {/* 4. Marks & Duration Grid */}
                <div className="grid grid-cols-1 sm:grid-cols-3 gap-4 pt-2">
                    {/* Duration in Minutes */}
                    <div>
                        <label className="block text-sm font-semibold text-slate-900 dark:text-white mb-1.5 flex items-center gap-1.5">
                            <Clock className="w-4 h-4 text-sky-500" />
                            <span>Exam Duration (Minutes) <span className="text-rose-500">*</span></span>
                        </label>
                        <input
                            type="number"
                            min="1"
                            max="1440"
                            required
                            value={formData.duration_minutes}
                            onChange={e => setFormData({ ...formData, duration_minutes: Number(e.target.value) })}
                            className="w-full px-4 py-2.5 rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-800/60 text-slate-900 dark:text-white text-sm focus:outline-none focus:ring-2 focus:ring-sky-500"
                        />
                    </div>

                    {/* Total Marks */}
                    <div>
                        <label className="block text-sm font-semibold text-slate-900 dark:text-white mb-1.5 flex items-center gap-1.5">
                            <Award className="w-4 h-4 text-amber-500" />
                            <span>Total Marks</span>
                        </label>
                        <input
                            type="number"
                            min="0"
                            step="any"
                            value={formData.total_marks}
                            onChange={e => setFormData({ ...formData, total_marks: Number(e.target.value) })}
                            className="w-full px-4 py-2.5 rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-800/60 text-slate-900 dark:text-white text-sm focus:outline-none focus:ring-2 focus:ring-sky-500"
                        />
                        <p className="text-[11px] text-slate-400 mt-1">Will be automatically updated from the sum of question marks.</p>
                    </div>

                    {/* Pass Marks */}
                    <div>
                        <label className="block text-sm font-semibold text-slate-900 dark:text-white mb-1.5">
                            Pass Marks
                        </label>
                        <input
                            type="number"
                            min="0"
                            step="any"
                            value={formData.pass_marks}
                            onChange={e => setFormData({ ...formData, pass_marks: Number(e.target.value) })}
                            className="w-full px-4 py-2.5 rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-800/60 text-slate-900 dark:text-white text-sm focus:outline-none focus:ring-2 focus:ring-sky-500"
                        />
                    </div>
                </div>

                {/* 5. Negative Marking Configuration */}
                <div className="p-4 rounded-xl bg-slate-50 dark:bg-slate-800/40 border border-slate-200 dark:border-slate-800 space-y-3">
                    <div className="flex items-center justify-between">
                        <div>
                            <p className="text-sm font-semibold text-slate-900 dark:text-white">Negative Marking</p>
                            <p className="text-xs text-slate-500">Determine whether marks are deducted for incorrect answers.</p>
                        </div>
                        <label className="relative inline-flex items-center cursor-pointer">
                            <input
                                type="checkbox"
                                checked={formData.has_negative_marking}
                                onChange={e => setFormData({ ...formData, has_negative_marking: e.target.checked })}
                                className="sr-only peer"
                            />
                            <div className="w-11 h-6 bg-slate-300 peer-focus:outline-none rounded-full peer dark:bg-slate-700 peer-checked:after:translate-x-full peer-checked:after:border-white after:content-[''] after:absolute after:top-[2px] after:left-[2px] after:bg-white after:border-slate-300 after:border after:rounded-full after:h-5 after:w-5 after:transition-all peer-checked:bg-rose-600"></div>
                        </label>
                    </div>

                    {formData.has_negative_marking && (
                        <div className="pt-2 border-t border-slate-200 dark:border-slate-700/60 flex items-center gap-3">
                            <label className="text-xs font-medium text-slate-700 dark:text-slate-300 whitespace-nowrap">
                                Deduction per incorrect answer:
                            </label>
                            <input
                                type="number"
                                min="0"
                                step="0.05"
                                value={formData.negative_marks}
                                onChange={e => setFormData({ ...formData, negative_marks: Number(e.target.value) })}
                                className="w-32 px-3 py-1.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-900 text-sm focus:outline-none focus:ring-2 focus:ring-rose-500 text-slate-900 dark:text-white"
                                placeholder="0.25"
                            />
                            <span className="text-xs text-slate-400">(e.g. 0.25 or 0.50)</span>
                        </div>
                    )}

                    <div className="pt-3 border-t border-slate-200 dark:border-slate-700/60 flex items-center justify-between gap-4">
                        <div>
                            <p className="text-sm font-semibold text-slate-900 dark:text-white">
                                ২য় বার পরীক্ষার্থীদের জন্য নম্বর কাটুন
                            </p>
                            <p className="text-xs text-slate-500">
                                এটি চালু থাকলে পরীক্ষা শুরুর আগে শিক্ষার্থী 1st Timer নাকি 2nd Timer তা সিলেক্ট করবে এবং 2nd Timer হলে{' '}
                                <strong className="text-rose-600">{configuredPenaltyMarks}</strong> নম্বর কাটা হবে।{' '}
                                <Link to={`${basePath}/config`} className="text-sky-600 hover:underline font-semibold">
                                    Config পরিবর্তন করুন
                                </Link>
                            </p>
                        </div>
                        <label className="relative inline-flex items-center cursor-pointer shrink-0">
                            <input
                                type="checkbox"
                                checked={formData.enable_second_timer_deduction}
                                onChange={e => setFormData({ ...formData, enable_second_timer_deduction: e.target.checked })}
                                className="sr-only peer"
                            />
                            <div className="w-11 h-6 bg-slate-300 peer-focus:outline-none rounded-full peer dark:bg-slate-700 peer-checked:after:translate-x-full peer-checked:after:border-white after:content-[''] after:absolute after:top-[2px] after:left-[2px] after:bg-white after:border-slate-300 after:border after:rounded-full after:h-5 after:w-5 after:transition-all peer-checked:bg-rose-600"></div>
                        </label>
                    </div>
                </div>

                {/* 6. Anti-Cheating & Proctoring Security Controls */}
                <div className="p-5 rounded-2xl bg-gradient-to-br from-slate-50 via-sky-50/40 to-amber-50/40 dark:from-slate-800/60 dark:via-slate-800/40 dark:to-slate-900 border border-sky-200/80 dark:border-slate-700 space-y-4">
                    <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-3 pb-3 border-b border-slate-200 dark:border-slate-700">
                        <div className="flex items-start gap-2.5">
                            <ShieldCheck className="w-5 h-5 text-sky-600 shrink-0 mt-0.5" />
                            <div>
                                <h3 className="text-sm font-black text-slate-900 dark:text-white">
                                    পরীক্ষায় অসদুপায় প্রতিরোধ ও নিরাপত্তা (Anti-Cheating &amp; Proctoring)
                                </h3>
                                <p className="text-[11px] text-slate-500 dark:text-slate-400 mt-0.5">
                                    Server-side Timer, Auto Submission এবং Suspicious Activity Log সব পরীক্ষায় স্বয়ংক্রিয়ভাবে সক্রিয় থাকে।
                                </p>
                            </div>
                        </div>

                        <button
                            type="button"
                            onClick={() => setFormData({
                                ...formData,
                                one_attempt_only: true,
                                require_phone_verification: true,
                                randomize_questions: true,
                                randomize_options: true,
                                enforce_single_device: true,
                                detect_tab_switching: true,
                                max_tab_switches: 3,
                                require_admin_verification: true,
                            })}
                            className="px-3.5 py-2 rounded-xl bg-amber-500 hover:bg-amber-600 text-white text-xs font-bold shadow-xs cursor-pointer self-start sm:self-auto shrink-0"
                        >
                            🏆 Prize Exam Strict Mode (সব অন)
                        </button>
                    </div>

                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-3 text-xs">
                        <label className="flex items-start gap-2.5 p-3 rounded-xl bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700 cursor-pointer">
                            <input
                                type="checkbox"
                                checked={formData.one_attempt_only}
                                onChange={e => setFormData({ ...formData, one_attempt_only: e.target.checked })}
                                className="mt-0.5 w-4 h-4 accent-sky-600 rounded"
                            />
                            <div>
                                <div className="font-bold text-slate-900 dark:text-white">One Account, One Attempt</div>
                                <div className="text-[11px] text-slate-500">একটি অ্যাকাউন্ট থেকে মাত্র একবার পরীক্ষা দেওয়া যাবে (Practice Exam-এ Retake অনুমতির জন্য এটি Off রাখুন)।</div>
                            </div>
                        </label>

                        <label className="flex items-start gap-2.5 p-3 rounded-xl bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700 cursor-pointer">
                            <input
                                type="checkbox"
                                checked={formData.require_phone_verification}
                                onChange={e => setFormData({ ...formData, require_phone_verification: e.target.checked })}
                                className="mt-0.5 w-4 h-4 accent-emerald-600 rounded"
                            />
                            <div>
                                <div className="font-bold text-slate-900 dark:text-white">Mobile Number Verification (OTP)</div>
                                <div className="text-[11px] text-slate-500">মোবাইল নম্বর OTP দিয়ে যাচাই না করলে পরীক্ষায় ঢুকতে পারবে না।</div>
                            </div>
                        </label>

                        <label className="flex items-start gap-2.5 p-3 rounded-xl bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700 cursor-pointer">
                            <input
                                type="checkbox"
                                checked={formData.randomize_questions}
                                onChange={e => setFormData({ ...formData, randomize_questions: e.target.checked })}
                                className="mt-0.5 w-4 h-4 accent-sky-600 rounded"
                            />
                            <div>
                                <div className="font-bold text-slate-900 dark:text-white">Question Randomization</div>
                                <div className="text-[11px] text-slate-500">প্রতিটি শিক্ষার্থীর জন্য প্রশ্নের ক্রম ভিন্ন ভিন্ন হবে।</div>
                            </div>
                        </label>

                        <label className="flex items-start gap-2.5 p-3 rounded-xl bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700 cursor-pointer">
                            <input
                                type="checkbox"
                                checked={formData.randomize_options}
                                onChange={e => setFormData({ ...formData, randomize_options: e.target.checked })}
                                className="mt-0.5 w-4 h-4 accent-sky-600 rounded"
                            />
                            <div>
                                <div className="font-bold text-slate-900 dark:text-white">Option Randomization</div>
                                <div className="text-[11px] text-slate-500">MCQ অপশনগুলোর (A/B/C/D) ক্রম এলোমেলো করে দেখাবে।</div>
                            </div>
                        </label>

                        <label className="flex items-start gap-2.5 p-3 rounded-xl bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700 cursor-pointer">
                            <input
                                type="checkbox"
                                checked={formData.enforce_single_device}
                                onChange={e => setFormData({ ...formData, enforce_single_device: e.target.checked })}
                                className="mt-0.5 w-4 h-4 accent-rose-600 rounded"
                            />
                            <div>
                                <div className="font-bold text-slate-900 dark:text-white">Multiple Device Login Restriction</div>
                                <div className="text-[11px] text-slate-500">পরীক্ষা চলাকালে অন্য ডিভাইস থেকে লগইন করলে লগআউট ও ফ্ল্যাগ করবে।</div>
                            </div>
                        </label>

                        <label className="flex items-start gap-2.5 p-3 rounded-xl bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700 cursor-pointer">
                            <input
                                type="checkbox"
                                checked={formData.require_admin_verification}
                                onChange={e => setFormData({ ...formData, require_admin_verification: e.target.checked })}
                                className="mt-0.5 w-4 h-4 accent-purple-600 rounded"
                            />
                            <div>
                                <div className="font-bold text-slate-900 dark:text-white">Admin Result Verification</div>
                                <div className="text-[11px] text-slate-500">অ্যাডমিন যাচাই করে অনুমোদন না করা পর্যন্ত ফলাফল Pending থাকবে।</div>
                            </div>
                        </label>
                    </div>

                    <div className="p-3.5 rounded-xl bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700 flex flex-col sm:flex-row sm:items-center justify-between gap-3 text-xs">
                        <label className="flex items-start gap-2.5 cursor-pointer">
                            <input
                                type="checkbox"
                                checked={formData.detect_tab_switching}
                                onChange={e => setFormData({ ...formData, detect_tab_switching: e.target.checked })}
                                className="mt-0.5 w-4 h-4 accent-amber-600 rounded"
                            />
                            <div>
                                <div className="font-bold text-slate-900 dark:text-white flex items-center gap-1.5">
                                    <ShieldAlert className="w-3.5 h-3.5 text-amber-500" />
                                    <span>Tab Switching &amp; Copy/Paste Detection</span>
                                </div>
                                <div className="text-[11px] text-slate-500">ট্যাব পরিবর্তন, কপি-পেস্ট বা DevTools খুললে লগ করবে ও সীমা অতিক্রম করলে অটো সাবমিট হবে।</div>
                            </div>
                        </label>

                        {formData.detect_tab_switching && (
                            <div className="flex items-center gap-2 shrink-0">
                                <span className="text-[11px] font-bold text-slate-600 dark:text-slate-300">Max Switches:</span>
                                <input
                                    type="number"
                                    min={0}
                                    max={50}
                                    value={formData.max_tab_switches}
                                    onChange={e => setFormData({ ...formData, max_tab_switches: Number(e.target.value) })}
                                    className="w-20 px-2.5 py-1.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-800 text-xs font-bold text-center text-slate-900 dark:text-white"
                                />
                                <span className="text-[10px] text-slate-400">(0 = শুধু লগ)</span>
                            </div>
                        )}
                    </div>
                </div>

                {/* 7. Status */}
                <div>
                    <label className="block text-sm font-semibold text-slate-900 dark:text-white mb-1.5">
                        Exam Status
                    </label>
                    <div className="flex gap-4">
                        <label className="flex items-center gap-2 text-sm text-slate-800 dark:text-slate-200 cursor-pointer">
                            <input
                                type="radio"
                                name="status"
                                value="published"
                                checked={formData.status === 'published'}
                                onChange={e => setFormData({ ...formData, status: e.target.value })}
                                className="text-sky-600 focus:ring-sky-500"
                            />
                            <span>Published (Visible to enrolled students)</span>
                        </label>
                        <label className="flex items-center gap-2 text-sm text-slate-800 dark:text-slate-200 cursor-pointer">
                            <input
                                type="radio"
                                name="status"
                                value="draft"
                                checked={formData.status === 'draft'}
                                onChange={e => setFormData({ ...formData, status: e.target.value })}
                                className="text-sky-600 focus:ring-sky-500"
                            />
                            <span>Draft (Saved as draft)</span>
                        </label>
                    </div>
                </div>

                {/* Submit Buttons */}
                <div className="pt-4 border-t border-slate-200 dark:border-slate-800 flex items-center justify-end gap-3">
                    <Link
                        to={basePath}
                        className="px-5 py-2.5 rounded-xl border border-slate-200 dark:border-slate-700 text-slate-600 dark:text-slate-300 text-sm font-medium hover:bg-slate-50 dark:hover:bg-slate-800"
                    >
                        Cancel
                    </Link>
                    <button
                        type="submit"
                        disabled={submitting}
                        className="inline-flex items-center gap-2 px-6 py-2.5 rounded-xl bg-sky-600 hover:bg-sky-500 text-white font-medium shadow-md shadow-sky-600/20 text-sm disabled:opacity-50 transition-all"
                    >
                        {submitting ? (
                            <>
                                <Loader2 className="w-4 h-4 animate-spin" />
                                <span>Saving...</span>
                            </>
                        ) : (
                            <>
                                {isEdit ? <Save className="w-4 h-4" /> : <Wrench className="w-4 h-4" />}
                                <span>{isEdit ? 'Save Changes' : 'Save & Open Exam Builder'}</span>
                            </>
                        )}
                    </button>
                </div>
            </form>
        </div>
    );
};

