import React, { useState, useEffect } from 'react';
import { apiClient } from '../../api/client';
import { SslcommerzSettings } from '../../types';
import {
    CreditCard,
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
    RefreshCw
} from 'lucide-react';

const DEFAULT_SSLCOMMERZ: SslcommerzSettings = {
    enabled: true,
    environment: 'live',
    live_store_id: '',
    live_store_password: '',
    sandbox_store_id: '',
    sandbox_store_password: '',
    display_name: 'Pay Online',
    description: 'Credit/Debit Card, bKash, Nagad, Rocket or Net Banking via SSLCommerz',
};

export const AdminSslcommerzPage: React.FC = () => {
    const [settings, setSettings] = useState<SslcommerzSettings>(DEFAULT_SSLCOMMERZ);
    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);
    const [testing, setTesting] = useState(false);
    const [successMessage, setSuccessMessage] = useState<string | null>(null);
    const [errorMessage, setErrorMessage] = useState<string | null>(null);
    const [testResult, setTestResult] = useState<{
        success: boolean;
        message: string;
        store_id?: number | string;
        environment?: string;
    } | null>(null);

    const [showLivePassword, setShowLivePassword] = useState(false);
    const [showSandboxPassword, setShowSandboxPassword] = useState(false);
    const [copiedKey, setCopiedKey] = useState<string | null>(null);

    useEffect(() => {
        fetchSettings();
    }, []);

    const fetchSettings = async () => {
        try {
            setLoading(true);
            const { data } = await apiClient.get('/admin/payments/sslcommerz');
            if (data && typeof data === 'object') {
                setSettings({ ...DEFAULT_SSLCOMMERZ, ...data });
            }
        } catch (err: any) {
            console.error('Failed to load SSLCommerz settings', err);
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
            const { data } = await apiClient.put('/admin/payments/sslcommerz', settings);
            if (data.settings) {
                setSettings(prev => ({ ...prev, ...data.settings }));
            }
            setSuccessMessage('SSLCommerz settings saved successfully!');
            setTimeout(() => setSuccessMessage(null), 5000);
        } catch (err: any) {
            setErrorMessage(err.response?.data?.message || 'Failed to save SSLCommerz settings.');
        } finally {
            setSaving(false);
        }
    };

    const handleTestConnection = async () => {
        setTesting(true);
        setTestResult(null);
        setErrorMessage(null);

        try {
            const { data } = await apiClient.post('/admin/payments/sslcommerz/test-connection', settings);
            setTestResult(data);
        } catch (err: any) {
            setTestResult({
                success: false,
                message: err.response?.data?.message || 'Connection test failed. Please verify Store ID and Store Password.',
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
    const successUrl = `${origin}/api/payment/sslcommerz/success`;
    const failUrl = `${origin}/api/payment/sslcommerz/fail`;
    const cancelUrl = `${origin}/api/payment/sslcommerz/cancel`;
    const ipnUrl = `${origin}/api/payment/sslcommerz/ipn`;

    if (loading) {
        return (
            <div className="flex items-center justify-center min-h-[400px]">
                <div className="flex flex-col items-center gap-3">
                    <RefreshCw className="w-8 h-8 text-sky-500 animate-spin" />
                    <p className="text-sm font-semibold text-slate-500">
                        Loading SSLCommerz configuration...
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
                        <div className="w-12 h-12 rounded-2xl bg-gradient-to-tr from-sky-600 to-indigo-600 flex items-center justify-center text-white shadow-md shadow-sky-500/20">
                            <CreditCard className="w-6 h-6" />
                        </div>
                        <div>
                            <div className="flex items-center gap-2 flex-wrap">
                                <h1 className="text-2xl font-black text-slate-900 dark:text-white tracking-tight">
                                    SSLCommerz Integration
                                </h1>
                                <span className={`px-2.5 py-0.5 rounded-full text-xs font-bold uppercase tracking-wider ${
                                    settings.enabled
                                        ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300'
                                        : 'bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-400'
                                }`}>
                                    {settings.enabled ? 'Active' : 'Disabled'}
                                </span>
                                <span className="px-2.5 py-0.5 rounded-full text-xs font-bold uppercase tracking-wider bg-sky-100 text-sky-800 dark:bg-sky-950/60 dark:text-sky-300">
                                    {settings.environment === 'live' ? 'Live Production' : 'Sandbox'}
                                </span>
                            </div>
                            <p className="text-xs text-slate-500 dark:text-slate-400 mt-1">
                                Configure SSLCommerz online checkout with server-to-server validation and automatic course enrollment.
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
                        {testing ? <RefreshCw className="w-4 h-4 animate-spin text-sky-500" /> : <Activity className="w-4 h-4 text-emerald-500" />}
                        <span>{testing ? 'Testing...' : 'Test Connection'}</span>
                    </button>
                    <button
                        type="button"
                        onClick={() => handleSave()}
                        disabled={saving}
                        className="inline-flex items-center gap-2 px-5 py-2.5 rounded-xl bg-sky-600 hover:bg-sky-700 text-white text-xs font-bold transition shadow-sm shadow-sky-600/30 disabled:opacity-60 cursor-pointer"
                    >
                        {saving ? <RefreshCw className="w-4 h-4 animate-spin" /> : <Save className="w-4 h-4" />}
                        <span>{saving ? 'Saving...' : 'Save Changes'}</span>
                    </button>
                </div>
            </div>

            {successMessage && (
                <div className="p-4 rounded-2xl bg-emerald-50 dark:bg-emerald-950/40 border border-emerald-200 dark:border-emerald-800 text-emerald-800 dark:text-emerald-200 text-xs font-medium flex items-center gap-2.5">
                    <CheckCircle2 className="w-5 h-5 text-emerald-600 shrink-0" />
                    <span>{successMessage}</span>
                </div>
            )}
            {errorMessage && (
                <div className="p-4 rounded-2xl bg-rose-50 dark:bg-rose-950/40 border border-rose-200 dark:border-rose-800 text-rose-800 dark:text-rose-200 text-xs font-medium flex items-center gap-2.5">
                    <AlertCircle className="w-5 h-5 text-rose-600 shrink-0" />
                    <span>{errorMessage}</span>
                </div>
            )}

            {testResult && (
                <div className={`p-4 rounded-2xl border text-xs flex items-start gap-3 ${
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
                            {testResult.success ? 'SSLCommerz Connection Successful!' : 'Connection Failed!'}
                        </div>
                        <p>{testResult.message}</p>
                        {testResult.store_id && (
                            <div className="inline-block px-2.5 py-0.5 rounded-md bg-emerald-100 dark:bg-emerald-900/60 font-mono text-[11px] font-bold text-emerald-900 dark:text-emerald-200 mt-1">
                                Store ID: {testResult.store_id}
                            </div>
                        )}
                    </div>
                </div>
            )}

            {/* Section 1: Activation & Display Settings */}
            <div className="bg-white dark:bg-slate-900 rounded-3xl p-6 sm:p-7 border border-slate-200 dark:border-slate-800 shadow-xs space-y-6">
                <div className="flex items-center gap-2.5 text-slate-900 dark:text-white font-bold text-base pb-3 border-b border-slate-100 dark:border-slate-800">
                    <Zap className="w-5 h-5 text-sky-500" />
                    <span>Gateway Status & Display</span>
                </div>

                <div className="p-4 rounded-2xl bg-slate-50 dark:bg-slate-800/60 border border-slate-200/80 dark:border-slate-700/80 flex items-center justify-between gap-4">
                    <div>
                        <span className="block text-sm font-bold text-slate-800 dark:text-slate-100">
                            Enable SSLCommerz Checkout
                        </span>
                        <span className="text-xs text-slate-500 dark:text-slate-400">
                            Allow students to pay with Cards, bKash, Nagad, Rocket & Net Banking via SSLCommerz
                        </span>
                    </div>
                    <label className="relative inline-flex items-center cursor-pointer shrink-0">
                        <input
                            type="checkbox"
                            checked={settings.enabled}
                            onChange={(e) => setSettings({ ...settings, enabled: e.target.checked })}
                            className="sr-only peer"
                        />
                        <div className="w-11 h-6 bg-slate-300 peer-focus:outline-hidden rounded-full peer dark:bg-slate-700 peer-checked:after:translate-x-full peer-checked:after:border-white after:content-[''] after:absolute after:top-[2px] after:left-[2px] after:bg-white after:border-slate-300 after:border after:rounded-full after:h-5 after:w-5 after:transition-all dark:border-slate-600 peer-checked:bg-emerald-500"></div>
                    </label>
                </div>

                <div className="grid grid-cols-1 md:grid-cols-3 gap-5 pt-1">
                    <div>
                        <label className="block text-xs font-bold text-slate-700 dark:text-slate-300 mb-1.5">
                            Environment Mode
                        </label>
                        <select
                            value={settings.environment}
                            onChange={(e) => setSettings({ ...settings, environment: e.target.value as 'live' | 'sandbox' })}
                            className="w-full px-4 py-2.5 bg-slate-50 dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-xl text-xs font-bold text-slate-800 dark:text-white focus:ring-2 focus:ring-sky-500 focus:outline-hidden"
                        >
                            <option value="live">Live Production</option>
                            <option value="sandbox">Sandbox Testing</option>
                        </select>
                    </div>
                    <div>
                        <label className="block text-xs font-bold text-slate-700 dark:text-slate-300 mb-1.5">
                            Display Name on Checkout
                        </label>
                        <input
                            type="text"
                            value={settings.display_name || ''}
                            onChange={(e) => setSettings({ ...settings, display_name: e.target.value })}
                            placeholder="Pay Online"
                            className="w-full px-4 py-2.5 bg-slate-50 dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-xl text-xs font-medium text-slate-800 dark:text-white focus:ring-2 focus:ring-sky-500 focus:outline-hidden"
                        />
                    </div>
                    <div>
                        <label className="block text-xs font-bold text-slate-700 dark:text-slate-300 mb-1.5">
                            Customer Description
                        </label>
                        <input
                            type="text"
                            value={settings.description || ''}
                            onChange={(e) => setSettings({ ...settings, description: e.target.value })}
                            placeholder="Credit/Debit Card, bKash, Nagad, Rocket or Net Banking"
                            className="w-full px-4 py-2.5 bg-slate-50 dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-xl text-xs font-medium text-slate-800 dark:text-white focus:ring-2 focus:ring-sky-500 focus:outline-hidden"
                        />
                    </div>
                </div>
            </div>

            {/* Section 2: Credentials */}
            <div className="grid grid-cols-1 md:grid-cols-2 gap-6">
                {/* Live Credentials */}
                <div className={`bg-white dark:bg-slate-900 rounded-3xl p-6 border shadow-xs space-y-5 ${
                    settings.environment === 'live'
                        ? 'border-sky-300 dark:border-sky-800 ring-2 ring-sky-500/20'
                        : 'border-slate-200 dark:border-slate-800'
                }`}>
                    <div className="flex items-center justify-between pb-3 border-b border-slate-100 dark:border-slate-800">
                        <div className="flex items-center gap-2.5">
                            <div className="w-8 h-8 rounded-xl bg-sky-100 dark:bg-sky-950/60 text-sky-600 dark:text-sky-400 flex items-center justify-center">
                                <ShieldCheck className="w-4 h-4" />
                            </div>
                            <div>
                                <span className="font-bold text-slate-900 dark:text-white text-sm block">
                                    Live Production API
                                </span>
                                <span className="text-[11px] text-slate-500">
                                    securepay.sslcommerz.com
                                </span>
                            </div>
                        </div>
                        <a
                            href="https://merchant.sslcommerz.com"
                            target="_blank"
                            rel="noreferrer"
                            className="inline-flex items-center gap-1 text-xs text-sky-600 dark:text-sky-400 hover:underline font-semibold"
                        >
                            <span>Merchant Panel</span>
                            <ExternalLink className="w-3.5 h-3.5" />
                        </a>
                    </div>

                    <div className="space-y-4">
                        <div>
                            <label className="block text-xs font-bold text-slate-700 dark:text-slate-300 mb-1.5">
                                Live Store ID
                            </label>
                            <input
                                type="text"
                                value={settings.live_store_id || ''}
                                onChange={(e) => setSettings({ ...settings, live_store_id: e.target.value })}
                                placeholder="yourstore0live"
                                className="w-full px-4 py-2.5 bg-slate-50 dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-xl text-xs font-mono text-slate-800 dark:text-white focus:ring-2 focus:ring-sky-500 focus:outline-hidden"
                            />
                        </div>

                        <div>
                            <label className="block text-xs font-bold text-slate-700 dark:text-slate-300 mb-1.5">
                                Live Store Password
                            </label>
                            <div className="relative">
                                <input
                                    type={showLivePassword ? 'text' : 'password'}
                                    value={settings.live_store_password || ''}
                                    onChange={(e) => setSettings({ ...settings, live_store_password: e.target.value })}
                                    placeholder="••••••••••••"
                                    className="w-full pl-4 pr-10 py-2.5 bg-slate-50 dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-xl text-xs font-mono text-slate-800 dark:text-white focus:ring-2 focus:ring-sky-500 focus:outline-hidden"
                                />
                                <button
                                    type="button"
                                    onClick={() => setShowLivePassword(!showLivePassword)}
                                    className="absolute right-3 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-600 dark:hover:text-slate-200 cursor-pointer"
                                >
                                    {showLivePassword ? <EyeOff className="w-4 h-4" /> : <Eye className="w-4 h-4" />}
                                </button>
                            </div>
                        </div>
                    </div>
                </div>

                {/* Sandbox Credentials */}
                <div className={`bg-white dark:bg-slate-900 rounded-3xl p-6 border shadow-xs space-y-5 ${
                    settings.environment === 'sandbox'
                        ? 'border-amber-300 dark:border-amber-800 ring-2 ring-amber-500/20'
                        : 'border-slate-200 dark:border-slate-800'
                }`}>
                    <div className="flex items-center justify-between pb-3 border-b border-slate-100 dark:border-slate-800">
                        <div>
                            <span className="font-bold text-slate-900 dark:text-white text-sm block">
                                Sandbox API
                            </span>
                            <span className="text-[11px] text-slate-500">
                                sandbox.sslcommerz.com
                            </span>
                        </div>
                        <a
                            href="https://developer.sslcommerz.com"
                            target="_blank"
                            rel="noreferrer"
                            className="inline-flex items-center gap-1 text-xs text-slate-600 dark:text-slate-400 hover:underline font-semibold"
                        >
                            <span>Developer Portal</span>
                            <ExternalLink className="w-3.5 h-3.5" />
                        </a>
                    </div>

                    <div className="space-y-4">
                        <div>
                            <label className="block text-xs font-bold text-slate-700 dark:text-slate-300 mb-1.5">
                                Sandbox Store ID
                            </label>
                            <input
                                type="text"
                                value={settings.sandbox_store_id || ''}
                                onChange={(e) => setSettings({ ...settings, sandbox_store_id: e.target.value })}
                                placeholder="yourstore_sandbox"
                                className="w-full px-4 py-2.5 bg-slate-50 dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-xl text-xs font-mono text-slate-800 dark:text-white focus:ring-2 focus:ring-sky-500 focus:outline-hidden"
                            />
                        </div>

                        <div>
                            <label className="block text-xs font-bold text-slate-700 dark:text-slate-300 mb-1.5">
                                Sandbox Store Password
                            </label>
                            <div className="relative">
                                <input
                                    type={showSandboxPassword ? 'text' : 'password'}
                                    value={settings.sandbox_store_password || ''}
                                    onChange={(e) => setSettings({ ...settings, sandbox_store_password: e.target.value })}
                                    placeholder="••••••••••••"
                                    className="w-full pl-4 pr-10 py-2.5 bg-slate-50 dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-xl text-xs font-mono text-slate-800 dark:text-white focus:ring-2 focus:ring-sky-500 focus:outline-hidden"
                                />
                                <button
                                    type="button"
                                    onClick={() => setShowSandboxPassword(!showSandboxPassword)}
                                    className="absolute right-3 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-600 dark:hover:text-slate-200 cursor-pointer"
                                >
                                    {showSandboxPassword ? <EyeOff className="w-4 h-4" /> : <Eye className="w-4 h-4" />}
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            {/* Section 3: IPN & Redirect URLs */}
            <div className="bg-white dark:bg-slate-900 rounded-3xl p-6 sm:p-7 border border-slate-200 dark:border-slate-800 shadow-xs space-y-4">
                <div className="flex items-center gap-2.5 text-slate-900 dark:text-white font-bold text-base pb-3 border-b border-slate-100 dark:border-slate-800">
                    <Info className="w-5 h-5 text-indigo-500" />
                    <span>System Callback & IPN URLs</span>
                </div>

                <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                    {[
                        { key: 'ipn', label: 'IPN Listener URL', value: ipnUrl },
                        { key: 'success', label: 'Success Callback URL', value: successUrl },
                        { key: 'fail', label: 'Fail Callback URL', value: failUrl },
                        { key: 'cancel', label: 'Cancel Callback URL', value: cancelUrl },
                    ].map((item) => (
                        <div key={item.key} className="p-4 rounded-2xl bg-slate-50 dark:bg-slate-800/60 border border-slate-200/80 dark:border-slate-700/80 space-y-1.5">
                            <div className="flex items-center justify-between">
                                <span className="text-xs font-bold text-slate-700 dark:text-slate-300">
                                    {item.label}
                                </span>
                                <button
                                    type="button"
                                    onClick={() => handleCopy(item.value, item.key)}
                                    className="inline-flex items-center gap-1 text-[11px] font-bold text-sky-600 dark:text-sky-400 hover:underline cursor-pointer"
                                >
                                    {copiedKey === item.key ? <Check className="w-3 h-3 text-emerald-500" /> : <Copy className="w-3 h-3" />}
                                    <span>{copiedKey === item.key ? 'Copied' : 'Copy'}</span>
                                </button>
                            </div>
                            <p className="font-mono text-xs text-slate-800 dark:text-slate-200 break-all bg-white dark:bg-slate-900 px-3 py-2 rounded-xl border border-slate-200 dark:border-slate-800">
                                {item.value}
                            </p>
                        </div>
                    ))}
                </div>
            </div>
        </div>
    );
};
