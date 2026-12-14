import React, { useState, useEffect } from 'react';
import { apiClient } from '../../api/client';
import { useLanguage } from '../../context/LanguageContext';
import { BkashSettings } from '../../types';
import {
    Save,
    CheckCircle2,
    AlertCircle,
    Copy,
    Check,
    ShieldCheck,
    Zap,
    ExternalLink,
    Eye,
    EyeOff,
    Activity,
    Info,
    RefreshCw,
    Lock,
    Server,
    HelpCircle
} from 'lucide-react';

const DEFAULT_BKASH: BkashSettings = {
    enabled: false,
    environment: 'sandbox',
    live_app_key: '',
    live_app_secret: '',
    live_username: '',
    live_password: '',
    sandbox_app_key: '4f6o0cjiki2rfm34kfdqmuvvbv',
    sandbox_app_secret: '2is7hdktrekvrflqvrfu76e9gnmqgnico48b35gah6d0pdap',
    sandbox_username: 'sandboxTokenizedUser02',
    sandbox_password: 'sandboxTokenizedUser02@12345',
    merchant_number: '',
    display_name: 'Pay with bKash (বিকাশ)',
    description: 'bKash Tokenized Checkout (বিকাশ দিয়ে সাথে সাথে পেমেন্ট করুন)',
};

export const AdminBkashPage: React.FC = () => {
    const { language } = useLanguage();
    const isBn = language === 'bn';

    const [settings, setSettings] = useState<BkashSettings>(DEFAULT_BKASH);
    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);
    const [testing, setTesting] = useState(false);
    const [successMessage, setSuccessMessage] = useState<string | null>(null);
    const [errorMessage, setErrorMessage] = useState<string | null>(null);
    const [testResult, setTestResult] = useState<{
        success: boolean;
        message: string;
        environment?: string;
        expires_in?: number;
    } | null>(null);

    const [showLiveSecret, setShowLiveSecret] = useState(false);
    const [showLivePassword, setShowLivePassword] = useState(false);
    const [showSandboxSecret, setShowSandboxSecret] = useState(false);
    const [showSandboxPassword, setShowSandboxPassword] = useState(false);

    const [copiedKey, setCopiedKey] = useState<string | null>(null);

    useEffect(() => {
        fetchSettings();
    }, []);

    const fetchSettings = async () => {
        try {
            setLoading(true);
            const { data } = await apiClient.get('/admin/payments/bkash');
            if (data && typeof data === 'object') {
                setSettings({ ...DEFAULT_BKASH, ...data });
            }
        } catch (err: any) {
            console.error('Failed to load bKash settings', err);
        } finally {
            setLoading(false);
        }
    };

    const handleSave = async (e?: React.FormEvent) => {
        if (e) e.preventDefault();
        setSaving(true);
        setSuccessMessage(null);
        setErrorMessage(null);

        try {
            const { data } = await apiClient.put('/admin/payments/bkash', settings);
            if (data.settings) {
                setSettings(prev => ({ ...prev, ...data.settings }));
            }
            setSuccessMessage(isBn ? 'bKash সেটিংস সফলভাবে সংরক্ষণ করা হয়েছে!' : 'bKash settings saved successfully!');
            setTimeout(() => setSuccessMessage(null), 5000);
        } catch (err: any) {
            setErrorMessage(err.response?.data?.message || (isBn ? 'সেটিংস সংরক্ষণ ব্যর্থ হয়েছে।' : 'Failed to save settings.'));
        } finally {
            setSaving(false);
        }
    };

    const handleTestConnection = async () => {
        setTesting(true);
        setTestResult(null);
        setErrorMessage(null);

        try {
            const { data } = await apiClient.post('/admin/payments/bkash/test-connection', settings);
            setTestResult(data);
        } catch (err: any) {
            setTestResult({
                success: false,
                message: err.response?.data?.message || (isBn ? 'কানেকশন টেস্ট ব্যর্থ হয়েছে। ক্রেডেনশিয়াল পরীক্ষা করুন।' : 'Connection test failed. Please verify credentials.'),
                environment: settings.environment,
            });
        } finally {
            setTesting(false);
        }
    };

    const handleCopy = (text: string, key: string) => {
        navigator.clipboard.writeText(text);
        setCopiedKey(key);
        setTimeout(() => setCopiedKey(null), 2500);
    };

    const origin = window.location.origin;
    const callbackUrl = `${origin}/api/payment/bkash/callback`;

    if (loading) {
        return (
            <div className="flex items-center justify-center min-h-[400px]">
                <div className="flex flex-col items-center gap-3">
                    <RefreshCw className="w-8 h-8 text-pink-500 animate-spin" />
                    <p className="text-sm font-semibold text-slate-500">
                        {isBn ? 'bKash কনফিগারেশন লোড হচ্ছে...' : 'Loading bKash configuration...'}
                    </p>
                </div>
            </div>
        );
    }

    return (
        <div className="space-y-8 max-w-5xl mx-auto pb-12">
            {/* Header */}
            <div className="flex flex-col md:flex-row md:items-center justify-between gap-4 border-b border-slate-200 dark:border-slate-800 pb-6">
                <div>
                    <div className="flex items-center gap-3">
                        <div className="w-12 h-12 rounded-2xl bg-[#E2136E] flex items-center justify-center text-white font-black text-xl shadow-md shadow-pink-500/20">
                            ৳
                        </div>
                        <div>
                            <div className="flex items-center gap-2">
                                <h1 className="text-2xl font-black text-slate-900 dark:text-white tracking-tight">
                                    {isBn ? 'bKash গেটওয়ে ইন্টিগ্রেশন' : 'bKash Gateway Integration'}
                                </h1>
                                <span className={`px-2.5 py-0.5 rounded-full text-xs font-bold uppercase tracking-wider ${
                                    settings.enabled
                                        ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300'
                                        : 'bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-400'
                                }`}>
                                    {settings.enabled ? (isBn ? 'সক্রিয়' : 'Active') : (isBn ? 'নিষ্ক্রিয়' : 'Disabled')}
                                </span>
                                <span className={`px-2.5 py-0.5 rounded-full text-xs font-bold uppercase tracking-wider ${
                                    settings.environment === 'live'
                                        ? 'bg-rose-100 text-rose-800 dark:bg-rose-950/60 dark:text-rose-300'
                                        : 'bg-amber-100 text-amber-800 dark:bg-amber-950/60 dark:text-amber-300'
                                }`}>
                                    {settings.environment === 'live' ? 'Live Production' : 'Sandbox Testing'}
                                </span>
                            </div>
                            <p className="text-xs text-slate-500 dark:text-slate-400 mt-1">
                                {isBn 
                                    ? 'বিকাশ টোকেনাইজড পেমেন্ট গেটওয়ের মাধ্যমে সরাসরি বিকাশ অ্যাকাউন্ট থেকে স্বয়ংক্রিয় পেমেন্ট ও এনরোলমেন্ট কনফিগার করুন।'
                                    : 'Configure bKash Tokenized Checkout API with automated payment execution and student instant enrollment.'}
                            </p>
                        </div>
                    </div>
                </div>

                <div className="flex items-center gap-2.5">
                    <button
                        type="button"
                        onClick={handleTestConnection}
                        disabled={testing || saving}
                        className="inline-flex items-center gap-2 px-4 py-2.5 rounded-xl border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 text-xs font-bold hover:bg-slate-50 dark:hover:bg-slate-700 transition shadow-xs disabled:opacity-60 cursor-pointer"
                    >
                        {testing ? <RefreshCw className="w-4 h-4 animate-spin text-pink-500" /> : <Activity className="w-4 h-4 text-emerald-500" />}
                        <span>{testing ? (isBn ? 'পরীক্ষা করা হচ্ছে...' : 'Testing...') : (isBn ? 'কানেকশন টেস্ট করুন' : 'Test Connection')}</span>
                    </button>
                    <button
                        type="button"
                        onClick={() => handleSave()}
                        disabled={saving}
                        className="inline-flex items-center gap-2 px-5 py-2.5 rounded-xl bg-[#E2136E] hover:bg-[#c20f5e] text-white text-xs font-bold transition shadow-sm shadow-pink-600/30 disabled:opacity-60 cursor-pointer"
                    >
                        {saving ? <RefreshCw className="w-4 h-4 animate-spin" /> : <Save className="w-4 h-4" />}
                        <span>{saving ? (isBn ? 'সংরক্ষণ হচ্ছে...' : 'Saving...') : (isBn ? 'সেটিংস সংরক্ষণ করুন' : 'Save Changes')}</span>
                    </button>
                </div>
            </div>

            {/* Success / Error Alerts */}
            {successMessage && (
                <div className="p-4 rounded-2xl bg-emerald-50 dark:bg-emerald-950/40 border border-emerald-200 dark:border-emerald-800 text-emerald-800 dark:text-emerald-200 text-xs font-medium flex items-center gap-2.5 animate-fadeIn">
                    <CheckCircle2 className="w-5 h-5 text-emerald-600 shrink-0" />
                    <span>{successMessage}</span>
                </div>
            )}
            {errorMessage && (
                <div className="p-4 rounded-2xl bg-rose-50 dark:bg-rose-950/40 border border-rose-200 dark:border-rose-800 text-rose-800 dark:text-rose-200 text-xs font-medium flex items-center gap-2.5 animate-fadeIn">
                    <AlertCircle className="w-5 h-5 text-rose-600 shrink-0" />
                    <span>{errorMessage}</span>
                </div>
            )}

            {/* Test Result Banner */}
            {testResult && (
                <div className={`p-4 rounded-2xl border text-xs flex items-start gap-3 animate-fadeIn ${
                    testResult.success
                        ? 'bg-emerald-50/90 dark:bg-emerald-950/40 border-emerald-300 dark:border-emerald-700 text-emerald-900 dark:text-emerald-200'
                        : 'bg-rose-50/90 dark:bg-rose-950/40 border-rose-300 dark:border-rose-700 text-rose-900 dark:text-rose-200'
                }`}>
                    {testResult.success ? (
                        <CheckCircle2 className="w-5 h-5 text-emerald-600 shrink-0 mt-0.5" />
                    ) : (
                        <AlertCircle className="w-5 h-5 text-rose-600 shrink-0 mt-0.5" />
                    )}
                    <div className="space-y-1">
                        <div className="font-bold text-sm">
                            {testResult.success ? 'bKash Connection Successful!' : 'bKash Connection Failed!'}
                        </div>
                        <p>{testResult.message}</p>
                        {testResult.expires_in && (
                            <div className="inline-block px-2.5 py-0.5 rounded-md bg-emerald-100 dark:bg-emerald-900/60 font-mono text-[11px] font-bold text-emerald-900 dark:text-emerald-200 mt-1">
                                Token Lifetime: {testResult.expires_in}s
                            </div>
                        )}
                    </div>
                </div>
            )}

            {/* Section 1: Activation & Mode Settings */}
            <div className="bg-white dark:bg-slate-900 rounded-3xl p-6 sm:p-7 border border-slate-200 dark:border-slate-800 shadow-xs space-y-6">
                <div className="flex items-center gap-2.5 text-slate-900 dark:text-white font-bold text-base pb-3 border-b border-slate-100 dark:border-slate-800">
                    <Zap className="w-5 h-5 text-[#E2136E]" />
                    <span>{isBn ? 'গেটওয়ে স্ট্যাটাস ও মোড' : 'Gateway Status & Mode'}</span>
                </div>

                {/* Enable Toggle */}
                <div className="p-4 rounded-2xl bg-slate-50 dark:bg-slate-800/60 border border-slate-200/80 dark:border-slate-700/80 flex items-center justify-between">
                    <div>
                        <span className="block text-sm font-bold text-slate-800 dark:text-slate-100">
                            {isBn ? 'bKash অনলাইন পেমেন্ট চালু রাখুন' : 'Enable bKash Checkout'}
                        </span>
                        <span className="text-xs text-slate-500 dark:text-slate-400">
                            {isBn ? 'সক্রিয় থাকলে চেকআউটে সরাসরি বিকাশ পেমেন্ট অপশনটি প্রদর্শিত হবে' : 'Allow students to pay directly using their bKash account at checkout'}
                        </span>
                    </div>
                    <label className="relative inline-flex items-center cursor-pointer">
                        <input
                            type="checkbox"
                            checked={settings.enabled}
                            onChange={(e) => setSettings({ ...settings, enabled: e.target.checked })}
                            className="sr-only peer"
                        />
                        <div className="w-11 h-6 bg-slate-300 peer-focus:outline-hidden rounded-full peer dark:bg-slate-700 peer-checked:after:translate-x-full peer-checked:after:border-white after:content-[''] after:absolute after:top-[2px] after:left-[2px] after:bg-white after:border-slate-300 after:border after:rounded-full after:h-5 after:w-5 after:transition-all dark:border-slate-600 peer-checked:bg-emerald-500"></div>
                    </label>
                </div>

                {/* Environment Mode Selection */}
                <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div
                        onClick={() => setSettings({ ...settings, environment: 'live' })}
                        className={`p-4 rounded-2xl border-2 cursor-pointer transition flex items-start gap-3 ${
                            settings.environment === 'live'
                                ? 'border-[#E2136E] bg-pink-50/40 dark:bg-pink-950/20'
                                : 'border-slate-200 dark:border-slate-800 hover:border-slate-300'
                        }`}
                    >
                        <input
                            type="radio"
                            name="environment"
                            checked={settings.environment === 'live'}
                            onChange={() => setSettings({ ...settings, environment: 'live' })}
                            className="mt-1 text-[#E2136E] focus:ring-[#E2136E]"
                        />
                        <div>
                            <span className="block text-xs font-bold text-slate-900 dark:text-white">
                                {isBn ? 'লাইভ প্রোডাকশন (Live Production)' : 'Live Production'}
                            </span>
                            <span className="text-[11px] text-slate-500 dark:text-slate-400">
                                {isBn ? 'প্রকৃত পেমেন্ট লেনদেনের জন্য লাইভ মার্চেন্ট এপিআই ব্যবহার হবে।' : 'Real transactions with live merchant credentials'}
                            </span>
                        </div>
                    </div>

                    <div
                        onClick={() => setSettings({ ...settings, environment: 'sandbox' })}
                        className={`p-4 rounded-2xl border-2 cursor-pointer transition flex items-start gap-3 ${
                            settings.environment === 'sandbox'
                                ? 'border-amber-500 bg-amber-50/40 dark:bg-amber-950/20'
                                : 'border-slate-200 dark:border-slate-800 hover:border-slate-300'
                        }`}
                    >
                        <input
                            type="radio"
                            name="environment"
                            checked={settings.environment === 'sandbox'}
                            onChange={() => setSettings({ ...settings, environment: 'sandbox' })}
                            className="mt-1 text-amber-500 focus:ring-amber-500"
                        />
                        <div>
                            <span className="block text-xs font-bold text-slate-900 dark:text-white">
                                {isBn ? 'স্যান্ডবক্স টেস্টিং (Sandbox Testing)' : 'Sandbox Testing'}
                            </span>
                            <span className="text-[11px] text-slate-500 dark:text-slate-400">
                                {isBn ? 'বিকাশের টেস্ট এনভায়রনমেন্ট (সিমুলেটেড পেমেন্ট পরীক্ষার জন্য)' : 'Testing mode with dummy bKash numbers'}
                            </span>
                        </div>
                    </div>
                </div>

                {/* Display Name, Description & Merchant Number */}
                <div className="grid grid-cols-1 md:grid-cols-3 gap-5 pt-2">
                    <div>
                        <label className="block text-xs font-bold text-slate-700 dark:text-slate-300 mb-1.5">
                            {isBn ? 'চেকআউটে প্রদর্শন নাম (Display Name)' : 'Display Name on Checkout'}
                        </label>
                        <input
                            type="text"
                            value={settings.display_name || ''}
                            onChange={(e) => setSettings({ ...settings, display_name: e.target.value })}
                            placeholder="Pay with bKash (বিকাশ)"
                            className="w-full px-4 py-2.5 bg-slate-50 dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-xl text-xs font-medium text-slate-800 dark:text-white focus:ring-2 focus:ring-pink-500 focus:outline-hidden"
                        />
                    </div>
                    <div>
                        <label className="block text-xs font-bold text-slate-700 dark:text-slate-300 mb-1.5">
                            {isBn ? 'নির্দেশনা / সাবটাইটেল (Description)' : 'Customer Description'}
                        </label>
                        <input
                            type="text"
                            value={settings.description || ''}
                            onChange={(e) => setSettings({ ...settings, description: e.target.value })}
                            placeholder="বিকাশ অ্যাকাউন্ট দিয়ে সরাসরি পেমেন্ট করুন"
                            className="w-full px-4 py-2.5 bg-slate-50 dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-xl text-xs font-medium text-slate-800 dark:text-white focus:ring-2 focus:ring-pink-500 focus:outline-hidden"
                        />
                    </div>
                    <div>
                        <label className="block text-xs font-bold text-slate-700 dark:text-slate-300 mb-1.5">
                            {isBn ? 'মার্চেন্ট নম্বর (Merchant Number)' : 'Merchant Wallet Number'}
                        </label>
                        <input
                            type="text"
                            value={settings.merchant_number || ''}
                            onChange={(e) => setSettings({ ...settings, merchant_number: e.target.value })}
                            placeholder="017XXXXXXXX"
                            className="w-full px-4 py-2.5 bg-slate-50 dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-xl text-xs font-medium text-slate-800 dark:text-white focus:ring-2 focus:ring-pink-500 focus:outline-hidden"
                        />
                    </div>
                </div>
            </div>

            {/* Section 2: Live Production Credentials */}
            <div className={`bg-white dark:bg-slate-900 rounded-3xl p-6 sm:p-7 border shadow-xs space-y-5 transition ${
                settings.environment === 'live'
                    ? 'border-[#E2136E] ring-2 ring-pink-500/20'
                    : 'border-slate-200 dark:border-slate-800 opacity-90'
            }`}>
                <div className="flex items-center justify-between pb-3 border-b border-slate-100 dark:border-slate-800">
                    <div className="flex items-center gap-2.5">
                        <div className="w-8 h-8 rounded-xl bg-pink-100 dark:bg-pink-950/60 text-[#E2136E] flex items-center justify-center font-bold">
                            <ShieldCheck className="w-4 h-4" />
                        </div>
                        <div>
                            <div className="flex items-center gap-2">
                                <span className="font-bold text-slate-900 dark:text-white text-base">
                                    {isBn ? 'লাইভ মার্চেন্ট ক্রিডেনশিয়ালস (Live Production API)' : 'Live Credentials (Production API)'}
                                </span>
                                <span className="px-2 py-0.5 rounded-full text-[10px] font-black bg-pink-100 dark:bg-pink-900/50 text-[#E2136E] uppercase">
                                    Live Mode
                                </span>
                            </div>
                            <span className="text-[11px] text-slate-500">
                                {isBn ? 'বিকাশ বাণিজ্যিক মার্চেন্ট অ্যাকাউন্ট থেকে প্রাপ্ত লাইভ API ক্রেডেনশিয়াল' : 'Real payments processed with these credentials'}
                            </span>
                        </div>
                    </div>

                    <a
                        href="https://merchant.bkash.com"
                        target="_blank"
                        rel="noreferrer"
                        className="inline-flex items-center gap-1.5 text-xs text-[#E2136E] hover:underline font-semibold"
                    >
                        <span>bKash Merchant Portal</span>
                        <ExternalLink className="w-3.5 h-3.5" />
                    </a>
                </div>

                <div className="grid grid-cols-1 md:grid-cols-2 gap-5">
                    <div>
                        <label className="block text-xs font-bold text-slate-700 dark:text-slate-300 mb-1.5">
                            Live App Key <span className="text-rose-500">*</span>
                        </label>
                        <input
                            type="text"
                            value={settings.live_app_key || ''}
                            onChange={(e) => setSettings({ ...settings, live_app_key: e.target.value })}
                            placeholder="bKash Live App Key"
                            className="w-full px-4 py-2.5 bg-slate-50 dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-xl text-xs font-mono text-slate-800 dark:text-white focus:ring-2 focus:ring-pink-500 focus:outline-hidden"
                        />
                    </div>

                    <div>
                        <label className="block text-xs font-bold text-slate-700 dark:text-slate-300 mb-1.5">
                            Live App Secret <span className="text-rose-500">*</span>
                        </label>
                        <div className="relative">
                            <input
                                type={showLiveSecret ? 'text' : 'password'}
                                value={settings.live_app_secret || ''}
                                onChange={(e) => setSettings({ ...settings, live_app_secret: e.target.value })}
                                placeholder="••••••••••••••••••••••••"
                                className="w-full pl-4 pr-10 py-2.5 bg-slate-50 dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-xl text-xs font-mono text-slate-800 dark:text-white focus:ring-2 focus:ring-pink-500 focus:outline-hidden"
                            />
                            <button
                                type="button"
                                onClick={() => setShowLiveSecret(!showLiveSecret)}
                                className="absolute right-3 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-600 dark:hover:text-slate-200"
                            >
                                {showLiveSecret ? <EyeOff className="w-4 h-4" /> : <Eye className="w-4 h-4" />}
                            </button>
                        </div>
                    </div>

                    <div>
                        <label className="block text-xs font-bold text-slate-700 dark:text-slate-300 mb-1.5">
                            Live Username <span className="text-rose-500">*</span>
                        </label>
                        <input
                            type="text"
                            value={settings.live_username || ''}
                            onChange={(e) => setSettings({ ...settings, live_username: e.target.value })}
                            placeholder="bKash Live Username"
                            className="w-full px-4 py-2.5 bg-slate-50 dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-xl text-xs font-mono text-slate-800 dark:text-white focus:ring-2 focus:ring-pink-500 focus:outline-hidden"
                        />
                    </div>

                    <div>
                        <label className="block text-xs font-bold text-slate-700 dark:text-slate-300 mb-1.5">
                            Live Password <span className="text-rose-500">*</span>
                        </label>
                        <div className="relative">
                            <input
                                type={showLivePassword ? 'text' : 'password'}
                                value={settings.live_password || ''}
                                onChange={(e) => setSettings({ ...settings, live_password: e.target.value })}
                                placeholder="••••••••••••••••••••••••"
                                className="w-full pl-4 pr-10 py-2.5 bg-slate-50 dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-xl text-xs font-mono text-slate-800 dark:text-white focus:ring-2 focus:ring-pink-500 focus:outline-hidden"
                            />
                            <button
                                type="button"
                                onClick={() => setShowLivePassword(!showLivePassword)}
                                className="absolute right-3 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-600 dark:hover:text-slate-200"
                            >
                                {showLivePassword ? <EyeOff className="w-4 h-4" /> : <Eye className="w-4 h-4" />}
                            </button>
                        </div>
                    </div>
                </div>

                <div className="p-3 rounded-xl bg-pink-50/60 dark:bg-pink-950/20 border border-pink-200/60 dark:border-pink-900/40 text-[11px] text-pink-900 dark:text-pink-300 flex items-center gap-2">
                    <Lock className="w-3.5 h-3.5 shrink-0" />
                    <span>
                        {isBn 
                            ? 'লাইভ ক্রিডেনশিয়ালস এনক্রিপ্ট করে ডাটাবেজে সংরক্ষিত থাকে। গোপন পাসওয়ার্ড সবসময় সুরক্ষিত রাখুন।'
                            : 'Live credentials are encrypted and stored safely. Passwords and secrets are kept confidential.'}
                    </span>
                </div>
            </div>

            {/* Section 3: Sandbox (Testing) Credentials */}
            <div className={`bg-white dark:bg-slate-900 rounded-3xl p-6 sm:p-7 border shadow-xs space-y-5 transition ${
                settings.environment === 'sandbox'
                    ? 'border-amber-400 ring-2 ring-amber-500/20'
                    : 'border-slate-200 dark:border-slate-800 opacity-90'
            }`}>
                <div className="flex items-center justify-between pb-3 border-b border-slate-100 dark:border-slate-800">
                    <div className="flex items-center gap-2.5">
                        <div className="w-8 h-8 rounded-xl bg-amber-100 dark:bg-amber-950/60 text-amber-600 dark:text-amber-400 flex items-center justify-center font-bold">
                            <Server className="w-4 h-4" />
                        </div>
                        <div>
                            <div className="flex items-center gap-2">
                                <span className="font-bold text-slate-900 dark:text-white text-base">
                                    {isBn ? 'স্যান্ডবক্স টেস্টিং ক্রিডেনশিয়ালস (Sandbox API)' : 'Sandbox Credentials (Testing API)'}
                                </span>
                                <span className="px-2 py-0.5 rounded-full text-[10px] font-black bg-amber-100 dark:bg-amber-900/50 text-amber-800 dark:text-amber-300 uppercase">
                                    Sandbox
                                </span>
                            </div>
                            <span className="text-[11px] text-slate-500">
                                {isBn ? 'বিকাশের টেস্ট এনভায়রনমেন্ট ক্রেডেনশিয়াল (Default Sandbox Tokenized Keys)' : 'Development credentials for integration testing'}
                            </span>
                        </div>
                    </div>
                </div>

                <div className="grid grid-cols-1 md:grid-cols-2 gap-5">
                    <div>
                        <label className="block text-xs font-bold text-slate-700 dark:text-slate-300 mb-1.5">
                            Sandbox App Key
                        </label>
                        <input
                            type="text"
                            value={settings.sandbox_app_key || ''}
                            onChange={(e) => setSettings({ ...settings, sandbox_app_key: e.target.value })}
                            placeholder="Sandbox App Key"
                            className="w-full px-4 py-2.5 bg-slate-50 dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-xl text-xs font-mono text-slate-800 dark:text-white focus:ring-2 focus:ring-amber-500 focus:outline-hidden"
                        />
                    </div>

                    <div>
                        <label className="block text-xs font-bold text-slate-700 dark:text-slate-300 mb-1.5">
                            Sandbox App Secret
                        </label>
                        <div className="relative">
                            <input
                                type={showSandboxSecret ? 'text' : 'password'}
                                value={settings.sandbox_app_secret || ''}
                                onChange={(e) => setSettings({ ...settings, sandbox_app_secret: e.target.value })}
                                placeholder="••••••••••••••••••••••••"
                                className="w-full pl-4 pr-10 py-2.5 bg-slate-50 dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-xl text-xs font-mono text-slate-800 dark:text-white focus:ring-2 focus:ring-amber-500 focus:outline-hidden"
                            />
                            <button
                                type="button"
                                onClick={() => setShowSandboxSecret(!showSandboxSecret)}
                                className="absolute right-3 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-600 dark:hover:text-slate-200"
                            >
                                {showSandboxSecret ? <EyeOff className="w-4 h-4" /> : <Eye className="w-4 h-4" />}
                            </button>
                        </div>
                    </div>

                    <div>
                        <label className="block text-xs font-bold text-slate-700 dark:text-slate-300 mb-1.5">
                            Sandbox Username
                        </label>
                        <input
                            type="text"
                            value={settings.sandbox_username || ''}
                            onChange={(e) => setSettings({ ...settings, sandbox_username: e.target.value })}
                            placeholder="sandboxTokenizedUser02"
                            className="w-full px-4 py-2.5 bg-slate-50 dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-xl text-xs font-mono text-slate-800 dark:text-white focus:ring-2 focus:ring-amber-500 focus:outline-hidden"
                        />
                    </div>

                    <div>
                        <label className="block text-xs font-bold text-slate-700 dark:text-slate-300 mb-1.5">
                            Sandbox Password
                        </label>
                        <div className="relative">
                            <input
                                type={showSandboxPassword ? 'text' : 'password'}
                                value={settings.sandbox_password || ''}
                                onChange={(e) => setSettings({ ...settings, sandbox_password: e.target.value })}
                                placeholder="••••••••••••••••••••••••"
                                className="w-full pl-4 pr-10 py-2.5 bg-slate-50 dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-xl text-xs font-mono text-slate-800 dark:text-white focus:ring-2 focus:ring-amber-500 focus:outline-hidden"
                            />
                            <button
                                type="button"
                                onClick={() => setShowSandboxPassword(!showSandboxPassword)}
                                className="absolute right-3 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-600 dark:hover:text-slate-200"
                            >
                                {showSandboxPassword ? <EyeOff className="w-4 h-4" /> : <Eye className="w-4 h-4" />}
                            </button>
                        </div>
                    </div>
                </div>
            </div>

            {/* Section 4: Webhook & Return URLs */}
            <div className="bg-white dark:bg-slate-900 rounded-3xl p-6 sm:p-7 border border-slate-200 dark:border-slate-800 shadow-xs space-y-5">
                <div className="flex items-center gap-2.5 text-slate-900 dark:text-white font-bold text-base pb-3 border-b border-slate-100 dark:border-slate-800">
                    <Info className="w-5 h-5 text-sky-500" />
                    <span>{isBn ? 'রিটার্ন ও কলব্যাক URL (Callback & Return URL)' : 'Callback & Return URLs'}</span>
                </div>

                <p className="text-xs text-slate-500 dark:text-slate-400">
                    {isBn 
                        ? 'বিকাশ পেমেন্ট গেটওয়েতে লেনদেন শেষে শিক্ষার্থী স্বয়ংক্রিয়ভাবে নিচের কলব্যাক URL এ রিডাইরেক্ট হবে। বিকাশ মার্চেন্ট পোর্টালে এই URL সেট করার প্রয়োজন হলে এটি কপি করে দিন:'
                        : 'Students are automatically redirected to this URL after completing or cancelling their bKash checkout payment:'}
                </p>

                <div className="space-y-4">
                    <div>
                        <label className="block text-xs font-bold text-slate-700 dark:text-slate-300 mb-1">
                            bKash Return Callback URL
                        </label>
                        <div className="flex items-center gap-2">
                            <input
                                type="text"
                                readOnly
                                value={callbackUrl}
                                className="w-full px-4 py-2.5 bg-slate-100 dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-xl text-xs font-mono text-slate-700 dark:text-slate-300 focus:outline-hidden select-all"
                            />
                            <button
                                type="button"
                                onClick={() => handleCopy(callbackUrl, 'callback')}
                                className="px-4 py-2.5 rounded-xl border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 hover:bg-slate-50 dark:hover:bg-slate-700 text-xs font-bold text-slate-700 dark:text-slate-200 flex items-center gap-1.5 shrink-0 transition"
                            >
                                {copiedKey === 'callback' ? <Check className="w-4 h-4 text-emerald-500" /> : <Copy className="w-4 h-4" />}
                                <span>{copiedKey === 'callback' ? (isBn ? 'কপি হয়েছে' : 'Copied') : (isBn ? 'কপি' : 'Copy')}</span>
                            </button>
                        </div>
                    </div>
                </div>
            </div>

            {/* Section 5: Step-by-Step Guide */}
            <div className="bg-gradient-to-br from-slate-900 to-slate-950 text-white rounded-3xl p-6 sm:p-7 border border-slate-800 shadow-md space-y-4">
                <div className="flex items-center gap-2.5 pb-3 border-b border-slate-800 text-pink-400 font-bold text-sm">
                    <HelpCircle className="w-5 h-5" />
                    <span>{isBn ? 'bKash মার্চেন্ট গেটওয়ে সেটআপ গাইড' : 'bKash Merchant Setup Guide'}</span>
                </div>

                <div className="grid grid-cols-1 md:grid-cols-3 gap-4 text-xs text-slate-300">
                    <div className="p-4 rounded-2xl bg-white/5 border border-white/10 space-y-2">
                        <div className="w-7 h-7 rounded-xl bg-pink-500 text-white flex items-center justify-center font-black text-xs">
                            ১
                        </div>
                        <h4 className="font-bold text-white text-xs">
                            {isBn ? '১. মার্চেন্ট অ্যাকাউন্ট' : '1. Merchant Account'}
                        </h4>
                        <p className="text-[11px] leading-relaxed text-slate-300">
                            {isBn 
                                ? 'বিকাশের বাণিজ্যিক মার্চেন্ট অ্যাকাউন্ট ও Tokenized Checkout সুবিধা সক্রিয় করুন।'
                                : 'Acquire a commercial bKash Merchant account with Tokenized Checkout feature enabled.'}
                        </p>
                    </div>

                    <div className="p-4 rounded-2xl bg-white/5 border border-white/10 space-y-2">
                        <div className="w-7 h-7 rounded-xl bg-pink-500 text-white flex items-center justify-center font-black text-xs">
                            ২
                        </div>
                        <h4 className="font-bold text-white text-xs">
                            {isBn ? '২. আইপি হোয়াইটলিস্ট' : '2. IP Whitelist'}
                        </h4>
                        <p className="text-[11px] leading-relaxed text-slate-300">
                            {isBn 
                                ? 'বিকাশ সিকিউরিটির জন্য আপনার হোস্টিং সার্ভার আইপি বিকাশ টিমের মাধ্যমে হোয়াইটলিস্ট (Whitelist) করাতে হতে পারে।'
                                : 'bKash requires your server IP to be whitelisted in their firewalls for Live production calls.'}
                        </p>
                    </div>

                    <div className="p-4 rounded-2xl bg-white/5 border border-white/10 space-y-2">
                        <div className="w-7 h-7 rounded-xl bg-pink-500 text-white flex items-center justify-center font-black text-xs">
                            ৩
                        </div>
                        <h4 className="font-bold text-white text-xs">
                            {isBn ? '৩. টেস্ট ও সক্রিয়করণ' : '3. Test & Activate'}
                        </h4>
                        <p className="text-[11px] leading-relaxed text-slate-300">
                            {isBn 
                                ? 'ক্রেডেনশিয়াল ইনপুট দিয়ে "কানেকশন টেস্ট করুন" বাটনে ক্লিক করুন। সফল হলে "চালু রাখুন" টগল অন করে সেভ করুন।'
                                : 'Enter your credentials, hit "Test Connection", toggle "Enable", and click "Save Changes".'}
                        </p>
                    </div>
                </div>
            </div>
        </div>
    );
};