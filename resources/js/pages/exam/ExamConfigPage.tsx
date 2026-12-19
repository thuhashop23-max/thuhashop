import React, { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { useAuth } from '../../context/AuthContext';
import { apiClient } from '../../api/client';
import { ArrowLeft, CheckCircle2, Loader2, Save, Settings } from 'lucide-react';

export const ExamConfigPage: React.FC = () => {
    const { user } = useAuth();
    const basePath = user?.role === 'teacher' ? '/teacher/exams' : '/admin/exams';

    const [penaltyMarks, setPenaltyMarks] = useState<string>('5');
    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);
    const [successMsg, setSuccessMsg] = useState('');
    const [errorMsg, setErrorMsg] = useState('');

    useEffect(() => {
        const fetchConfig = async () => {
            try {
                const { data } = await apiClient.get('/exams/config');
                if (data?.second_timer_penalty_marks !== undefined) {
                    setPenaltyMarks(String(data.second_timer_penalty_marks));
                }
            } catch (err: any) {
                setErrorMsg(err.response?.data?.message || 'কনফিগারেশন লোড করতে সমস্যা হয়েছে।');
            } finally {
                setLoading(false);
            }
        };
        fetchConfig();
    }, []);

    const handleSave = async (e: React.FormEvent) => {
        e.preventDefault();
        setSuccessMsg('');
        setErrorMsg('');

        const numeric = parseFloat(penaltyMarks);
        if (Number.isNaN(numeric) || numeric < 0) {
            setErrorMsg('অনুগ্রহ করে ০ বা তার বেশি একটি সঠিক নম্বর দিন।');
            return;
        }

        try {
            setSaving(true);
            const { data } = await apiClient.put('/exams/config', {
                second_timer_penalty_marks: numeric,
            });
            setPenaltyMarks(String(data.second_timer_penalty_marks ?? numeric));
            setSuccessMsg(data.message || 'কনফিগারেশন সফলভাবে সংরক্ষিত হয়েছে।');
        } catch (err: any) {
            setErrorMsg(err.response?.data?.message || 'সংরক্ষণ করতে সমস্যা হয়েছে।');
        } finally {
            setSaving(false);
        }
    };

    return (
        <div className="max-w-2xl mx-auto space-y-6">
            <div className="flex items-center justify-between gap-3">
                <div className="flex items-center gap-3">
                    <Link
                        to={basePath}
                        className="p-2 rounded-xl bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 text-slate-600 dark:text-slate-300 hover:bg-slate-50 transition"
                    >
                        <ArrowLeft className="w-4 h-4" />
                    </Link>
                    <div>
                        <h1 className="text-xl sm:text-2xl font-black text-slate-900 dark:text-white">
                            এক্সাম কনফিগারেশন
                        </h1>
                        <p className="text-xs text-slate-500 dark:text-slate-400">
                            পরীক্ষা সংক্রান্ত গ্লোবাল নিয়মাবলি নির্ধারণ করুন
                        </p>
                    </div>
                </div>
            </div>

            <div className="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-3xl p-6 sm:p-8 shadow-xs">
                {loading ? (
                    <div className="py-12 flex flex-col items-center justify-center gap-2 text-slate-400">
                        <Loader2 className="w-6 h-6 animate-spin text-sky-600" />
                        <span className="text-xs font-medium">লোড হচ্ছে...</span>
                    </div>
                ) : (
                    <form onSubmit={handleSave} className="space-y-6">
                        {successMsg && (
                            <div className="p-3.5 rounded-2xl bg-emerald-50 border border-emerald-200 text-emerald-800 text-xs sm:text-sm flex items-center gap-2.5">
                                <CheckCircle2 className="w-4 h-4 text-emerald-600 shrink-0" />
                                <span>{successMsg}</span>
                            </div>
                        )}
                        {errorMsg && (
                            <div className="p-3.5 rounded-2xl bg-rose-50 border border-rose-200 text-rose-800 text-xs sm:text-sm">
                                {errorMsg}
                            </div>
                        )}

                        <div className="p-5 rounded-2xl bg-slate-50 dark:bg-slate-800/60 border border-slate-200 dark:border-slate-700 space-y-3">
                            <div className="flex items-start gap-2.5">
                                <Settings className="w-5 h-5 text-sky-600 shrink-0 mt-0.5" />
                                <div>
                                    <label className="block text-sm font-bold text-slate-900 dark:text-white">
                                        ২য় বার পরীক্ষার্থী নম্বর কর্তন
                                    </label>
                                    <p className="text-xs text-slate-500 dark:text-slate-400 mt-0.5 leading-relaxed">
                                        কোনো পরীক্ষায় 2nd Timer নম্বর কর্তন অপশন চালু থাকলে এবং শিক্ষার্থী পরীক্ষার শুরুতে
                                        2nd Timer নির্বাচন করলে তার মোট প্রাপ্ত নম্বর থেকে স্বয়ংক্রিয়ভাবে নিচের নির্ধারিত নম্বরটি কাটা হবে।
                                    </p>
                                </div>
                            </div>

                            <div className="flex items-center gap-3 pt-2">
                                <input
                                    type="number"
                                    min="0"
                                    max="1000"
                                    step="0.25"
                                    required
                                    value={penaltyMarks}
                                    onChange={(e) => setPenaltyMarks(e.target.value)}
                                    className="w-40 px-4 py-2.5 rounded-xl border border-slate-300 dark:border-slate-600 bg-white dark:bg-slate-900 text-sm font-bold text-slate-900 dark:text-white focus:outline-hidden focus:ring-2 focus:ring-sky-500"
                                />
                                <span className="text-xs font-semibold text-slate-500">নম্বর কাটা হবে</span>
                            </div>
                        </div>

                        <div className="flex justify-end">
                            <button
                                type="submit"
                                disabled={saving}
                                className="px-6 py-2.5 rounded-xl bg-sky-600 hover:bg-sky-700 text-white text-xs sm:text-sm font-bold shadow-sm flex items-center gap-2 cursor-pointer disabled:opacity-60"
                            >
                                {saving ? <Loader2 className="w-4 h-4 animate-spin" /> : <Save className="w-4 h-4" />}
                                <span>{saving ? 'সংরক্ষণ হচ্ছে...' : 'সংরক্ষণ করুন'}</span>
                            </button>
                        </div>
                    </form>
                )}
            </div>
        </div>
    );
};
