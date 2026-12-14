import React, { useState, useEffect } from 'react';
import { apiClient } from '../../api/client';
import { 
    Settings, 
    Save, 
    CheckCircle2, 
    Mail, 
    Phone, 
    Loader2,
    Video,
    ShieldCheck,
    Eye,
    Sliders,
    Sparkles,
    UserCheck,
    Gauge,
    Layers,
    Type
} from 'lucide-react';
import { useLanguage } from '../../context/LanguageContext';
import { useSettings } from '../../context/SettingsContext';
import { PlyrSettings } from '../../types';

type WatermarkField = 'name' | 'email' | 'phone' | 'reg_no';

export const AdminSettingsPage: React.FC = () => {
    const { t } = useLanguage();
    const { refreshSettings, updateSettingsLocally } = useSettings();

    const [activeTab, setActiveTab] = useState<'general' | 'plyr'>('plyr');

    // Contact settings
    const [contactEmail, setContactEmail] = useState('');
    const [contactPhone, setContactPhone] = useState('');

    // Plyr Watermark settings
    const [watermarkEnabled, setWatermarkEnabled] = useState(false);
    const [watermarkFields, setWatermarkFields] = useState<WatermarkField[]>(['name', 'phone']);
    const [watermarkOpacity, setWatermarkOpacity] = useState(35);
    const [watermarkSpeed, setWatermarkSpeed] = useState<'slow' | 'normal' | 'fast'>('normal');
    const [watermarkFontSize, setWatermarkFontSize] = useState<'xs' | 'small' | 'medium'>('small');
    const [watermarkStyle, setWatermarkStyle] = useState<'badge' | 'text'>('badge');

    // Live preview moving position
    const [previewPos, setPreviewPos] = useState({ x: 18, y: 22 });

    const [saving, setSaving] = useState(false);
    const [loading, setLoading] = useState(true);
    const [successMessage, setSuccessMessage] = useState<string | null>(null);

    useEffect(() => {
        fetchSettings();
    }, []);

    const fetchSettings = async () => {
        try {
            const { data } = await apiClient.get('/settings');
            setContactEmail(data.contact_email || '');
            setContactPhone(data.contact_phone || '');

            if (data.plyr_settings) {
                const ps = data.plyr_settings;
                setWatermarkEnabled(Boolean(ps.watermark_enabled));
                if (Array.isArray(ps.watermark_fields)) {
                    setWatermarkFields(ps.watermark_fields);
                }
                if (ps.watermark_opacity) {
                    setWatermarkOpacity(Number(ps.watermark_opacity));
                }
                if (ps.watermark_speed) {
                    setWatermarkSpeed(ps.watermark_speed);
                }
                if (ps.watermark_font_size) {
                    setWatermarkFontSize(ps.watermark_font_size);
                }
                if (ps.watermark_style) {
                    setWatermarkStyle(ps.watermark_style);
                }
            }
        } catch (err) {
            console.error('Failed to fetch settings:', err);
        } finally {
            setLoading(false);
        }
    };

    // Live preview position movement timer
    const speedSeconds = {
        slow: { interval: 8000, transitionSec: 5 },
        normal: { interval: 5000, transitionSec: 3.5 },
        fast: { interval: 3000, transitionSec: 2 },
    }[watermarkSpeed];

    useEffect(() => {
        if (!watermarkEnabled && activeTab !== 'plyr') return;

        const movePreview = () => {
            const nextX = Math.floor(Math.random() * 52) + 8;
            const nextY = Math.floor(Math.random() * 52) + 12;
            setPreviewPos({ x: nextX, y: nextY });
        };

        movePreview();
        const timer = setInterval(movePreview, speedSeconds.interval);
        return () => clearInterval(timer);
    }, [watermarkSpeed, watermarkEnabled, activeTab, speedSeconds.interval]);

    const toggleField = (field: WatermarkField) => {
        setWatermarkFields((prev) => {
            if (prev.includes(field)) {
                if (prev.length === 1) return prev; // Keep at least one
                return prev.filter(f => f !== field);
            } else {
                return [...prev, field];
            }
        });
    };

    const applyPreset = (preset: 'name_phone' | 'name_email' | 'phone_only' | 'email_only' | 'reg_only' | 'all') => {
        switch (preset) {
            case 'name_phone':
                setWatermarkFields(['name', 'phone']);
                break;
            case 'name_email':
                setWatermarkFields(['name', 'email']);
                break;
            case 'phone_only':
                setWatermarkFields(['phone']);
                break;
            case 'email_only':
                setWatermarkFields(['email']);
                break;
            case 'reg_only':
                setWatermarkFields(['reg_no']);
                break;
            case 'all':
                setWatermarkFields(['name', 'phone', 'email', 'reg_no']);
                break;
        }
    };

    // Construct preview sample text
    const sampleStudent = {
        name: 'Mohammad Arpon',
        email: 'student@monologueedu.com',
        phone: '01712345678',
        reg_no: 'ID: 2026-1042',
    };

    const previewParts: string[] = [];
    if (watermarkFields.includes('name')) previewParts.push(sampleStudent.name);
    if (watermarkFields.includes('phone')) previewParts.push(sampleStudent.phone);
    if (watermarkFields.includes('email')) previewParts.push(sampleStudent.email);
    if (watermarkFields.includes('reg_no')) previewParts.push(sampleStudent.reg_no);
    const previewWatermarkText = previewParts.length > 0 ? previewParts.join(' • ') : sampleStudent.name;

    const handleSave = async (e: React.FormEvent) => {
        e.preventDefault();
        setSaving(true);
        setSuccessMessage(null);
        try {
            const plyrPayload: PlyrSettings = {
                watermark_enabled: watermarkEnabled,
                watermark_fields: watermarkFields,
                watermark_format: watermarkFields.join('_'),
                watermark_opacity: watermarkOpacity,
                watermark_speed: watermarkSpeed,
                watermark_font_size: watermarkFontSize,
                watermark_color: '#ffffff',
                watermark_style: watermarkStyle,
            };

            const updatePayload = {
                default_language: 'en',
                contact_email: contactEmail,
                contact_phone: contactPhone,
                plyr_settings: plyrPayload,
            };

            const genRes = await apiClient.put('/admin/website-settings', updatePayload);

            updateSettingsLocally(updatePayload);
            await refreshSettings();

            setSuccessMessage(genRes.data.message || 'সেটিংস সফলভাবে সংরক্ষণ করা হয়েছে।');
            setTimeout(() => setSuccessMessage(null), 4000);
        } catch (err: any) {
            setSuccessMessage(null);
            alert(err.response?.data?.message || 'Failed to save settings.');
        } finally {
            setSaving(false);
        }
    };

    if (loading) {
        return (
            <div className="p-16 flex flex-col items-center justify-center text-slate-400 gap-3">
                <Loader2 className="w-8 h-8 animate-spin text-sky-600" />
                <span className="text-sm font-semibold">{t.common.loading}</span>
            </div>
        );
    }

    return (
        <div className="max-w-5xl mx-auto space-y-8 pb-16">
            {/* Header */}
            <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                <div>
                    <h2 className="text-2xl font-black text-slate-900 tracking-tight flex items-center gap-2.5">
                        <Settings className="w-7 h-7 text-sky-600" />
                        <span>ওয়েবসাইট ও সিস্টেম সেটিংস</span>
                    </h2>
                    <p className="text-xs text-slate-500 mt-0.5">
                        ভিডিও প্লেয়ার ওয়াটারমার্ক, কন্টাক্ট সাপোর্ট এবং ওয়েবসাইটের মূল কনফিগারেশন নিয়ন্ত্রণ করুন
                    </p>
                </div>
            </div>

            {/* Success Alert */}
            {successMessage && (
                <div className="p-4 bg-emerald-50 border border-emerald-200 rounded-2xl flex items-center gap-3 text-emerald-800 text-sm font-semibold animate-in fade-in shadow-xs">
                    <CheckCircle2 className="w-5 h-5 text-emerald-600 shrink-0" />
                    <span>{successMessage}</span>
                </div>
            )}

            {/* Navigation Tabs */}
            <div className="flex items-center gap-2 border-b border-slate-200 pb-3">
                <button
                    type="button"
                    onClick={() => setActiveTab('plyr')}
                    className={`px-4 py-2.5 rounded-xl font-bold text-xs flex items-center gap-2 transition-all cursor-pointer ${
                        activeTab === 'plyr'
                            ? 'bg-sky-600 text-white shadow-md shadow-sky-600/20'
                            : 'bg-white text-slate-600 hover:bg-slate-100 border border-slate-200'
                    }`}
                >
                    <Video className="w-4 h-4" />
                    <span>ভিডিও প্লেয়ার ও ওয়াটারমার্ক (Plyr Configuration)</span>
                </button>
                <button
                    type="button"
                    onClick={() => setActiveTab('general')}
                    className={`px-4 py-2.5 rounded-xl font-bold text-xs flex items-center gap-2 transition-all cursor-pointer ${
                        activeTab === 'general'
                            ? 'bg-sky-600 text-white shadow-md shadow-sky-600/20'
                            : 'bg-white text-slate-600 hover:bg-slate-100 border border-slate-200'
                    }`}
                >
                    <Mail className="w-4 h-4" />
                    <span>যোগাযোগ ও সাধারণ সেটিংস (Contact & General)</span>
                </button>
            </div>

            <form onSubmit={handleSave} className="space-y-8">
                {activeTab === 'plyr' && (
                    <div className="space-y-8 animate-in fade-in">
                        {/* Master Watermark Switch Card */}
                        <div className="bg-white p-6 sm:p-8 rounded-3xl border border-slate-200/90 shadow-xs space-y-6">
                            <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4 pb-6 border-b border-slate-100">
                                <div className="flex items-start gap-4">
                                    <div className="w-12 h-12 rounded-2xl bg-sky-100 text-sky-600 flex items-center justify-center font-bold shrink-0">
                                        <ShieldCheck className="w-6 h-6" />
                                    </div>
                                    <div>
                                        <h3 className="text-lg font-bold text-slate-900 flex items-center gap-2">
                                            <span>ডাইনামিক ভিডিও ওয়াটারমার্ক (Anti-Piracy Watermark)</span>
                                            {watermarkEnabled ? (
                                                <span className="px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-emerald-100 text-emerald-700 border border-emerald-200">
                                                    সক্রিয় (Active)
                                                </span>
                                            ) : (
                                                <span className="px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-slate-100 text-slate-600 border border-slate-200">
                                                    নিষ্ক্রিয় (Disabled)
                                                </span>
                                            )}
                                        </h3>
                                        <p className="text-xs text-slate-500 mt-1 max-w-2xl leading-relaxed">
                                            শিক্ষার্থীদের স্ক্রিন রেকর্ডিং বা অননুমোদিত ভিডিও পাইরেসি প্রতিরোধ করতে ভিডিও স্ক্রিনের উপরে শিক্ষার্থীর নিজস্ব নাম, ফোন নম্বর, ইমেইল অথবা আইডি নিরবচ্ছিন্নভাবে ভাসমান অবস্থায় চলাচল (দৌড়াতে) করবে।
                                        </p>
                                    </div>
                                </div>

                                <div className="shrink-0 flex items-center gap-3">
                                    <label className="relative inline-flex items-center cursor-pointer select-none">
                                        <input
                                            type="checkbox"
                                            checked={watermarkEnabled}
                                            onChange={(e) => setWatermarkEnabled(e.target.checked)}
                                            className="sr-only peer"
                                        />
                                        <div className="w-14 h-7 bg-slate-200 peer-focus:outline-none rounded-full peer peer-checked:after:translate-x-full peer-checked:after:border-white after:content-[''] after:absolute after:top-[2px] after:left-[4px] after:bg-white after:border-slate-300 after:border after:rounded-full after:h-6 after:w-6 after:transition-all peer-checked:bg-sky-600"></div>
                                    </label>
                                </div>
                            </div>

                            {/* Options if Enabled */}
                            <div className={`space-y-8 transition-all ${watermarkEnabled ? 'opacity-100' : 'opacity-50 pointer-events-none'}`}>
                                {/* Step 1: Select Dynamic Fields */}
                                <div className="space-y-4">
                                    <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                                        <label className="text-sm font-bold text-slate-900 flex items-center gap-2">
                                            <UserCheck className="w-4 h-4 text-sky-600" />
                                            <span>১. ভিডিওর উপরে কোন তথ্যগুলো প্রদর্শিত হবে? (Select Dynamic Fields)</span>
                                        </label>
                                        <span className="text-xs text-slate-400">
                                            (লগইন করা শিক্ষার্থীর ডাটাবেজ থেকে স্বয়ংক্রিয়ভাবে ডাটা লোড হবে)
                                        </span>
                                    </div>

                                    {/* Field Selector Cards */}
                                    <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
                                        <div 
                                            onClick={() => toggleField('name')}
                                            className={`p-4 rounded-2xl border transition-all cursor-pointer flex items-center justify-between ${
                                                watermarkFields.includes('name')
                                                    ? 'bg-sky-50 border-sky-400 text-sky-950 font-bold shadow-xs'
                                                    : 'bg-white border-slate-200 text-slate-600 hover:border-slate-300'
                                            }`}
                                        >
                                            <div className="flex items-center gap-3">
                                                <input 
                                                    type="checkbox" 
                                                    checked={watermarkFields.includes('name')} 
                                                    readOnly 
                                                    className="w-4 h-4 text-sky-600 rounded"
                                                />
                                                <div>
                                                    <div className="text-xs font-bold">শিক্ষার্থীর নাম</div>
                                                    <div className="text-[10px] text-slate-400">যেমন: Mohammad Arpon</div>
                                                </div>
                                            </div>
                                        </div>

                                        <div 
                                            onClick={() => toggleField('phone')}
                                            className={`p-4 rounded-2xl border transition-all cursor-pointer flex items-center justify-between ${
                                                watermarkFields.includes('phone')
                                                    ? 'bg-sky-50 border-sky-400 text-sky-950 font-bold shadow-xs'
                                                    : 'bg-white border-slate-200 text-slate-600 hover:border-slate-300'
                                            }`}
                                        >
                                            <div className="flex items-center gap-3">
                                                <input 
                                                    type="checkbox" 
                                                    checked={watermarkFields.includes('phone')} 
                                                    readOnly 
                                                    className="w-4 h-4 text-sky-600 rounded"
                                                />
                                                <div>
                                                    <div className="text-xs font-bold">ফোন নম্বর (Phone)</div>
                                                    <div className="text-[10px] text-slate-400">যেমন: 01712345678</div>
                                                </div>
                                            </div>
                                        </div>

                                        <div 
                                            onClick={() => toggleField('email')}
                                            className={`p-4 rounded-2xl border transition-all cursor-pointer flex items-center justify-between ${
                                                watermarkFields.includes('email')
                                                    ? 'bg-sky-50 border-sky-400 text-sky-950 font-bold shadow-xs'
                                                    : 'bg-white border-slate-200 text-slate-600 hover:border-slate-300'
                                            }`}
                                        >
                                            <div className="flex items-center gap-3">
                                                <input 
                                                    type="checkbox" 
                                                    checked={watermarkFields.includes('email')} 
                                                    readOnly 
                                                    className="w-4 h-4 text-sky-600 rounded"
                                                />
                                                <div>
                                                    <div className="text-xs font-bold">ইমেইল এড্রেস (Email)</div>
                                                    <div className="text-[10px] text-slate-400">যেমন: student@mail.com</div>
                                                </div>
                                            </div>
                                        </div>

                                        <div 
                                            onClick={() => toggleField('reg_no')}
                                            className={`p-4 rounded-2xl border transition-all cursor-pointer flex items-center justify-between ${
                                                watermarkFields.includes('reg_no')
                                                    ? 'bg-sky-50 border-sky-400 text-sky-950 font-bold shadow-xs'
                                                    : 'bg-white border-slate-200 text-slate-600 hover:border-slate-300'
                                            }`}
                                        >
                                            <div className="flex items-center gap-3">
                                                <input 
                                                    type="checkbox" 
                                                    checked={watermarkFields.includes('reg_no')} 
                                                    readOnly 
                                                    className="w-4 h-4 text-sky-600 rounded"
                                                />
                                                <div>
                                                    <div className="text-xs font-bold">রেজিস্ট্রেশন / রোল নং</div>
                                                    <div className="text-[10px] text-slate-400">যেমন: ID: 2026-1042</div>
                                                </div>
                                            </div>
                                        </div>
                                    </div>

                                    {/* Quick Presets */}
                                    <div className="pt-2 flex flex-wrap items-center gap-2">
                                        <span className="text-xs font-bold text-slate-500 mr-1 flex items-center gap-1">
                                            <Sparkles className="w-3.5 h-3.5 text-amber-500" />
                                            <span>কুইক প্রিসেট:</span>
                                        </span>
                                        <button
                                            type="button"
                                            onClick={() => applyPreset('name_phone')}
                                            className="px-3 py-1 rounded-lg text-xs font-semibold bg-slate-100 hover:bg-slate-200 text-slate-700 transition-colors"
                                        >
                                            নাম + ফোন নম্বর
                                        </button>
                                        <button
                                            type="button"
                                            onClick={() => applyPreset('name_email')}
                                            className="px-3 py-1 rounded-lg text-xs font-semibold bg-slate-100 hover:bg-slate-200 text-slate-700 transition-colors"
                                        >
                                            নাম + ইমেইল
                                        </button>
                                        <button
                                            type="button"
                                            onClick={() => applyPreset('phone_only')}
                                            className="px-3 py-1 rounded-lg text-xs font-semibold bg-slate-100 hover:bg-slate-200 text-slate-700 transition-colors"
                                        >
                                            শুধু ফোন নম্বর
                                        </button>
                                        <button
                                            type="button"
                                            onClick={() => applyPreset('email_only')}
                                            className="px-3 py-1 rounded-lg text-xs font-semibold bg-slate-100 hover:bg-slate-200 text-slate-700 transition-colors"
                                        >
                                            শুধু ইমেইল
                                        </button>
                                        <button
                                            type="button"
                                            onClick={() => applyPreset('reg_only')}
                                            className="px-3 py-1 rounded-lg text-xs font-semibold bg-slate-100 hover:bg-slate-200 text-slate-700 transition-colors"
                                        >
                                            শুধু রেজি: / আইডি
                                        </button>
                                        <button
                                            type="button"
                                            onClick={() => applyPreset('all')}
                                            className="px-3 py-1 rounded-lg text-xs font-semibold bg-slate-100 hover:bg-slate-200 text-slate-700 transition-colors"
                                        >
                                            সকল তথ্য (All)
                                        </button>
                                    </div>
                                </div>

                                {/* Step 2: Movement & Visual Settings */}
                                <div className="grid grid-cols-1 md:grid-cols-3 gap-6 pt-6 border-t border-slate-100">
                                    {/* Opacity Slider */}
                                    <div className="space-y-2.5">
                                        <div className="flex items-center justify-between">
                                            <label className="text-xs font-bold text-slate-700 flex items-center gap-1.5">
                                                <Sliders className="w-3.5 h-3.5 text-slate-400" />
                                                <span>স্বচ্ছতা (Opacity)</span>
                                            </label>
                                            <span className="px-2 py-0.5 rounded-md bg-sky-100 text-sky-700 text-xs font-bold">
                                                {watermarkOpacity}%
                                            </span>
                                        </div>
                                        <input
                                            type="range"
                                            min="15"
                                            max="80"
                                            step="5"
                                            value={watermarkOpacity}
                                            onChange={(e) => setWatermarkOpacity(Number(e.target.value))}
                                            className="w-full h-2 bg-slate-200 rounded-lg appearance-none cursor-pointer accent-sky-600"
                                        />
                                        <p className="text-[11px] text-slate-400">
                                            ভিডিও দেখার স্বাভাবিকতা বজায় রেখে পাইরেসি ধরতে ২৫% থেকে ৪৫% রাখা চমৎকার।
                                        </p>
                                    </div>

                                    {/* Movement Speed */}
                                    <div className="space-y-2.5">
                                        <label className="block text-xs font-bold text-slate-700 flex items-center gap-1.5">
                                            <Gauge className="w-3.5 h-3.5 text-slate-400" />
                                            <span>চলাচলের গতি (Drift Speed)</span>
                                        </label>
                                        <div className="grid grid-cols-3 gap-1.5 bg-slate-100 p-1 rounded-xl">
                                            <button
                                                type="button"
                                                onClick={() => setWatermarkSpeed('slow')}
                                                className={`py-1.5 rounded-lg text-xs font-bold transition-all ${
                                                    watermarkSpeed === 'slow'
                                                        ? 'bg-white text-slate-900 shadow-xs'
                                                        : 'text-slate-600 hover:text-slate-900'
                                                }`}
                                            >
                                                ধীর (Slow)
                                            </button>
                                            <button
                                                type="button"
                                                onClick={() => setWatermarkSpeed('normal')}
                                                className={`py-1.5 rounded-lg text-xs font-bold transition-all ${
                                                    watermarkSpeed === 'normal'
                                                        ? 'bg-white text-sky-600 shadow-xs'
                                                        : 'text-slate-600 hover:text-slate-900'
                                                }`}
                                            >
                                                স্বাভাবিক
                                            </button>
                                            <button
                                                type="button"
                                                onClick={() => setWatermarkSpeed('fast')}
                                                className={`py-1.5 rounded-lg text-xs font-bold transition-all ${
                                                    watermarkSpeed === 'fast'
                                                        ? 'bg-white text-slate-900 shadow-xs'
                                                        : 'text-slate-600 hover:text-slate-900'
                                                }`}
                                            >
                                                দ্রুত (Fast)
                                            </button>
                                        </div>
                                        <p className="text-[11px] text-slate-400">
                                            স্বাভাবিক স্পিডে প্রতি ৭ সেকেন্ডে স্বয়ংক্রিয়ভাবে নতুন অবস্থানে ভেসে যাবে।
                                        </p>
                                    </div>

                                    {/* Font Size & Style */}
                                    <div className="space-y-2.5">
                                        <label className="block text-xs font-bold text-slate-700 flex items-center gap-1.5">
                                            <Type className="w-3.5 h-3.5 text-slate-400" />
                                            <span>ফন্ট সাইজ ও স্টাইল</span>
                                        </label>
                                        <div className="grid grid-cols-2 gap-2">
                                            <select
                                                value={watermarkFontSize}
                                                onChange={(e) => setWatermarkFontSize(e.target.value as any)}
                                                className="px-3 py-2 bg-white border border-slate-200 rounded-xl text-xs font-bold text-slate-700 focus:ring-2 focus:ring-sky-500"
                                            >
                                                <option value="xs">ছোট ফন্ট (10px)</option>
                                                <option value="small">মাঝারি ফন্ট (12px)</option>
                                                <option value="medium">বড় ফন্ট (14px)</option>
                                            </select>

                                            <select
                                                value={watermarkStyle}
                                                onChange={(e) => setWatermarkStyle(e.target.value as any)}
                                                className="px-3 py-2 bg-white border border-slate-200 rounded-xl text-xs font-bold text-slate-700 focus:ring-2 focus:ring-sky-500"
                                            >
                                                <option value="badge">পিল ব্যাজ (Pill Badge)</option>
                                                <option value="text">মিনিমাল টেক্সট (Text)</option>
                                            </select>
                                        </div>
                                        <p className="text-[11px] text-slate-400">
                                            ভিডিও ফ্রেমের সাথে মানানসই টেক্সট সাইজ ও ভিজ্যুয়াল স্টাইল।
                                        </p>
                                    </div>
                                </div>

                                {/* Step 3: Interactive Live Simulator Preview */}
                                <div className="space-y-3 pt-6 border-t border-slate-100">
                                    <div className="flex items-center justify-between">
                                        <label className="text-sm font-bold text-slate-900 flex items-center gap-2">
                                            <Eye className="w-4 h-4 text-sky-600" />
                                            <span>লাইভ ইন্টারঅ্যাক্টিভ প্রিভিউ (Live Watermark Movement Simulator)</span>
                                        </label>
                                        <span className="text-[11px] text-emerald-600 font-bold bg-emerald-50 px-2.5 py-1 rounded-full border border-emerald-200 flex items-center gap-1.5">
                                            <span className="w-2 h-2 rounded-full bg-emerald-500 animate-ping" />
                                            <span>ওয়াটারমার্কটি রিয়েলটাইমে দৌড়াচ্ছে</span>
                                        </span>
                                    </div>

                                    {/* Mock Video Container */}
                                    <div className="relative w-full aspect-video sm:h-72 bg-gradient-to-br from-slate-950 via-slate-900 to-sky-950 rounded-2xl overflow-hidden border border-slate-800 shadow-xl flex items-center justify-center select-none">
                                        {/* Fake Video Backdrop Content */}
                                        <div className="absolute inset-0 flex flex-col items-center justify-center text-slate-600 p-6 text-center space-y-2 pointer-events-none opacity-40">
                                            <Video className="w-12 h-12 stroke-1" />
                                            <div className="text-xs font-semibold">ভিডিও প্লেয়ার ব্যাকগ্রাউন্ড প্রিভিউ স্ক্রিন</div>
                                            <div className="text-[10px] text-slate-500">অনলাইন ক্লাস ও রেকর্ডেড লেকচার চলাকালে ওয়াটারমার্ক স্ক্রিনের চারদিকে ড্রাফট করবে</div>
                                        </div>

                                        {/* Fake Video Bottom Controls Bar */}
                                        <div className="absolute bottom-0 inset-x-0 h-10 bg-slate-950/80 backdrop-blur-sm border-t border-white/5 flex items-center px-4 gap-3 text-slate-400 text-xs pointer-events-none">
                                            <div className="w-3 h-3 rounded-full bg-sky-500" />
                                            <div className="flex-1 h-1.5 bg-slate-800 rounded-full overflow-hidden">
                                                <div className="w-1/3 h-full bg-sky-500 rounded-full" />
                                            </div>
                                            <span className="text-[10px]">10:24 / 45:00</span>
                                        </div>

                                        {/* The Floating Watermark - Pure Text, No Background, No Icon */}
                                        {watermarkEnabled && (
                                            <div
                                                aria-hidden="true"
                                                className="absolute pointer-events-none select-none z-20 will-change-transform text-white drop-shadow-[0_2px_4px_rgba(0,0,0,0.95)]"
                                                style={{
                                                    left: `${previewPos.x}%`,
                                                    top: `${previewPos.y}%`,
                                                    opacity: watermarkOpacity / 100,
                                                    fontSize: watermarkFontSize === 'xs' ? '11px' : watermarkFontSize === 'medium' ? '15px' : '13px',
                                                    fontWeight: 700,
                                                    letterSpacing: '0.03em',
                                                    transition: `left ${speedSeconds.transitionSec}s cubic-bezier(0.25, 1, 0.5, 1), top ${speedSeconds.transitionSec}s cubic-bezier(0.25, 1, 0.5, 1), opacity 0.3s ease`,
                                                }}
                                            >
                                                <span className="whitespace-nowrap">
                                                    {previewWatermarkText}
                                                </span>
                                            </div>
                                        )}
                                    </div>
                                    <p className="text-[11px] text-slate-500 italic text-center">
                                        টিপস: উপরের যেকোনো ফিল্ড, স্পিড বা অপাসিটি পরিবর্তন করলে এই প্রিভিউতে তাৎক্ষণিক পরিবর্তন দেখতে পারবেন।
                                    </p>
                                </div>
                            </div>
                        </div>
                    </div>
                )}

                {activeTab === 'general' && (
                    <div className="space-y-8 animate-in fade-in">
                        {/* Contact & Support Info Card */}
                        <div className="bg-white p-6 sm:p-8 rounded-3xl border border-slate-200/90 shadow-xs space-y-6">
                            <div className="flex items-center gap-3 pb-4 border-b border-slate-100">
                                <div className="w-10 h-10 rounded-xl bg-sky-100 text-sky-600 flex items-center justify-center font-bold">
                                    <Mail className="w-5 h-5" />
                                </div>
                                <div>
                                    <h3 className="text-base font-bold text-slate-900">{t.settings.contactTitle}</h3>
                                    <p className="text-xs text-slate-500">{t.settings.contactSubtitle}</p>
                                </div>
                            </div>

                            <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                <div>
                                    <label className="block text-xs font-bold text-slate-700 mb-1.5 flex items-center gap-1.5">
                                        <Mail className="w-3.5 h-3.5 text-slate-400" />
                                        <span>{t.settings.supportEmail}</span>
                                    </label>
                                    <input
                                        type="email"
                                        value={contactEmail}
                                        onChange={(e) => setContactEmail(e.target.value)}
                                        placeholder="support@monologueedu.com"
                                        className="w-full px-4 py-3 bg-white border border-slate-200 rounded-xl text-sm font-medium focus:ring-2 focus:ring-sky-500"
                                    />
                                </div>

                                <div>
                                    <label className="block text-xs font-bold text-slate-700 mb-1.5 flex items-center gap-1.5">
                                        <Phone className="w-3.5 h-3.5 text-slate-400" />
                                        <span>{t.settings.contactPhone}</span>
                                    </label>
                                    <input
                                        type="text"
                                        value={contactPhone}
                                        onChange={(e) => setContactPhone(e.target.value)}
                                        placeholder="+880 1700 000000"
                                        className="w-full px-4 py-3 bg-white border border-slate-200 rounded-xl text-sm font-medium focus:ring-2 focus:ring-sky-500"
                                    />
                                </div>
                            </div>
                        </div>
                    </div>
                )}

                {/* Save Button */}
                <div className="flex items-center justify-between pt-2">
                    <button
                        type="submit"
                        disabled={saving}
                        className="px-8 py-3.5 bg-sky-600 hover:bg-sky-700 text-white font-bold text-sm rounded-xl shadow-md shadow-sky-600/30 flex items-center gap-2 transition-all cursor-pointer disabled:opacity-50"
                    >
                        {saving ? <Loader2 className="w-4 h-4 animate-spin" /> : <Save className="w-4 h-4" />}
                        <span>{saving ? 'সংরক্ষণ করা হচ্ছে...' : 'সেটিংস সংরক্ষণ করুন (Save Settings)'}</span>
                    </button>
                </div>
            </form>
        </div>
    );
};
