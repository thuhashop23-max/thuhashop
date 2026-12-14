import React, { useState, useEffect } from 'react';
import { useParams, Link } from 'react-router-dom';
import { useAuth } from '../../context/AuthContext';
import { apiClient } from '../../api/client';
import { Exam, ExamSubmission } from '../../types';
import { MathView } from '../../components/shared/MathView';
import { KhataEvaluationCanvasModal, KhataAnnotationResult } from '../../components/exam/KhataEvaluationCanvasModal';
import {
    FileText,
    ArrowLeft,
    Search,
    Award,
    CheckCircle2,
    XCircle,
    Clock,
    AlertCircle,
    User as UserIcon,
    ExternalLink,
    Save,
    X,
    Eye,
    Loader2,
    HelpCircle,
    Download,
    Pen,
    Sparkles,
    Flame,
    Timer,
    ShieldCheck,
    ShieldAlert,
    Ban,
    Activity
} from 'lucide-react';

const formatDuration = (seconds?: number | null): string => {
    if (seconds === null || seconds === undefined || isNaN(seconds)) return '—';
    const total = Math.max(0, Math.floor(seconds));
    const hrs = Math.floor(total / 3600);
    const mins = Math.floor((total % 3600) / 60);
    const secs = total % 60;
    if (hrs > 0) return `${hrs}h ${mins}m ${secs}s`;
    if (mins > 0) return `${mins}m ${secs}s`;
    return `${secs}s`;
};

export const ExamSubmissionsPage: React.FC = () => {
    const { id } = useParams<{ id: string }>();
    const { user } = useAuth();

    const isTeacher = user?.role === 'teacher';
    const basePath = isTeacher ? '/teacher/exams' : '/admin/exams';

    const [exam, setExam] = useState<Exam | null>(null);
    const [submissions, setSubmissions] = useState<ExamSubmission[]>([]);
    const [stats, setStats] = useState<any>(null);
    const [loading, setLoading] = useState(true);
    const [search, setSearch] = useState('');
    const [statusFilter, setStatusFilter] = useState('');
    const [verificationFilter, setVerificationFilter] = useState('');
    const [flaggedOnly, setFlaggedOnly] = useState(false);
    const [bulkVerifying, setBulkVerifying] = useState(false);
    const [verifying, setVerifying] = useState(false);
    const [verificationNotes, setVerificationNotes] = useState('');
    const [page, setPage] = useState(1);
    const [totalPages, setTotalPages] = useState(1);

    // Evaluation modal state
    const [evalModalOpen, setEvalModalOpen] = useState(false);
    const [selectedSubmission, setSelectedSubmission] = useState<ExamSubmission | null>(null);
    const [submissionDetailsLoading, setSubmissionDetailsLoading] = useState(false);
    const [evaluating, setEvaluating] = useState(false);

    // Grading inputs: answerId -> { marks: number, feedback: string }
    const [gradingState, setGradingState] = useState<Record<number, { marks: number; feedback: string }>>({});
    const [overallNotes, setOverallNotes] = useState('');

    // Full screen image preview modal
    const [previewImage, setPreviewImage] = useState<string | null>(null);

    // Digital Khata Evaluation Canvas Modal state
    const [canvasModalOpen, setCanvasModalOpen] = useState(false);
    const [evaluatingAttachment, setEvaluatingAttachment] = useState<{
        answerId: number;
        attachmentIndex: number;
        imageUrl: string;
        questionText?: string;
        maxMarks?: number;
        initialMarks?: number;
        initialFeedback?: string;
        pageNumber?: number;
        totalPages?: number;
    } | null>(null);

    const handleOpenCanvas = (
        ans: any,
        fIdx: number,
        file: any,
        q: any
    ) => {
        const gradeData = gradingState[ans.id] || { marks: ans.marks_obtained, feedback: '' };
        setEvaluatingAttachment({
            answerId: ans.id,
            attachmentIndex: fIdx,
            imageUrl: file.evaluated_url || file.url,
            questionText: q.question_text,
            maxMarks: q.marks,
            initialMarks: gradeData.marks,
            initialFeedback: gradeData.feedback || ans.teacher_feedback || '',
            pageNumber: fIdx + 1,
            totalPages: ans.attachments?.length || 1,
        });
        setCanvasModalOpen(true);
    };

    const handleSaveCanvas = async (result: KhataAnnotationResult) => {
        if (!evaluatingAttachment || !selectedSubmission) return;

        try {
            const formData = new FormData();
            formData.append(
                'file',
                result.annotatedBlob,
                `evaluated_ans_${evaluatingAttachment.answerId}_p${evaluatingAttachment.pageNumber}.png`
            );

            const uploadRes = await apiClient.post('/exams/upload-attachment', formData, {
                headers: { 'Content-Type': 'multipart/form-data' },
            });

            const evaluatedUrl = uploadRes.data.url;

            // Prepare next answers array
            const currentAnswers = selectedSubmission.answers || [];
            const nextAnswers = currentAnswers.map(ans => {
                if (ans.id === evaluatingAttachment.answerId) {
                    const nextAttachments = [...(ans.attachments || [])];
                    if (nextAttachments[evaluatingAttachment.attachmentIndex]) {
                        nextAttachments[evaluatingAttachment.attachmentIndex] = {
                            ...nextAttachments[evaluatingAttachment.attachmentIndex],
                            evaluated_url: evaluatedUrl,
                        };
                    }
                    return {
                        ...ans,
                        attachments: nextAttachments,
                        marks_obtained: result.marks !== undefined ? result.marks : ans.marks_obtained,
                        teacher_feedback: result.feedback !== undefined ? result.feedback : ans.teacher_feedback,
                    };
                }
                return ans;
            });

            // Update selectedSubmission state
            setSelectedSubmission(prev => prev ? { ...prev, answers: nextAnswers } : null);

            // Update gradingState
            const newGrading = {
                ...gradingState,
                [evaluatingAttachment.answerId]: {
                    marks: result.marks !== undefined ? result.marks : (gradingState[evaluatingAttachment.answerId]?.marks || 0),
                    feedback: result.feedback !== undefined ? result.feedback : (gradingState[evaluatingAttachment.answerId]?.feedback || ''),
                },
            };
            setGradingState(newGrading);

            // Persist directly to backend database
            const evaluationsPayload = nextAnswers.map(ans => ({
                answer_id: ans.id,
                marks_obtained: newGrading[ans.id]?.marks ?? ans.marks_obtained ?? 0,
                feedback: newGrading[ans.id]?.feedback ?? ans.teacher_feedback ?? '',
                attachments: ans.attachments || [],
            }));

            await apiClient.post(`/exams/${id}/submissions/${selectedSubmission.id}/evaluate`, {
                evaluation_notes: overallNotes,
                evaluations: evaluationsPayload,
            });

            setCanvasModalOpen(false);
            setEvaluatingAttachment(null);
            fetchSubmissions();
            alert('খাতা মূল্যায়ন ও দাগানো সফলভাবে সংরক্ষিত হয়েছে!');
        } catch (err: any) {
            console.error('Failed to upload evaluated attachment', err);
            const msg = err.response?.data?.message || err.message || 'মূল্যায়িত খাতা আপলোড করতে সমস্যা হয়েছে।';
            alert(`মূল্যায়িত খাতা সংরক্ষণ করতে সমস্যা হয়েছে: ${msg}`);
        }
    };

    useEffect(() => {
        fetchSubmissions();
    }, [id, search, statusFilter, verificationFilter, flaggedOnly, page]);

    const fetchSubmissions = async () => {
        try {
            setLoading(true);
            const params: any = { page };
            if (search) params.search = search;
            if (statusFilter) params.status = statusFilter;
            if (verificationFilter) params.verification_status = verificationFilter;
            if (flaggedOnly) params.flagged_only = 1;

            const res = await apiClient.get(`/exams/${id}/submissions`, { params });
            setExam(res.data.exam);
            setSubmissions(res.data.submissions.data || []);
            setTotalPages(res.data.submissions.last_page || 1);
            setStats(res.data.stats || {});
        } catch (err) {
            console.error('Failed to load submissions', err);
        } finally {
            setLoading(false);
        }
    };

    const handleVerifySubmission = async (status: 'verified' | 'flagged' | 'disqualified' | 'pending') => {
        if (!selectedSubmission) return;
        if (status === 'disqualified' && !window.confirm('আপনি কি নিশ্চিতভাবে এই শিক্ষার্থীর ফলাফল বাতিল (Disqualify) করতে চান? এটি মেধাতালিকা থেকে বাদ যাবে।')) {
            return;
        }
        try {
            setVerifying(true);
            const { data } = await apiClient.post(`/exams/${id}/submissions/${selectedSubmission.id}/verify`, {
                verification_status: status,
                verification_notes: verificationNotes.trim() || null,
            });
            setSelectedSubmission(prev => prev ? { ...prev, ...data.submission } : data.submission);
            fetchSubmissions();
            alert(data.message);
        } catch (err: any) {
            alert(err.response?.data?.message || 'Failed to update verification status.');
        } finally {
            setVerifying(false);
        }
    };

    const handleBulkVerifyClean = async () => {
        if (!window.confirm('সকল সন্দেহমুক্ত (non-flagged) Pending ফলাফল এক ক্লিকে Verified করতে চান?')) return;
        try {
            setBulkVerifying(true);
            const { data } = await apiClient.post(`/exams/${id}/submissions/bulk-verify`);
            alert(data.message);
            fetchSubmissions();
        } catch (err: any) {
            alert(err.response?.data?.message || 'Bulk verification failed.');
        } finally {
            setBulkVerifying(false);
        }
    };

    const openEvaluationModal = async (sub: ExamSubmission) => {
        try {
            setSubmissionDetailsLoading(true);
            setEvalModalOpen(true);
            const res = await apiClient.get(`/exams/${id}/submissions/${sub.id}`);
            const fullSub: ExamSubmission = res.data.submission;
            setSelectedSubmission(fullSub);
            setOverallNotes(fullSub.evaluation_notes || '');
            setVerificationNotes(fullSub.verification_notes || '');

            // Initialize grading state from existing answers
            const initialGrading: Record<number, { marks: number; feedback: string }> = {};
            (fullSub.answers || []).forEach(ans => {
                initialGrading[ans.id] = {
                    marks: ans.marks_obtained || 0,
                    feedback: ans.teacher_feedback || '',
                };
            });
            setGradingState(initialGrading);
        } catch (err: any) {
            alert('Failed to load submission data.');
            setEvalModalOpen(false);
        } finally {
            setSubmissionDetailsLoading(false);
        }
    };

    const handleGradeSubmit = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!selectedSubmission) return;

        try {
            setEvaluating(true);
            const evaluations = Object.entries(gradingState).map(([ansId, data]) => {
                const answerObj = selectedSubmission.answers?.find(a => a.id === Number(ansId));
                return {
                    answer_id: Number(ansId),
                    marks_obtained: Number(data.marks),
                    feedback: data.feedback,
                    attachments: answerObj?.attachments || [],
                };
            });

            const res = await apiClient.post(`/exams/${id}/submissions/${selectedSubmission.id}/evaluate`, {
                evaluation_notes: overallNotes,
                evaluations,
            });

            // Update in list
            setSubmissions(prev => prev.map(s => s.id === selectedSubmission.id ? res.data.submission : s));
            setEvalModalOpen(false);
            fetchSubmissions(); // refresh rankings
        } catch (err: any) {
            alert(err.response?.data?.message || 'Failed to save evaluation.');
        } finally {
            setEvaluating(false);
        }
    };

    return (
        <div className="p-6 max-w-7xl mx-auto space-y-6">
            {/* Header */}
            <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4 pb-4 border-b border-slate-200 dark:border-slate-800">
                <div className="flex items-center gap-3">
                    <Link
                        to={basePath}
                        className="p-2 rounded-xl border border-slate-200 dark:border-slate-800 hover:bg-slate-100 dark:hover:bg-slate-800 text-slate-500 transition-colors"
                    >
                        <ArrowLeft className="w-5 h-5" />
                    </Link>
                    <div>
                        <div className="flex items-center gap-2">
                            <h1 className="text-xl font-bold text-slate-900 dark:text-white">
                                {exam?.title} - Submissions & Merit List
                            </h1>
                        </div>
                        <p className="text-xs text-slate-500 dark:text-slate-400 mt-0.5">
                            {exam?.course ? `Course: ${exam.course.title} • ` : ''}
                            Total Marks: {exam?.total_marks} • Candidates: {stats?.total_submissions || 0}
                        </p>
                    </div>
                </div>

                <div className="flex items-center gap-2 flex-wrap">
                    {(stats?.pending_verification_count ?? 0) > 0 && (
                        <button
                            type="button"
                            onClick={handleBulkVerifyClean}
                            disabled={bulkVerifying}
                            className="px-4 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold inline-flex items-center gap-1.5 shadow-xs cursor-pointer disabled:opacity-50"
                        >
                            {bulkVerifying ? <Loader2 className="w-3.5 h-3.5 animate-spin" /> : <ShieldCheck className="w-4 h-4" />}
                            <span>Verify All Clean ({stats.pending_verification_count})</span>
                        </button>
                    )}
                    <Link
                        to={`${basePath}/${id}/builder`}
                        className="px-4 py-2 rounded-xl bg-sky-50 dark:bg-sky-950 text-sky-600 dark:text-sky-300 hover:bg-sky-100 text-xs font-semibold border border-sky-200 dark:border-sky-800"
                    >
                        Exam Builder
                    </Link>
                </div>
            </div>

            {/* Quick Stats Cards */}
            <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-3">
                <div className="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl p-4 shadow-sm">
                    <p className="text-xs text-slate-500">Total Candidates</p>
                    <p className="text-2xl font-bold text-slate-900 dark:text-white mt-1">
                        {stats?.total_submissions || 0}
                    </p>
                </div>
                <div className="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl p-4 shadow-sm">
                    <p className="text-xs text-slate-500">Highest Net Score</p>
                    <p className="text-2xl font-bold text-purple-600 dark:text-purple-400 mt-1">
                        {stats?.highest_marks || 0}
                    </p>
                </div>
                <div className="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl p-4 shadow-sm">
                    <p className="text-xs text-slate-500">Admin Verified</p>
                    <p className="text-2xl font-bold text-emerald-600 dark:text-emerald-400 mt-1">
                        {stats?.verified_count || 0}
                    </p>
                </div>
                <div className="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl p-4 shadow-sm">
                    <p className="text-xs text-slate-500">Pending Verify</p>
                    <p className="text-2xl font-bold text-amber-500 mt-1">
                        {stats?.pending_verification_count || 0}
                    </p>
                </div>
                <div className="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl p-4 shadow-sm">
                    <p className="text-xs text-slate-500">Flagged Suspicious</p>
                    <p className="text-2xl font-bold text-orange-600 dark:text-orange-400 mt-1">
                        {stats?.flagged_count || 0}
                    </p>
                </div>
                <div className="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl p-4 shadow-sm">
                    <p className="text-xs text-slate-500">Disqualified</p>
                    <p className="text-2xl font-bold text-rose-600 dark:text-rose-400 mt-1">
                        {stats?.disqualified_count || 0}
                    </p>
                </div>
            </div>

            {/* 4-Step Merit Ranking Policy Info Card */}
            <div className="bg-gradient-to-r from-indigo-50/80 via-sky-50/70 to-amber-50/60 dark:from-slate-900 dark:via-slate-900 dark:to-slate-900 border border-sky-200/80 dark:border-slate-800 rounded-2xl p-4 shadow-xs">
                <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-2 mb-3">
                    <div className="flex items-center gap-2 text-xs font-black text-slate-900 dark:text-white">
                        <Award className="w-4 h-4 text-amber-500" />
                        <span>মেধাক্রম নির্ধারণের পদ্ধতি (4-Step Merit Ranking Policy)</span>
                    </div>
                    <span className="text-[11px] font-bold px-2.5 py-0.5 rounded-full bg-amber-100 dark:bg-amber-950/60 text-amber-800 dark:text-amber-300 border border-amber-200 dark:border-amber-800 self-start sm:self-auto">
                        Predefined Advanced Questions: {stats?.advanced_questions_count ?? 0} / 20
                    </span>
                </div>
                <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-2.5 text-[11px]">
                    <div className="bg-white/80 dark:bg-slate-800/70 rounded-xl p-2.5 border border-slate-200/70 dark:border-slate-700/70">
                        <div className="font-black text-sky-700 dark:text-sky-400">01. Highest Net Score</div>
                        <div className="text-slate-600 dark:text-slate-400 mt-0.5">নেগেটিভ মার্কিংয়ের পর সর্বোচ্চ নম্বরপ্রাপ্ত ব্যক্তি এগিয়ে থাকবেন।</div>
                    </div>
                    <div className="bg-white/80 dark:bg-slate-800/70 rounded-xl p-2.5 border border-slate-200/70 dark:border-slate-700/70">
                        <div className="font-black text-emerald-700 dark:text-emerald-400">02. Highest Correct Answers</div>
                        <div className="text-slate-600 dark:text-slate-400 mt-0.5">নম্বর সমান হলে যিনি বেশি সঠিক উত্তর দিয়েছেন তিনি এগিয়ে থাকবেন।</div>
                    </div>
                    <div className="bg-white/80 dark:bg-slate-800/70 rounded-xl p-2.5 border border-slate-200/70 dark:border-slate-700/70">
                        <div className="font-black text-amber-700 dark:text-amber-400">03. Advanced Questions Correct</div>
                        <div className="text-slate-600 dark:text-slate-400 mt-0.5">এরপরও সমান হলে ২০টি সবচেয়ে কঠিন প্রশ্নে বেশি সঠিক উত্তরদাতা এগিয়ে।</div>
                    </div>
                    <div className="bg-white/80 dark:bg-slate-800/70 rounded-xl p-2.5 border border-slate-200/70 dark:border-slate-700/70">
                        <div className="font-black text-purple-700 dark:text-purple-400">04. Shortest Completion Time</div>
                        <div className="text-slate-600 dark:text-slate-400 mt-0.5">এরপরও সমান হলে যিনি কম সময়ে পরীক্ষা সম্পন্ন করেছেন তিনি এগিয়ে।</div>
                    </div>
                </div>
            </div>

            {/* Search and Filters */}
            <div className="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl p-4 shadow-sm flex flex-col sm:flex-row gap-3 items-center justify-between">
                <div className="relative w-full sm:w-80">
                    <Search className="absolute left-3.5 top-1/2 -translate-y-1/2 w-4 h-4 text-slate-400" />
                    <input
                        type="text"
                        value={search}
                        onChange={e => setSearch(e.target.value)}
                        placeholder="Search student by name, email, or phone..."
                        className="w-full pl-10 pr-4 py-2 rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-800/60 text-sm focus:outline-none focus:ring-2 focus:ring-sky-500 text-slate-900 dark:text-white"
                    />
                </div>

                <div className="flex flex-wrap items-center gap-2.5 w-full sm:w-auto">
                    <select
                        value={statusFilter}
                        onChange={e => { setStatusFilter(e.target.value); setPage(1); }}
                        className="px-3 py-2 rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-800/60 text-xs font-semibold text-slate-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-sky-500"
                    >
                        <option value="">All Grading Status</option>
                        <option value="evaluated">Evaluated</option>
                        <option value="submitted">Pending Grading</option>
                    </select>

                    <select
                        value={verificationFilter}
                        onChange={e => { setVerificationFilter(e.target.value); setPage(1); }}
                        className="px-3 py-2 rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-800/60 text-xs font-semibold text-slate-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-sky-500"
                    >
                        <option value="">All Verification</option>
                        <option value="verified">Verified ✓</option>
                        <option value="pending">Pending Verification</option>
                        <option value="flagged">Flagged ⚠️</option>
                        <option value="disqualified">Disqualified ✗</option>
                    </select>

                    <label className="inline-flex items-center gap-1.5 px-3 py-2 rounded-xl border border-orange-200 dark:border-orange-900 bg-orange-50/70 dark:bg-orange-950/30 text-xs font-bold text-orange-700 dark:text-orange-300 cursor-pointer">
                        <input
                            type="checkbox"
                            checked={flaggedOnly}
                            onChange={e => { setFlaggedOnly(e.target.checked); setPage(1); }}
                            className="w-3.5 h-3.5 accent-orange-600 rounded"
                        />
                        <span>Suspicious Only</span>
                    </label>
                </div>
            </div>

            {/* Submissions Table with Merit Rank */}
            {loading ? (
                <div className="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl p-16 flex flex-col items-center justify-center text-slate-400">
                    <Loader2 className="w-8 h-8 animate-spin text-sky-500 mb-3" />
                    <p className="text-sm">Loading submissions...</p>
                </div>
            ) : submissions.length === 0 ? (
                <div className="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl p-16 text-center">
                    <FileText className="w-12 h-12 text-slate-300 dark:text-slate-600 mx-auto mb-3" />
                    <h3 className="text-base font-semibold text-slate-800 dark:text-slate-200">No submissions received yet</h3>
                    <p className="text-sm text-slate-500 dark:text-slate-400 mt-1 max-w-sm mx-auto">
                        When students participate in this exam, their answer papers and scores will appear here.
                    </p>
                </div>
            ) : (
                <div className="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl overflow-hidden shadow-sm">
                    <div className="overflow-x-auto">
                        <table className="w-full text-left text-sm text-slate-600 dark:text-slate-300">
                            <thead className="bg-slate-50 dark:bg-slate-800/60 text-xs font-semibold uppercase tracking-wider text-slate-500 dark:text-slate-400 border-b border-slate-200 dark:border-slate-800">
                                <tr>
                                    <th className="px-6 py-4">Rank</th>
                                    <th className="px-6 py-4">Student Details</th>
                                    <th className="px-6 py-4">Net Score</th>
                                    <th className="px-6 py-4">Correct / Wrong / Skipped</th>
                                    <th className="px-4 py-4">Advanced ✓</th>
                                    <th className="px-4 py-4">Time Taken</th>
                                    <th className="px-4 py-4">Integrity &amp; Verification</th>
                                    <th className="px-6 py-4 text-right">Action</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-200 dark:divide-slate-800">
                                {submissions.map((sub, idx) => (
                                    <tr key={sub.id} className="hover:bg-slate-50/50 dark:hover:bg-slate-800/40 transition-colors">
                                        <td className="px-6 py-4">
                                            <div className="flex items-center gap-1.5">
                                                {sub.verification_status === 'disqualified' ? (
                                                    <span className="px-2 py-1 rounded-full bg-rose-100 dark:bg-rose-950 text-rose-700 dark:text-rose-300 font-bold text-[10px]">
                                                        DQ
                                                    </span>
                                                ) : (
                                                    <>
                                                        {sub.merit_position === 1 && (
                                                            <span className="w-7 h-7 rounded-full bg-amber-100 dark:bg-amber-950/80 text-amber-600 flex items-center justify-center font-bold text-xs shadow-sm">
                                                                🥇 1
                                                            </span>
                                                        )}
                                                        {sub.merit_position === 2 && (
                                                            <span className="w-7 h-7 rounded-full bg-slate-200 dark:bg-slate-700 text-slate-700 dark:text-slate-200 flex items-center justify-center font-bold text-xs shadow-sm">
                                                                🥈 2
                                                            </span>
                                                        )}
                                                        {sub.merit_position === 3 && (
                                                            <span className="w-7 h-7 rounded-full bg-amber-50 dark:bg-amber-950/40 text-amber-700 flex items-center justify-center font-bold text-xs shadow-sm">
                                                                🥉 3
                                                            </span>
                                                        )}
                                                        {sub.merit_position && sub.merit_position > 3 && (
                                                            <span className="w-7 h-7 rounded-full bg-slate-100 dark:bg-slate-800 text-slate-600 dark:text-slate-300 flex items-center justify-center font-semibold text-xs">
                                                                #{sub.merit_position}
                                                            </span>
                                                        )}
                                                    </>
                                                )}
                                            </div>
                                        </td>
                                        <td className="px-6 py-4">
                                            <div className="font-semibold text-slate-900 dark:text-white">
                                                {sub.user?.name || 'Student'}
                                            </div>
                                            <div className="text-xs text-slate-400 mt-0.5">
                                                {sub.user?.phone || sub.user?.email || 'N/A'}
                                            </div>
                                        </td>
                                        <td className="px-6 py-4">
                                            <div className="font-bold text-slate-900 dark:text-white flex items-center gap-1 text-base">
                                                <span>{sub.obtained_marks}</span>
                                                <span className="text-xs font-normal text-slate-400">/ {sub.total_marks}</span>
                                            </div>
                                            {sub.negative_marks_deducted > 0 && (
                                                <div className="text-[11px] text-rose-500 mt-0.5">
                                                    Negative deduction: -{sub.negative_marks_deducted}
                                                </div>
                                            )}
                                        </td>
                                        <td className="px-6 py-4">
                                            <div className="flex items-center gap-2 text-xs">
                                                <span className="inline-flex items-center gap-0.5 text-emerald-600 font-semibold" title="Correct">
                                                    ✓ {sub.total_correct}
                                                </span>
                                                <span className="text-slate-300">•</span>
                                                <span className="inline-flex items-center gap-0.5 text-rose-600 font-semibold" title="Wrong">
                                                    ✗ {sub.total_wrong}
                                                </span>
                                                <span className="text-slate-300">•</span>
                                                <span className="inline-flex items-center gap-0.5 text-slate-400" title="Skipped">
                                                    — {sub.total_skipped}
                                                </span>
                                            </div>
                                        </td>
                                        <td className="px-4 py-4">
                                            <span className="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-lg text-xs font-bold bg-amber-50 dark:bg-amber-950/50 text-amber-700 dark:text-amber-300 border border-amber-200/80 dark:border-amber-800/60">
                                                <Flame className="w-3 h-3 text-amber-500" />
                                                <span>{sub.advanced_correct_count ?? 0}</span>
                                            </span>
                                        </td>
                                        <td className="px-4 py-4">
                                            <span className="inline-flex items-center gap-1 text-xs font-mono font-semibold text-slate-700 dark:text-slate-300">
                                                <Timer className="w-3.5 h-3.5 text-purple-500" />
                                                <span>{formatDuration(sub.completion_time_seconds)}</span>
                                            </span>
                                        </td>
                                        <td className="px-4 py-4 space-y-1">
                                            <div className="flex flex-wrap items-center gap-1">
                                                {sub.verification_status === 'verified' ? (
                                                    <span className="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[11px] font-bold bg-emerald-50 dark:bg-emerald-950 text-emerald-700 dark:text-emerald-300 border border-emerald-200 dark:border-emerald-800">
                                                        <ShieldCheck className="w-3 h-3" />
                                                        <span>Verified</span>
                                                    </span>
                                                ) : sub.verification_status === 'disqualified' ? (
                                                    <span className="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[11px] font-bold bg-rose-50 dark:bg-rose-950 text-rose-700 dark:text-rose-300 border border-rose-200 dark:border-rose-800">
                                                        <Ban className="w-3 h-3" />
                                                        <span>Disqualified</span>
                                                    </span>
                                                ) : sub.verification_status === 'flagged' ? (
                                                    <span className="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[11px] font-bold bg-orange-50 dark:bg-orange-950 text-orange-700 dark:text-orange-300 border border-orange-200 dark:border-orange-800">
                                                        <ShieldAlert className="w-3 h-3" />
                                                        <span>Flagged</span>
                                                    </span>
                                                ) : (
                                                    <span className="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[11px] font-bold bg-amber-50 dark:bg-amber-950 text-amber-700 dark:text-amber-300 border border-amber-200 dark:border-amber-800">
                                                        <Clock className="w-3 h-3" />
                                                        <span>Pending Verify</span>
                                                    </span>
                                                )}

                                                {sub.is_flagged_suspicious && (
                                                    <span className="inline-flex items-center gap-0.5 px-2 py-0.5 rounded-full text-[10px] font-bold bg-rose-100 text-rose-700" title="Suspicious Activity Detected">
                                                        ⚠️ {sub.suspicious_events_count ?? 0} alerts
                                                    </span>
                                                )}
                                            </div>
                                            <div className="text-[10px] text-slate-400 flex items-center gap-2">
                                                {(sub.tab_switch_count ?? 0) > 0 && (
                                                    <span className="text-amber-600 font-bold">Tabs: {sub.tab_switch_count}</span>
                                                )}
                                                {sub.auto_submitted && (
                                                    <span className="text-sky-600 font-semibold">Auto-Submitted</span>
                                                )}
                                            </div>
                                        </td>
                                        <td className="px-6 py-4 text-right">
                                            <button
                                                onClick={() => openEvaluationModal(sub)}
                                                className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl bg-sky-50 dark:bg-sky-950 hover:bg-sky-100 dark:hover:bg-sky-900 text-sky-600 dark:text-sky-300 font-semibold text-xs border border-sky-200 dark:border-sky-800 transition-colors"
                                            >
                                                <Eye className="w-3.5 h-3.5" />
                                                <span>Review & Grade</span>
                                            </button>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </div>
            )}

            {/* Evaluation & Grading Modal */}
            {evalModalOpen && (
                <div className="fixed inset-0 z-50 bg-slate-900/60 backdrop-blur-sm flex items-center justify-center p-4 overflow-y-auto">
                    <div className="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl w-full max-w-4xl max-h-[90vh] overflow-y-auto shadow-2xl p-6 space-y-6">
                        {/* Modal Header */}
                        <div className="flex items-center justify-between pb-4 border-b border-slate-200 dark:border-slate-800">
                            <div>
                                <h3 className="text-lg font-bold text-slate-900 dark:text-white flex items-center gap-2">
                                    <FileText className="w-5 h-5 text-sky-500" />
                                    <span>Submission Review: {selectedSubmission?.user?.name}</span>
                                </h3>
                                <p className="text-xs text-slate-500 mt-0.5">
                                    Net Score: <strong className="text-emerald-600">{selectedSubmission?.obtained_marks}</strong> / {selectedSubmission?.total_marks} • 
                                    Rank: <strong className="text-purple-600">#{selectedSubmission?.merit_position}</strong> •
                                    Advanced ✓: <strong className="text-amber-600">{selectedSubmission?.advanced_correct_count ?? 0}</strong> •
                                    Time: <strong className="text-sky-600">{formatDuration(selectedSubmission?.completion_time_seconds)}</strong>
                                </p>
                            </div>
                            <button
                                onClick={() => setEvalModalOpen(false)}
                                className="p-1 rounded-lg text-slate-400 hover:text-slate-600 dark:hover:text-slate-200"
                            >
                                <X className="w-5 h-5" />
                            </button>
                        </div>

                        {submissionDetailsLoading ? (
                            <div className="p-12 flex flex-col items-center justify-center text-slate-400">
                                <Loader2 className="w-8 h-8 animate-spin text-sky-500 mb-2" />
                                <p className="text-sm">Loading submission papers...</p>
                            </div>
                        ) : (
                            <div className="space-y-6">
                                {/* Admin Result Verification & Suspicious Activity Proctoring Panel */}
                                <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
                                    {/* Result Verification Controls */}
                                    <div className="p-4 rounded-2xl bg-slate-50 dark:bg-slate-800/50 border border-slate-200 dark:border-slate-700 space-y-3">
                                        <div className="flex items-center justify-between">
                                            <h4 className="text-xs font-black uppercase tracking-wider text-slate-800 dark:text-white flex items-center gap-1.5">
                                                <ShieldCheck className="w-4 h-4 text-emerald-600" />
                                                <span>Admin Result Verification</span>
                                            </h4>
                                            <span className="text-[11px] font-bold uppercase px-2 py-0.5 rounded-full bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700 text-slate-700 dark:text-slate-300">
                                                {selectedSubmission?.verification_status || 'pending'}
                                            </span>
                                        </div>

                                        <textarea
                                            rows={2}
                                            value={verificationNotes}
                                            onChange={e => setVerificationNotes(e.target.value)}
                                            placeholder="Verification notes / reason for flagging or disqualification (optional)..."
                                            className="w-full px-3 py-2 rounded-xl border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-900 text-xs text-slate-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-sky-500"
                                        />

                                        <div className="flex flex-wrap items-center gap-2">
                                            <button
                                                type="button"
                                                disabled={verifying}
                                                onClick={() => handleVerifySubmission('verified')}
                                                className="px-3 py-1.5 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold inline-flex items-center gap-1 cursor-pointer disabled:opacity-50"
                                            >
                                                <ShieldCheck className="w-3.5 h-3.5" />
                                                <span>Verify &amp; Approve</span>
                                            </button>
                                            <button
                                                type="button"
                                                disabled={verifying}
                                                onClick={() => handleVerifySubmission('flagged')}
                                                className="px-3 py-1.5 rounded-xl bg-amber-100 hover:bg-amber-200 text-amber-800 text-xs font-bold inline-flex items-center gap-1 cursor-pointer disabled:opacity-50"
                                            >
                                                <ShieldAlert className="w-3.5 h-3.5" />
                                                <span>Flag Review</span>
                                            </button>
                                            <button
                                                type="button"
                                                disabled={verifying}
                                                onClick={() => handleVerifySubmission('disqualified')}
                                                className="px-3 py-1.5 rounded-xl bg-rose-600 hover:bg-rose-700 text-white text-xs font-bold inline-flex items-center gap-1 cursor-pointer disabled:opacity-50"
                                            >
                                                <Ban className="w-3.5 h-3.5" />
                                                <span>Disqualify</span>
                                            </button>
                                        </div>
                                    </div>

                                    {/* Suspicious Activity & Proctoring Log */}
                                    <div className="p-4 rounded-2xl bg-slate-50 dark:bg-slate-800/50 border border-slate-200 dark:border-slate-700 space-y-2.5">
                                        <div className="flex items-center justify-between">
                                            <h4 className="text-xs font-black uppercase tracking-wider text-slate-800 dark:text-white flex items-center gap-1.5">
                                                <Activity className="w-4 h-4 text-orange-500" />
                                                <span>Suspicious Activity Log ({selectedSubmission?.activity_logs?.length ?? 0})</span>
                                            </h4>
                                            <span className="text-[11px] font-bold text-slate-500">
                                                Tab Switches: <strong className="text-amber-600">{selectedSubmission?.tab_switch_count ?? 0}</strong>
                                            </span>
                                        </div>

                                        {(!selectedSubmission?.activity_logs || selectedSubmission.activity_logs.length === 0) ? (
                                            <div className="p-3 rounded-xl bg-emerald-50/70 dark:bg-emerald-950/30 border border-emerald-200 dark:border-emerald-900 text-xs text-emerald-700 dark:text-emerald-300 font-semibold">
                                                ✓ কোনো সন্দেহজনক কার্যকলাপ পাওয়া যায়নি (Clean Attempt)।
                                            </div>
                                        ) : (
                                            <div className="max-h-36 overflow-y-auto space-y-1.5 pr-1">
                                                {selectedSubmission.activity_logs.map((log) => (
                                                    <div
                                                        key={log.id}
                                                        className="p-2 rounded-xl bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700 flex items-center justify-between gap-2 text-[11px]"
                                                    >
                                                        <div>
                                                            <span className={`inline-block px-1.5 py-0.5 rounded font-bold uppercase text-[10px] mr-1.5 ${
                                                                log.severity === 'critical' ? 'bg-rose-100 text-rose-700' :
                                                                log.severity === 'high' ? 'bg-orange-100 text-orange-700' :
                                                                log.severity === 'medium' ? 'bg-amber-100 text-amber-700' :
                                                                'bg-slate-100 text-slate-600'
                                                            }`}>
                                                                {log.severity}
                                                            </span>
                                                            <span className="font-bold text-slate-800 dark:text-slate-200">{log.event_type.replace(/_/g, ' ')}</span>
                                                            {log.ip_address && <span className="text-slate-400 ml-1.5 font-mono">({log.ip_address})</span>}
                                                        </div>
                                                        <span className="text-[10px] text-slate-400 shrink-0 font-mono">
                                                            {new Date(log.occurred_at).toLocaleTimeString()}
                                                        </span>
                                                    </div>
                                                ))}
                                            </div>
                                        )}
                                    </div>
                                </div>

                            <form onSubmit={handleGradeSubmit} className="space-y-6">
                                {/* Questions & Answers Evaluation List */}
                                <div className="space-y-5">
                                    {selectedSubmission?.answers?.map((ans, idx) => {
                                        const q = ans.question;
                                        if (!q) return null;
                                        const isWritten = q.question_type === 'written_paper';
                                        const gradeData = gradingState[ans.id] || { marks: ans.marks_obtained, feedback: '' };

                                        return (
                                            <div
                                                key={ans.id}
                                                className={`p-4 rounded-xl border transition-colors space-y-3 ${
                                                    isWritten
                                                        ? 'bg-amber-50/30 dark:bg-amber-950/10 border-amber-200 dark:border-amber-900/40'
                                                        : ans.is_correct
                                                        ? 'bg-emerald-50/30 dark:bg-emerald-950/10 border-emerald-200 dark:border-emerald-900/40'
                                                        : 'bg-rose-50/30 dark:bg-rose-950/10 border-rose-200 dark:border-rose-900/40'
                                                }`}
                                            >
                                                {/* Question Header */}
                                                <div className="flex items-start justify-between gap-3">
                                                    <div className="flex items-start gap-2.5">
                                                        <span className="w-6 h-6 rounded-md bg-slate-200 dark:bg-slate-800 text-xs font-bold flex items-center justify-center shrink-0 mt-0.5">
                                                            {idx + 1}
                                                        </span>
                                                        <div>
                                                            <div className="flex items-center gap-2 flex-wrap mb-1">
                                                                <span className="text-xs font-semibold text-slate-500 uppercase">
                                                                    {isWritten ? 'Written Paper' : 'MCQ'}
                                                                </span>
                                                                <span className="text-xs font-bold text-sky-600">
                                                                    [Max Marks: {q.marks}]
                                                                </span>
                                                            </div>
                                                            <MathView
                                                                content={q.question_text}
                                                                className="text-sm font-medium text-slate-900 dark:text-white"
                                                            />
                                                        </div>
                                                    </div>

                                                    {/* Auto-grading badge for MCQ */}
                                                    {!isWritten && (
                                                        <div className="shrink-0 text-right">
                                                            {ans.is_correct ? (
                                                                <span className="px-2.5 py-1 rounded-full text-xs font-bold bg-emerald-100 text-emerald-800 flex items-center gap-1">
                                                                    <CheckCircle2 className="w-3.5 h-3.5 text-emerald-600" />
                                                                    <span>+{ans.marks_obtained}</span>
                                                                </span>
                                                            ) : (
                                                                <span className="px-2.5 py-1 rounded-full text-xs font-bold bg-rose-100 text-rose-800 flex items-center gap-1">
                                                                    <XCircle className="w-3.5 h-3.5 text-rose-600" />
                                                                    <span>0</span>
                                                                </span>
                                                            )}
                                                        </div>
                                                    )}
                                                </div>

                                                {/* MCQ Choices & Student Selection */}
                                                {!isWritten && q.question_type !== 'fill_in_the_blank' && q.options && (
                                                    <div className="pl-8 space-y-1.5 pt-1">
                                                        {q.options.map((opt, oIdx) => {
                                                            const isStudentPick = (ans.student_answer || []).includes(opt.id);
                                                            const isCorrectOpt = (q.correct_answers || []).includes(opt.id);

                                                            let optStyle = 'border-slate-200 dark:border-slate-800 text-slate-700 dark:text-slate-300';
                                                            if (isCorrectOpt) {
                                                                optStyle = 'border-emerald-300 bg-emerald-50/70 text-emerald-800 font-semibold';
                                                            } else if (isStudentPick && !isCorrectOpt) {
                                                                optStyle = 'border-rose-300 bg-rose-50/70 text-rose-800 line-through';
                                                            }

                                                            return (
                                                                <div
                                                                    key={opt.id}
                                                                    className={`flex items-center justify-between px-3 py-1.5 rounded-lg text-xs border ${optStyle}`}
                                                                >
                                                                    <div className="flex items-center gap-2">
                                                                        <span className="font-bold text-slate-400">
                                                                            {String.fromCharCode(65 + oIdx)}.
                                                                        </span>
                                                                        <MathView content={opt.text} inline />
                                                                    </div>
                                                                    <div className="flex items-center gap-2 text-[11px]">
                                                                        {isStudentPick && (
                                                                            <span className="text-sky-600 font-semibold">[Student Answer]</span>
                                                                        )}
                                                                        {isCorrectOpt && (
                                                                            <span className="text-emerald-600 font-semibold">✓ Correct Answer</span>
                                                                        )}
                                                                    </div>
                                                                </div>
                                                            );
                                                        })}
                                                    </div>
                                                )}

                                                {/* Fill in the Blanks Answer Display */}
                                                {q.question_type === 'fill_in_the_blank' && (
                                                    <div className="pl-8 space-y-2 pt-1 text-xs">
                                                        <div className="flex items-center gap-2">
                                                            <span className="font-bold text-slate-700 dark:text-slate-300">Student Answer:</span>
                                                            <span className={`px-2.5 py-0.5 rounded-md font-mono font-bold ${
                                                                ans.is_correct
                                                                    ? 'bg-emerald-100 text-emerald-800'
                                                                    : 'bg-rose-100 text-rose-800'
                                                            }`}>
                                                                {Array.isArray(ans.student_answer) ? (ans.student_answer.join(', ') || 'No answer submitted') : (ans.student_answer || 'No answer submitted')}
                                                            </span>
                                                        </div>
                                                        <div className="flex items-center gap-2">
                                                            <span className="font-bold text-slate-700 dark:text-slate-300">Accepted Correct Answer(s):</span>
                                                            <span className="px-2.5 py-0.5 rounded-md font-mono font-bold bg-slate-100 text-slate-800 border border-slate-200">
                                                                {Array.isArray(q.correct_answers) ? q.correct_answers.join(' / ') : q.correct_answers}
                                                            </span>
                                                        </div>
                                                    </div>
                                                )}

                                                {/* Written Paper Answer Attachments (Photos/PDF) */}
                                                {isWritten && (
                                                    <div className="pl-8 space-y-3 pt-1">
                                                        <div className="text-xs font-semibold text-slate-700 dark:text-slate-300 flex items-center gap-1.5">
                                                            <FileText className="w-4 h-4 text-amber-500" />
                                                            <span>Student Submitted Answer Pages / Images:</span>
                                                        </div>

                                                        {(!ans.attachments || ans.attachments.length === 0) ? (
                                                            <p className="text-xs text-slate-400 italic">No answer sheets or files uploaded by student.</p>
                                                        ) : (
                                                            <div className="grid grid-cols-2 sm:grid-cols-4 gap-3">
                                                                {ans.attachments.map((file: any, fIdx: number) => {
                                                                    const isPdf = file.file_type === 'pdf' || file.url.toLowerCase().endsWith('.pdf');
                                                                    const hasEvaluated = Boolean(file.evaluated_url);
                                                                    const displayUrl = file.evaluated_url || file.url;

                                                                    return (
                                                                        <div key={fIdx} className="rounded-2xl border border-slate-200 dark:border-slate-800 overflow-hidden bg-white dark:bg-slate-900 shadow-xs flex flex-col">
                                                                            {isPdf ? (
                                                                                <a
                                                                                    href={file.url}
                                                                                    target="_blank"
                                                                                    rel="noreferrer"
                                                                                    className="p-4 flex flex-col items-center justify-center text-center gap-2 h-36 hover:bg-slate-50 dark:hover:bg-slate-800"
                                                                                >
                                                                                    <FileText className="w-8 h-8 text-rose-500" />
                                                                                    <span className="text-[11px] font-medium text-slate-700 dark:text-slate-300 truncate max-w-full">
                                                                                        View PDF Submission
                                                                                    </span>
                                                                                </a>
                                                                            ) : (
                                                                                <div className="relative h-36 bg-slate-950 group overflow-hidden">
                                                                                    <img
                                                                                        src={displayUrl}
                                                                                        alt={`Page ${fIdx + 1}`}
                                                                                        className="w-full h-full object-cover group-hover:scale-105 transition-transform"
                                                                                    />
                                                                                    {hasEvaluated && (
                                                                                        <span className="absolute top-1.5 left-1.5 bg-emerald-600 text-white text-[10px] font-bold px-2 py-0.5 rounded-full shadow-sm">
                                                                                            ✓ মূল্যায়িত খাতা
                                                                                        </span>
                                                                                    )}
                                                                                    <span className="absolute bottom-1.5 right-1.5 bg-slate-900/80 text-white text-[10px] font-mono px-1.5 py-0.5 rounded">
                                                                                        পৃষ্ঠা {fIdx + 1}
                                                                                    </span>
                                                                                </div>
                                                                            )}

                                                                            {!isPdf && (
                                                                                <div className="p-2 bg-slate-50 dark:bg-slate-850 border-t border-slate-100 dark:border-slate-800 flex items-center justify-between gap-1">
                                                                                    <button
                                                                                        type="button"
                                                                                        onClick={() => handleOpenCanvas(ans, fIdx, file, q)}
                                                                                        className="flex-1 py-1.5 px-2 rounded-xl bg-gradient-to-r from-rose-600 to-amber-600 hover:from-rose-500 hover:to-amber-500 text-white font-bold text-xs flex items-center justify-center gap-1 shadow-xs transition-all cursor-pointer"
                                                                                        title="খাতা দাগান / মূল্যায়ন করুন"
                                                                                    >
                                                                                        <Pen className="w-3.5 h-3.5" />
                                                                                        <span>{hasEvaluated ? 'পুনরায় দাগান' : 'খাতা দাগান'}</span>
                                                                                    </button>
                                                                                    <button
                                                                                        type="button"
                                                                                        onClick={() => setPreviewImage(displayUrl)}
                                                                                        className="p-1.5 rounded-xl hover:bg-slate-200 dark:hover:bg-slate-800 text-slate-500 hover:text-slate-800 dark:hover:text-slate-200 transition-colors cursor-pointer"
                                                                                        title="বড় করে দেখুন"
                                                                                    >
                                                                                        <Eye className="w-4 h-4" />
                                                                                    </button>
                                                                                </div>
                                                                            )}
                                                                        </div>
                                                                    );
                                                                })}
                                                            </div>
                                                        )}

                                                        {/* Teacher Grading Inputs for this question */}
                                                        <div className="pt-2 flex flex-col sm:flex-row gap-3 items-start sm:items-center bg-white dark:bg-slate-900 p-3 rounded-xl border border-amber-200 dark:border-amber-900/40">
                                                            <div className="flex items-center gap-2">
                                                                <label className="text-xs font-bold text-slate-700 dark:text-slate-300 whitespace-nowrap">
                                                                    Award Marks:
                                                                </label>
                                                                <input
                                                                    type="number"
                                                                    min="0"
                                                                    max={q.marks}
                                                                    step="any"
                                                                    value={gradeData.marks}
                                                                    onChange={e => setGradingState({
                                                                        ...gradingState,
                                                                        [ans.id]: { ...gradeData, marks: Number(e.target.value) },
                                                                    })}
                                                                    className="w-24 px-3 py-1.5 rounded-lg border border-slate-300 dark:border-slate-700 bg-slate-50 dark:bg-slate-800 text-sm font-bold text-slate-900 dark:text-white focus:ring-2 focus:ring-amber-500 focus:outline-none"
                                                                />
                                                                <span className="text-xs text-slate-400">/ {q.marks}</span>
                                                            </div>

                                                            <div className="flex-1 w-full">
                                                                <input
                                                                    type="text"
                                                                    value={gradeData.feedback}
                                                                    onChange={e => setGradingState({
                                                                        ...gradingState,
                                                                        [ans.id]: { ...gradeData, feedback: e.target.value },
                                                                    })}
                                                                    placeholder="Teacher feedback or comment (e.g. Good explanation, minor step missed)..."
                                                                    className="w-full px-3 py-1.5 rounded-lg border border-slate-200 dark:border-slate-700 text-xs text-slate-900 dark:text-white bg-slate-50 dark:bg-slate-800 focus:outline-none focus:ring-1 focus:ring-amber-500"
                                                                />
                                                            </div>
                                                        </div>
                                                    </div>
                                                )}
                                            </div>
                                        );
                                    })}
                                </div>

                                {/* Overall Teacher Remarks */}
                                <div className="space-y-1.5 pt-3 border-t border-slate-200 dark:border-slate-800">
                                    <label className="block text-xs font-semibold text-slate-700 dark:text-slate-300 uppercase tracking-wider">
                                        Overall Feedback & Remarks
                                    </label>
                                    <textarea
                                        rows={2}
                                        value={overallNotes}
                                        onChange={e => setOverallNotes(e.target.value)}
                                        placeholder="Write constructive guidance or evaluation notes for the student..."
                                        className="w-full px-3.5 py-2 rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-800/60 text-xs text-slate-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-sky-500"
                                    />
                                </div>

                                {/* Modal Actions */}
                                <div className="pt-4 border-t border-slate-200 dark:border-slate-800 flex items-center justify-end gap-3">
                                    <button
                                        type="button"
                                        onClick={() => setEvalModalOpen(false)}
                                        className="px-4 py-2 rounded-xl border border-slate-200 dark:border-slate-700 text-xs font-semibold text-slate-600 dark:text-slate-300 hover:bg-slate-50 dark:hover:bg-slate-800"
                                    >
                                        Cancel
                                    </button>
                                    <button
                                        type="submit"
                                        disabled={evaluating}
                                        className="px-6 py-2.5 rounded-xl bg-emerald-600 hover:bg-emerald-500 text-white text-xs font-bold shadow-md shadow-emerald-600/20 flex items-center gap-2 disabled:opacity-50"
                                    >
                                        {evaluating ? (
                                            <>
                                                <Loader2 className="w-4 h-4 animate-spin" />
                                                <span>Saving...</span>
                                            </>
                                        ) : (
                                            <>
                                                <Save className="w-4 h-4" />
                                                <span>Complete Evaluation & Save Grades</span>
                                            </>
                                        )}
                                    </button>
                                </div>
                            </form>
                            </div>
                        )}
                    </div>
                </div>
            )}

            {/* Image Preview Modal (Full-screen for inspecting answer paper photos) */}
            {previewImage && (
                <div
                    className="fixed inset-0 z-50 bg-black/90 flex items-center justify-center p-4"
                    onClick={() => setPreviewImage(null)}
                >
                    <div className="relative max-w-5xl max-h-[95vh] overflow-auto" onClick={e => e.stopPropagation()}>
                        <button
                            onClick={() => setPreviewImage(null)}
                            className="absolute top-2 right-2 p-2 rounded-full bg-slate-900/80 text-white hover:bg-slate-800"
                        >
                            <X className="w-6 h-6" />
                        </button>
                        <img
                            src={previewImage}
                            alt="Answer sheet preview"
                            className="max-h-[90vh] w-auto mx-auto rounded-lg shadow-2xl object-contain"
                        />
                    </div>
                </div>
            )}

            {/* Khata Evaluation Canvas Modal (Paint & Grading Studio) */}
            {canvasModalOpen && evaluatingAttachment && (
                <KhataEvaluationCanvasModal
                    isOpen={canvasModalOpen}
                    onClose={() => {
                        setCanvasModalOpen(false);
                        setEvaluatingAttachment(null);
                    }}
                    imageUrl={evaluatingAttachment.imageUrl}
                    questionText={evaluatingAttachment.questionText}
                    maxMarks={evaluatingAttachment.maxMarks}
                    initialMarks={evaluatingAttachment.initialMarks}
                    initialFeedback={evaluatingAttachment.initialFeedback}
                    pageNumber={evaluatingAttachment.pageNumber}
                    totalPages={evaluatingAttachment.totalPages}
                    studentName={selectedSubmission?.user?.name}
                    onSave={handleSaveCanvas}
                />
            )}
        </div>
    );
};

