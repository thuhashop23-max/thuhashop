import React, { useState, useEffect, useCallback } from 'react';
import { useSearchParams } from 'react-router-dom';
import { apiClient } from '../../api/client';
import {
    HardDrive,
    Database,
    FolderArchive,
    Download,
    Trash2,
    Cloud,
    CloudUpload,
    CloudOff,
    Clock,
    Calendar,
    CheckCircle2,
    AlertCircle,
    Loader2,
    RefreshCw,
    ShieldCheck,
    Play,
    Save,
    ExternalLink,
    Copy,
    Check,
    ChevronDown,
    ChevronUp,
    KeyRound,
    Settings2,
    Sparkles,
    Server,
} from 'lucide-react';

interface BackupItem {
    id: number;
    filename: string;
    scope: 'full' | 'database' | 'files';
    trigger_type: 'manual' | 'scheduled';
    schedule_label?: string | null;
    include_vendor: boolean;
    note?: string | null;
    size_bytes: number;
    formatted_size: string;
    files_count: number;
    tables_count: number;
    status: 'running' | 'completed' | 'failed';
    error_message?: string | null;
    local_exists: boolean;
    google_drive_uploaded: boolean;
    google_drive_file_id?: string | null;
    google_drive_file_url?: string | null;
    google_drive_error?: string | null;
    google_drive_uploaded_at?: string | null;
    created_at: string;
    completed_at?: string | null;
    creator?: { id: number; name: string; email: string } | null;
}

interface BackupSettingsData {
    google_client_id: string;
    has_google_client_secret: boolean;
    google_client_secret_masked?: string | null;
    has_google_credentials: boolean;
    google_connected: boolean;
    google_account_email?: string | null;
    google_account_name?: string | null;
    google_account_avatar?: string | null;
    google_drive_folder_id?: string | null;
    google_drive_folder_name: string;
    schedule_enabled: boolean;
    schedule_frequency: 'daily' | 'weekly' | 'monthly' | 'custom_days';
    schedule_interval_days: number;
    schedule_time: string;
    schedule_scope: 'full' | 'database' | 'files';
    schedule_include_vendor: boolean;
    schedule_upload_to_drive: boolean;
    keep_local_after_drive_upload: boolean;
    local_retention_count: number;
    drive_retention_count: number;
    last_scheduled_run_at?: string | null;
    last_scheduled_status?: string | null;
    last_scheduled_error?: string | null;
    next_scheduled_run_at?: string | null;
    cron_secret?: string | null;
}

interface SystemInfo {
    php_version: string;
    zip_archive_available: boolean;
    database_driver: string;
    app_url: string;
    timezone: string;
    disk_free_formatted: string;
    google_redirect_uri: string;
    cron_command: string;
    cron_webhook_url: string;
}

const GoogleLogoIcon: React.FC<{ className?: string }> = ({ className = 'w-5 h-5' }) => (
    <svg className={className} viewBox="0 0 24 24" aria-hidden="true">
        <path
            fill="#4285F4"
            d="M23.745 12.27c0-.79-.07-1.54-.19-2.27h-11.3v4.51h6.47c-.29 1.48-1.14 2.73-2.4 3.58v3h3.86c2.26-2.09 3.56-5.17 3.56-8.82z"
        />
        <path
            fill="#34A853"
            d="M12.255 24c3.24 0 5.95-1.08 7.93-2.91l-3.86-3c-1.08.72-2.45 1.16-4.07 1.16-3.13 0-5.78-2.11-6.73-4.96h-3.98v3.09C3.515 21.3 7.565 24 12.255 24z"
        />
        <path
            fill="#FBBC05"
            d="M5.525 14.29c-.25-.72-.38-1.49-.38-2.29s.14-1.57.38-2.29V6.62h-3.98a11.86 11.86 0 000 10.76l3.98-3.09z"
        />
        <path
            fill="#EA4335"
            d="M12.255 4.75c1.77 0 3.35.61 4.6 1.8l3.42-3.42C18.205 1.19 15.495 0 12.255 0c-4.69 0-8.74 2.7-10.71 6.62l3.98 3.09c.95-2.85 3.6-4.96 6.73-4.96z"
        />
    </svg>
);

export const AdminBackupPage: React.FC = () => {
    const [searchParams, setSearchParams] = useSearchParams();

    const [loading, setLoading] = useState(true);
    const [backups, setBackups] = useState<BackupItem[]>([]);
    const [settings, setSettings] = useState<BackupSettingsData | null>(null);
    const [summary, setSummary] = useState({
        total_backups: 0,
        completed_backups: 0,
        drive_backups: 0,
        local_storage_formatted: '0 B',
    });
    const [systemInfo, setSystemInfo] = useState<SystemInfo | null>(null);

    // Alerts
    const [alertSuccess, setAlertSuccess] = useState<string | null>(null);
    const [alertError, setAlertError] = useState<string | null>(null);

    // Manual Backup form state
    const [backupScope, setBackupScope] = useState<'full' | 'database' | 'files'>('full');
    const [includeVendor, setIncludeVendor] = useState(true);
    const [uploadToDriveNow, setUploadToDriveNow] = useState(false);
    const [backupNote, setBackupNote] = useState('');
    const [creatingBackup, setCreatingBackup] = useState(false);

    // Row actions
    const [downloadingId, setDownloadingId] = useState<number | null>(null);
    const [uploadingDriveId, setUploadingDriveId] = useState<number | null>(null);
    const [deletingId, setDeletingId] = useState<number | null>(null);

    // Google OAuth & Schedule Settings form state
    const [showOAuthConfig, setShowOAuthConfig] = useState(false);
    const [showCronInfo, setShowCronInfo] = useState(false);
    const [googleClientId, setGoogleClientId] = useState('');
    const [googleClientSecret, setGoogleClientSecret] = useState('');
    const [driveFolderName, setDriveFolderName] = useState('MonologueEdu Backups');

    const [scheduleEnabled, setScheduleEnabled] = useState(false);
    const [scheduleFrequency, setScheduleFrequency] = useState<'daily' | 'weekly' | 'monthly' | 'custom_days'>('daily');
    const [scheduleIntervalDays, setScheduleIntervalDays] = useState(1);
    const [scheduleTime, setScheduleTime] = useState('02:00');
    const [scheduleScope, setScheduleScope] = useState<'full' | 'database' | 'files'>('full');
    const [scheduleIncludeVendor, setScheduleIncludeVendor] = useState(true);
    const [scheduleUploadToDrive, setScheduleUploadToDrive] = useState(true);
    const [keepLocalAfterDrive, setKeepLocalAfterDrive] = useState(true);
    const [localRetention, setLocalRetention] = useState(5);
    const [driveRetention, setDriveRetention] = useState(10);

    const [savingSettings, setSavingSettings] = useState(false);
    const [connectingGoogle, setConnectingGoogle] = useState(false);
    const [testingGoogle, setTestingGoogle] = useState(false);
    const [disconnectingGoogle, setDisconnectingGoogle] = useState(false);
    const [runningScheduledNow, setRunningScheduledNow] = useState(false);
    const [copiedKey, setCopiedKey] = useState<string | null>(null);

    const hydrateSettingsForm = useCallback((s: BackupSettingsData) => {
        setSettings(s);
        setGoogleClientId(s.google_client_id || '');
        setDriveFolderName(s.google_drive_folder_name || 'MonologueEdu Backups');
        setScheduleEnabled(Boolean(s.schedule_enabled));
        setScheduleFrequency(s.schedule_frequency || 'daily');
        setScheduleIntervalDays(Number(s.schedule_interval_days) || 1);
        setScheduleTime(s.schedule_time || '02:00');
        setScheduleScope(s.schedule_scope || 'full');
        setScheduleIncludeVendor(Boolean(s.schedule_include_vendor));
        setScheduleUploadToDrive(Boolean(s.schedule_upload_to_drive));
        setKeepLocalAfterDrive(Boolean(s.keep_local_after_drive_upload));
        setLocalRetention(Number(s.local_retention_count) || 5);
        setDriveRetention(Number(s.drive_retention_count) || 10);
        if (s.google_connected) {
            setUploadToDriveNow(true);
        }
        if (!s.has_google_credentials && !s.google_connected) {
            setShowOAuthConfig(true);
        }
    }, []);

    const fetchBackupDashboard = useCallback(async () => {
        try {
            setLoading(true);
            const { data } = await apiClient.get('/admin/backups');
            setBackups(data.backups || []);
            setSummary(data.summary || {
                total_backups: 0,
                completed_backups: 0,
                drive_backups: 0,
                local_storage_formatted: '0 B',
            });
            setSystemInfo(data.system_info || null);
            if (data.settings) {
                hydrateSettingsForm(data.settings);
            }
        } catch (err: any) {
            setAlertError(err.response?.data?.message || 'ব্যাকআপ তথ্য লোড করতে সমস্যা হয়েছে।');
        } finally {
            setLoading(false);
        }
    }, [hydrateSettingsForm]);

    useEffect(() => {
        fetchBackupDashboard();
    }, [fetchBackupDashboard]);

    // Detect OAuth callback query parameters (?gdrive=connected or ?gdrive_error=...)
    useEffect(() => {
        const gdriveStatus = searchParams.get('gdrive');
        const gdriveError = searchParams.get('gdrive_error');

        if (gdriveStatus === 'connected') {
            setAlertSuccess('Google Drive সফলভাবে কানেক্ট হয়েছে! এখন স্বয়ংক্রিয়ভাবে শিডিউল ব্যাকআপ আপনার Google Drive-এ আপলোড হবে।');
            setAlertError(null);
            setSearchParams({}, { replace: true });
            fetchBackupDashboard();
        } else if (gdriveError) {
            setAlertError(`Google Drive কানেক্ট ব্যর্থ হয়েছে: ${gdriveError}`);
            setAlertSuccess(null);
            setSearchParams({}, { replace: true });
        }
    }, [searchParams, setSearchParams, fetchBackupDashboard]);

    const copyText = (text: string, key: string) => {
        navigator.clipboard.writeText(text).then(() => {
            setCopiedKey(key);
            setTimeout(() => setCopiedKey(null), 2000);
        });
    };

    const handleCreateManualBackup = async () => {
        setCreatingBackup(true);
        setAlertSuccess(null);
        setAlertError(null);
        try {
            const { data } = await apiClient.post('/admin/backups', {
                scope: backupScope,
                include_vendor: includeVendor,
                upload_to_drive: Boolean(uploadToDriveNow && settings?.google_connected),
                note: backupNote.trim() || null,
            }, {
                timeout: 600000, // Allow up to 10 minutes for large full backups
            });

            setBackupNote('');
            if (data.warning) {
                setAlertError(data.warning);
            } else {
                setAlertSuccess(data.message || 'ব্যাকআপ সফলভাবে তৈরি হয়েছে!');
            }
            await fetchBackupDashboard();
        } catch (err: any) {
            setAlertError(err.response?.data?.message || 'ব্যাকআপ তৈরি করতে সমস্যা হয়েছে। আবার চেষ্টা করুন।');
            await fetchBackupDashboard();
        } finally {
            setCreatingBackup(false);
        }
    };

    const handleDownloadBackup = async (backup: BackupItem) => {
        setDownloadingId(backup.id);
        setAlertError(null);
        try {
            const { data } = await apiClient.post(`/admin/backups/${backup.id}/download-link`);
            if (data.download_url) {
                const link = document.createElement('a');
                link.href = data.download_url;
                link.setAttribute('download', data.filename || backup.filename);
                document.body.appendChild(link);
                link.click();
                document.body.removeChild(link);
            }
        } catch (err: any) {
            setAlertError(err.response?.data?.message || 'ফাইল ডাউনলোড লিংক তৈরি করা যায়নি।');
        } finally {
            setDownloadingId(null);
        }
    };

    const handleUploadToDrive = async (backup: BackupItem) => {
        setUploadingDriveId(backup.id);
        setAlertSuccess(null);
        setAlertError(null);
        try {
            const { data } = await apiClient.post(`/admin/backups/${backup.id}/upload-drive`, {}, {
                timeout: 600000,
            });
            setAlertSuccess(data.message || 'Google Drive-এ সফলভাবে আপলোড হয়েছে!');
            await fetchBackupDashboard();
        } catch (err: any) {
            setAlertError(err.response?.data?.message || 'Google Drive আপলোড ব্যর্থ হয়েছে।');
        } finally {
            setUploadingDriveId(null);
        }
    };

    const handleDeleteBackup = async (backup: BackupItem) => {
        let deleteFromDrive = false;
        if (backup.google_drive_uploaded) {
            const confirmMsg = 'আপনি কি এই ব্যাকআপটি মুছে ফেলতে চান? (OK দিলে সার্ভার থেকে মুছে যাবে)';
            if (!window.confirm(confirmMsg)) return;
            deleteFromDrive = window.confirm('Google Drive থেকেও কি এই ব্যাকআপ ফাইলটি ডিলিট করতে চান? (Cancel দিলে Google Drive কপিটি থেকে যাবে)');
        } else {
            if (!window.confirm(`"${backup.filename}" ব্যাকআপটি স্থায়ীভাবে মুছে ফেলতে চান?`)) return;
        }

        setDeletingId(backup.id);
        setAlertSuccess(null);
        setAlertError(null);
        try {
            const { data } = await apiClient.delete(`/admin/backups/${backup.id}?delete_from_drive=${deleteFromDrive ? 1 : 0}`);
            setAlertSuccess(data.message || 'ব্যাকআপ মুছে ফেলা হয়েছে।');
            setBackups(prev => prev.filter(b => b.id !== backup.id));
            await fetchBackupDashboard();
        } catch (err: any) {
            setAlertError(err.response?.data?.message || 'ব্যাকআপ মুছতে সমস্যা হয়েছে।');
        } finally {
            setDeletingId(null);
        }
    };

    const handleSaveSettings = async (e?: React.FormEvent) => {
        if (e) e.preventDefault();
        setSavingSettings(true);
        setAlertSuccess(null);
        setAlertError(null);

        try {
            const payload: Record<string, any> = {
                google_client_id: googleClientId.trim(),
                google_drive_folder_name: driveFolderName.trim() || 'MonologueEdu Backups',
                schedule_enabled: scheduleEnabled,
                schedule_frequency: scheduleFrequency,
                schedule_interval_days: scheduleFrequency === 'custom_days'
                    ? Math.max(1, Math.min(365, Number(scheduleIntervalDays) || 1))
                    : (scheduleFrequency === 'weekly' ? 7 : scheduleFrequency === 'monthly' ? 30 : 1),
                schedule_time: scheduleTime || '02:00',
                schedule_scope: scheduleScope,
                schedule_include_vendor: scheduleIncludeVendor,
                schedule_upload_to_drive: scheduleUploadToDrive,
                keep_local_after_drive_upload: keepLocalAfterDrive,
                local_retention_count: Math.max(1, Math.min(30, Number(localRetention) || 5)),
                drive_retention_count: Math.max(1, Math.min(50, Number(driveRetention) || 10)),
            };

            if (googleClientSecret.trim()) {
                payload.google_client_secret = googleClientSecret.trim();
            }

            const { data } = await apiClient.put('/admin/backups/settings', payload);
            setGoogleClientSecret('');
            if (data.settings) {
                hydrateSettingsForm(data.settings);
            }
            setAlertSuccess(data.message || 'ব্যাকআপ ও শিডিউল সেটিংস সংরক্ষণ করা হয়েছে!');
        } catch (err: any) {
            setAlertError(err.response?.data?.message || 'সেটিংস সংরক্ষণ করতে সমস্যা হয়েছে।');
        } finally {
            setSavingSettings(false);
        }
    };

    const handleContinueWithGoogle = async () => {
        setConnectingGoogle(true);
        setAlertError(null);
        setAlertSuccess(null);

        try {
            // If admin typed credentials in the form but hasn't saved yet, save them first!
            if ((googleClientId.trim() && googleClientId.trim() !== settings?.google_client_id) || googleClientSecret.trim()) {
                const credPayload: Record<string, any> = {
                    google_client_id: googleClientId.trim(),
                    google_drive_folder_name: driveFolderName.trim() || 'MonologueEdu Backups',
                };
                if (googleClientSecret.trim()) {
                    credPayload.google_client_secret = googleClientSecret.trim();
                }
                const savedRes = await apiClient.put('/admin/backups/settings', credPayload);
                setGoogleClientSecret('');
                if (savedRes.data.settings) {
                    hydrateSettingsForm(savedRes.data.settings);
                }
            }

            const { data } = await apiClient.get('/admin/backups/google-drive/auth-url');
            if (data.auth_url) {
                window.location.href = data.auth_url;
                return;
            }
            setAlertError('Google authentication URL তৈরি করা যায়নি।');
        } catch (err: any) {
            setShowOAuthConfig(true);
            setAlertError(err.response?.data?.message || 'Google OAuth Client ID ও Client Secret সেট করে তারপর আবার চেষ্টা করুন।');
        } finally {
            setConnectingGoogle(false);
        }
    };

    const handleTestGoogleDrive = async () => {
        setTestingGoogle(true);
        setAlertError(null);
        setAlertSuccess(null);
        try {
            const { data } = await apiClient.post('/admin/backups/google-drive/test');
            const info = data.info;
            setAlertSuccess(`Google Drive সংযোগ সক্রিয়! অ্যাকাউন্ট: ${info?.account_email || settings?.google_account_email} • ফোল্ডার: ${info?.folder_name}`);
        } catch (err: any) {
            setAlertError(err.response?.data?.message || 'Google Drive সংযোগ পরীক্ষা ব্যর্থ হয়েছে।');
        } finally {
            setTestingGoogle(false);
        }
    };

    const handleDisconnectGoogle = async () => {
        if (!window.confirm('আপনি কি Google Drive সংযোগ বিচ্ছিন্ন করতে চান? অটোমেটিক Google Drive ব্যাকআপ বন্ধ হয়ে যাবে।')) return;
        setDisconnectingGoogle(true);
        setAlertError(null);
        setAlertSuccess(null);
        try {
            const { data } = await apiClient.post('/admin/backups/google-drive/disconnect');
            if (data.settings) {
                hydrateSettingsForm(data.settings);
            }
            setAlertSuccess(data.message || 'Google Drive সংযোগ বিচ্ছিন্ন হয়েছে।');
        } catch (err: any) {
            setAlertError(err.response?.data?.message || 'ডিসকানেক্ট করতে সমস্যা হয়েছে।');
        } finally {
            setDisconnectingGoogle(false);
        }
    };

    const handleRunScheduledNow = async () => {
        setRunningScheduledNow(true);
        setAlertError(null);
        setAlertSuccess(null);
        try {
            const { data } = await apiClient.post('/admin/backups/run-scheduled-now', {}, {
                timeout: 600000,
            });
            setAlertSuccess(data.message || 'শিডিউল ব্যাকআপ সফলভাবে সম্পন্ন হয়েছে!');
            await fetchBackupDashboard();
        } catch (err: any) {
            setAlertError(err.response?.data?.message || 'শিডিউল ব্যাকআপ চালাতে সমস্যা হয়েছে।');
            await fetchBackupDashboard();
        } finally {
            setRunningScheduledNow(false);
        }
    };

    const formatDateTime = (dateStr?: string | null) => {
        if (!dateStr) return '—';
        try {
            return new Date(dateStr).toLocaleString('en-GB', {
                day: '2-digit',
                month: 'short',
                year: 'numeric',
                hour: '2-digit',
                minute: '2-digit',
                hour12: true,
            });
        } catch {
            return dateStr;
        }
    };

    const getScopeBadge = (scope: string) => {
        if (scope === 'full') {
            return (
                <span className="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-indigo-100 dark:bg-indigo-950/60 text-indigo-700 dark:text-indigo-300 border border-indigo-200 dark:border-indigo-800">
                    <FolderArchive className="w-3 h-3" />
                    <span>Full Site + DB</span>
                </span>
            );
        }
        if (scope === 'database') {
            return (
                <span className="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-emerald-100 dark:bg-emerald-950/60 text-emerald-700 dark:text-emerald-300 border border-emerald-200 dark:border-emerald-800">
                    <Database className="w-3 h-3" />
                    <span>Database Only</span>
                </span>
            );
        }
        return (
            <span className="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-sky-100 dark:bg-sky-950/60 text-sky-700 dark:text-sky-300 border border-sky-200 dark:border-sky-800">
                <HardDrive className="w-3 h-3" />
                <span>Files Only</span>
            </span>
        );
    };

    if (loading && !settings) {
        return (
            <div className="p-16 flex flex-col items-center justify-center text-slate-400 gap-3">
                <Loader2 className="w-8 h-8 animate-spin text-sky-600" />
                <span className="text-sm font-semibold">ব্যাকআপ সিস্টেম লোড হচ্ছে...</span>
            </div>
        );
    }

    return (
        <div className="max-w-6xl mx-auto space-y-8 pb-16">
            {/* Page Header */}
            <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                <div>
                    <h2 className="text-2xl font-black text-slate-900 dark:text-white tracking-tight flex items-center gap-2.5">
                        <HardDrive className="w-7 h-7 text-sky-600" />
                        <span>ওয়েবসাইট ব্যাকআপ ও অটো-ব্যাকআপ (WPvivid Style)</span>
                    </h2>
                    <p className="text-xs text-slate-500 dark:text-slate-400 mt-1">
                        এক ক্লিকে সম্পূর্ণ ওয়েবসাইট + ডাটাবেজের মাইগ্রেশন-রেডি ব্যাকআপ নিন এবং Google Drive-এ ডেইলি, সাপ্তাহিক বা মাসিক অটো-ব্যাকআপ চালু করুন
                    </p>
                </div>

                <button
                    type="button"
                    onClick={fetchBackupDashboard}
                    disabled={loading}
                    className="inline-flex items-center gap-2 px-4 py-2 rounded-xl bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700 text-slate-700 dark:text-slate-200 text-xs font-bold hover:bg-slate-50 dark:hover:bg-slate-800 cursor-pointer self-start sm:self-auto"
                >
                    <RefreshCw className={`w-4 h-4 ${loading ? 'animate-spin' : ''}`} />
                    <span>Refresh</span>
                </button>
            </div>

            {/* Alerts */}
            {alertSuccess && (
                <div className="p-4 rounded-2xl bg-emerald-50 dark:bg-emerald-950/40 border border-emerald-200 dark:border-emerald-800 text-emerald-800 dark:text-emerald-200 text-sm font-semibold flex items-start gap-3">
                    <CheckCircle2 className="w-5 h-5 text-emerald-600 shrink-0 mt-0.5" />
                    <span>{alertSuccess}</span>
                </div>
            )}
            {alertError && (
                <div className="p-4 rounded-2xl bg-rose-50 dark:bg-rose-950/40 border border-rose-200 dark:border-rose-800 text-rose-800 dark:text-rose-200 text-sm font-semibold flex items-start gap-3">
                    <AlertCircle className="w-5 h-5 text-rose-600 shrink-0 mt-0.5" />
                    <span>{alertError}</span>
                </div>
            )}

            {/* Quick Status Strip */}
            <div className="grid grid-cols-2 lg:grid-cols-4 gap-4">
                <div className="bg-white dark:bg-slate-900 border border-slate-200/80 dark:border-slate-800 rounded-2xl p-4 shadow-xs">
                    <div className="text-[11px] font-bold uppercase tracking-wider text-slate-400">মোট ব্যাকআপ</div>
                    <div className="text-2xl font-black text-slate-900 dark:text-white mt-1">{summary.completed_backups}</div>
                    <div className="text-[11px] text-slate-500 mt-0.5">Drive-এ সংরক্ষিত: {summary.drive_backups} টি</div>
                </div>

                <div className="bg-white dark:bg-slate-900 border border-slate-200/80 dark:border-slate-800 rounded-2xl p-4 shadow-xs">
                    <div className="text-[11px] font-bold uppercase tracking-wider text-slate-400">সার্ভার স্টোরেজ</div>
                    <div className="text-2xl font-black text-sky-600 dark:text-sky-400 mt-1">{summary.local_storage_formatted}</div>
                    <div className="text-[11px] text-slate-500 mt-0.5">Free Disk: {systemInfo?.disk_free_formatted || 'N/A'}</div>
                </div>

                <div className="bg-white dark:bg-slate-900 border border-slate-200/80 dark:border-slate-800 rounded-2xl p-4 shadow-xs">
                    <div className="text-[11px] font-bold uppercase tracking-wider text-slate-400">Google Drive</div>
                    <div className="mt-1.5 flex items-center gap-1.5">
                        {settings?.google_connected ? (
                            <span className="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-xs font-bold bg-emerald-100 dark:bg-emerald-950/60 text-emerald-700 dark:text-emerald-300">
                                <Cloud className="w-3.5 h-3.5" />
                                <span>Connected</span>
                            </span>
                        ) : (
                            <span className="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-xs font-bold bg-slate-100 dark:bg-slate-800 text-slate-600 dark:text-slate-300">
                                <CloudOff className="w-3.5 h-3.5" />
                                <span>Not Connected</span>
                            </span>
                        )}
                    </div>
                    <div className="text-[11px] text-slate-500 mt-1 truncate">
                        {settings?.google_account_email || 'নিচে Google কানেক্ট করুন'}
                    </div>
                </div>

                <div className="bg-white dark:bg-slate-900 border border-slate-200/80 dark:border-slate-800 rounded-2xl p-4 shadow-xs">
                    <div className="text-[11px] font-bold uppercase tracking-wider text-slate-400">পরবর্তী অটো ব্যাকআপ</div>
                    <div className="text-sm font-black text-slate-900 dark:text-white mt-1.5">
                        {settings?.schedule_enabled
                            ? formatDateTime(settings.next_scheduled_run_at)
                            : 'শিডিউল বন্ধ আছে'}
                    </div>
                    <div className="text-[11px] text-slate-500 mt-0.5">
                        {settings?.schedule_enabled
                            ? `ফ্রিকোয়েন্সি: ${settings.schedule_frequency === 'daily' ? 'প্রতিদিন (Daily)' : settings.schedule_frequency === 'weekly' ? 'সাপ্তাহিক (Weekly)' : settings.schedule_frequency === 'monthly' ? 'মাসিক (Monthly)' : `প্রতি ${settings.schedule_interval_days} দিন পর পর`}`
                            : 'নিচে Schedule Backup চালু করুন'}
                    </div>
                </div>
            </div>

            {/* ============================================================== */}
            {/* SECTION 1: MANUAL BACKUP NOW (WPvivid-style)                    */}
            {/* ============================================================== */}
            <div className="bg-white dark:bg-slate-900 rounded-3xl border border-slate-200/90 dark:border-slate-800 shadow-xs overflow-hidden">
                <div className="p-6 sm:p-8 border-b border-slate-100 dark:border-slate-800 bg-gradient-to-r from-sky-50/70 via-indigo-50/50 to-white dark:from-slate-900 dark:via-slate-900 dark:to-slate-900">
                    <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                        <div className="flex items-start gap-4">
                            <div className="w-12 h-12 rounded-2xl bg-sky-600 text-white flex items-center justify-center shrink-0 shadow-md shadow-sky-600/25">
                                <FolderArchive className="w-6 h-6" />
                            </div>
                            <div>
                                <h3 className="text-lg font-black text-slate-900 dark:text-white flex items-center gap-2">
                                    <span>১. ম্যানুয়াল ফুল ব্যাকআপ (Backup Now)</span>
                                    <span className="px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-emerald-100 dark:bg-emerald-950 text-emerald-700 dark:text-emerald-300 border border-emerald-200 dark:border-emerald-800">
                                        Migration Ready
                                    </span>
                                </h3>
                                <p className="text-xs text-slate-600 dark:text-slate-400 mt-1 max-w-2xl leading-relaxed">
                                    ডাটাবেজ (SQL Dump) + সম্পূর্ণ ওয়েবসাইট ফাইল (কোডবেস, আপলোডেড মিডিয়া, কোর্স ফাইল, বিল্ড অ্যাসেট ও কনফিগারেশন) একটি একক <strong>.zip</strong> ফাইলে প্যাক হবে — যেটি ব্যবহার করে যেকোনো নতুন ডোমেইনে একই ওয়েবসাইট ডিপ্লয় করা যাবে।
                                </p>
                            </div>
                        </div>
                    </div>
                </div>

                <div className="p-6 sm:p-8 space-y-6">
                    {/* Scope Cards */}
                    <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
                        <button
                            type="button"
                            onClick={() => setBackupScope('full')}
                            className={`p-4 rounded-2xl border-2 text-left transition-all cursor-pointer ${
                                backupScope === 'full'
                                    ? 'border-sky-600 bg-sky-50/70 dark:bg-sky-950/30 shadow-xs'
                                    : 'border-slate-200 dark:border-slate-700 hover:border-slate-300'
                            }`}
                        >
                            <div className="flex items-center justify-between">
                                <span className="font-black text-sm text-slate-900 dark:text-white flex items-center gap-2">
                                    <FolderArchive className="w-4 h-4 text-sky-600" />
                                    <span>Database + Full Website</span>
                                </span>
                                <span className="px-2 py-0.5 rounded-md text-[10px] font-bold bg-emerald-100 text-emerald-700">Recommended</span>
                            </div>
                            <p className="text-xs text-slate-500 dark:text-slate-400 mt-1.5">
                                সম্পূর্ণ ডাটাবেজ + সকল কোড, ছবি, পিডিএফ, আপলোড ও কনফিগ। অন্য ডোমেইনে হুবহু ডিপ্লয় করার জন্য সেরা।
                            </p>
                        </button>

                        <button
                            type="button"
                            onClick={() => setBackupScope('database')}
                            className={`p-4 rounded-2xl border-2 text-left transition-all cursor-pointer ${
                                backupScope === 'database'
                                    ? 'border-emerald-600 bg-emerald-50/70 dark:bg-emerald-950/30 shadow-xs'
                                    : 'border-slate-200 dark:border-slate-700 hover:border-slate-300'
                            }`}
                        >
                            <div className="font-black text-sm text-slate-900 dark:text-white flex items-center gap-2">
                                <Database className="w-4 h-4 text-emerald-600" />
                                <span>Database Only (.sql)</span>
                            </div>
                            <p className="text-xs text-slate-500 dark:text-slate-400 mt-1.5">
                                শুধুমাত্র সকল টেবিল ও ডাটার সম্পূর্ণ SQL ব্যাকআপ (ইউজার, কোর্স, অর্ডার, পরীক্ষা, সেটিংস)।
                            </p>
                        </button>

                        <button
                            type="button"
                            onClick={() => setBackupScope('files')}
                            className={`p-4 rounded-2xl border-2 text-left transition-all cursor-pointer ${
                                backupScope === 'files'
                                    ? 'border-indigo-600 bg-indigo-50/70 dark:bg-indigo-950/30 shadow-xs'
                                    : 'border-slate-200 dark:border-slate-700 hover:border-slate-300'
                            }`}
                        >
                            <div className="font-black text-sm text-slate-900 dark:text-white flex items-center gap-2">
                                <HardDrive className="w-4 h-4 text-indigo-600" />
                                <span>Website Files Only</span>
                            </div>
                            <p className="text-xs text-slate-500 dark:text-slate-400 mt-1.5">
                                শুধুমাত্র ওয়েবসাইটের সোর্স কোড, বিল্ড ফাইল এবং আপলোডকৃত মিডিয়া ও স্টোরেজ ফাইল।
                            </p>
                        </button>
                    </div>

                    {/* Options & Note */}
                    <div className="grid grid-cols-1 lg:grid-cols-2 gap-4 items-center">
                        <div className="space-y-2.5">
                            {backupScope !== 'database' && (
                                <label className="flex items-start gap-2.5 text-xs text-slate-700 dark:text-slate-300 cursor-pointer">
                                    <input
                                        type="checkbox"
                                        checked={includeVendor}
                                        onChange={(e) => setIncludeVendor(e.target.checked)}
                                        className="mt-0.5 w-4 h-4 accent-sky-600 rounded"
                                    />
                                    <span>
                                        <strong>Include vendor/ folder</strong> — Composer ছাড়াই যেকোনো শেয়ার্ড হোস্টিং/নতুন ডোমেইনে সরাসরি আপলোড ও রান করার জন্য (Recommended)।
                                    </span>
                                </label>
                            )}

                            <label className={`flex items-start gap-2.5 text-xs cursor-pointer ${settings?.google_connected ? 'text-slate-700 dark:text-slate-300' : 'text-slate-400'}`}>
                                <input
                                    type="checkbox"
                                    checked={Boolean(uploadToDriveNow && settings?.google_connected)}
                                    disabled={!settings?.google_connected}
                                    onChange={(e) => setUploadToDriveNow(e.target.checked)}
                                    className="mt-0.5 w-4 h-4 accent-emerald-600 rounded"
                                />
                                <span>
                                    <strong>ব্যাকআপ তৈরি হওয়ার সাথে সাথে Google Drive-এ আপলোড করুন</strong>
                                    {!settings?.google_connected && ' (আগে নিচে Google Drive কানেক্ট করুন)'}
                                </span>
                            </label>
                        </div>

                        <div>
                            <label className="block text-xs font-bold text-slate-600 dark:text-slate-400 mb-1">
                                ব্যাকআপ নোট / লেবেল (Optional)
                            </label>
                            <input
                                type="text"
                                value={backupNote}
                                onChange={(e) => setBackupNote(e.target.value)}
                                placeholder="যেমন: Before new feature update / Domain migration backup..."
                                maxLength={240}
                                className="w-full px-4 py-2.5 rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-800/70 text-xs sm:text-sm text-slate-900 dark:text-white focus:outline-hidden focus:ring-2 focus:ring-sky-500"
                            />
                        </div>
                    </div>

                    {/* Backup Now CTA */}
                    <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4 pt-4 border-t border-slate-100 dark:border-slate-800">
                        <div className="flex items-center gap-2 text-xs text-slate-500 dark:text-slate-400">
                            <ShieldCheck className="w-4 h-4 text-emerald-500 shrink-0" />
                            <span>ব্যাকআপ ফাইলের ভেতরে <code className="font-mono font-bold">database/database.sql</code>, <code className="font-mono font-bold">website/</code>, <code className="font-mono font-bold">manifest.json</code> এবং রিস্টোর গাইড অন্তর্ভুক্ত থাকবে।</span>
                        </div>

                        <button
                            type="button"
                            onClick={handleCreateManualBackup}
                            disabled={creatingBackup}
                            className="inline-flex items-center justify-center gap-2.5 px-7 py-3.5 rounded-2xl bg-gradient-to-r from-sky-600 to-indigo-600 hover:from-sky-700 hover:to-indigo-700 text-white font-black text-sm shadow-lg shadow-sky-600/25 disabled:opacity-60 cursor-pointer transition-all shrink-0"
                        >
                            {creatingBackup ? (
                                <>
                                    <Loader2 className="w-5 h-5 animate-spin" />
                                    <span>ব্যাকআপ তৈরি হচ্ছে... (অপেক্ষা করুন)</span>
                                </>
                            ) : (
                                <>
                                    <HardDrive className="w-5 h-5" />
                                    <span>Backup Now (এখনই ব্যাকআপ নিন)</span>
                                </>
                            )}
                        </button>
                    </div>
                </div>
            </div>

            {/* ============================================================== */}
            {/* SECTION 2: BACKUPS LIST & DOWNLOADS                             */}
            {/* ============================================================== */}
            <div className="bg-white dark:bg-slate-900 rounded-3xl border border-slate-200/90 dark:border-slate-800 shadow-xs overflow-hidden">
                <div className="px-6 py-5 border-b border-slate-100 dark:border-slate-800 flex items-center justify-between">
                    <div>
                        <h3 className="text-base font-black text-slate-900 dark:text-white flex items-center gap-2">
                            <Database className="w-5 h-5 text-indigo-600" />
                            <span>সংরক্ষিত ব্যাকআপ তালিকা (Backups History)</span>
                        </h3>
                        <p className="text-xs text-slate-500 dark:text-slate-400 mt-0.5">
                            যেকোনো ব্যাকআপ .zip ফাইল ডাউনলোড করুন বা সরাসরি Google Drive-এ আপলোড করুন
                        </p>
                    </div>
                    <span className="px-3 py-1 rounded-full text-xs font-bold bg-slate-100 dark:bg-slate-800 text-slate-600 dark:text-slate-300">
                        {backups.length} টি ব্যাকআপ
                    </span>
                </div>

                {backups.length === 0 ? (
                    <div className="p-12 text-center text-slate-400">
                        <FolderArchive className="w-12 h-12 mx-auto mb-3 opacity-40" />
                        <p className="text-sm font-bold text-slate-600 dark:text-slate-300">এখনো কোনো ব্যাকআপ তৈরি করা হয়নি</p>
                        <p className="text-xs mt-1">উপরের "Backup Now" বাটনে ক্লিক করে আপনার প্রথম সম্পূর্ণ ওয়েবসাইট + ডাটাবেজ ব্যাকআপ তৈরি করুন।</p>
                    </div>
                ) : (
                    <div className="overflow-x-auto">
                        <table className="w-full text-left text-xs">
                            <thead className="bg-slate-50 dark:bg-slate-800/60 text-slate-500 dark:text-slate-400 font-bold uppercase tracking-wider border-b border-slate-100 dark:border-slate-800">
                                <tr>
                                    <th className="py-3.5 px-5">Backup File & Details</th>
                                    <th className="py-3.5 px-4">Scope & Trigger</th>
                                    <th className="py-3.5 px-4">Size & Contents</th>
                                    <th className="py-3.5 px-4">Google Drive</th>
                                    <th className="py-3.5 px-4">Date & Status</th>
                                    <th className="py-3.5 px-5 text-right">Actions</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100 dark:divide-slate-800 text-slate-700 dark:text-slate-300">
                                {backups.map((b) => (
                                    <tr key={b.id} className="hover:bg-slate-50/70 dark:hover:bg-slate-800/40 transition-colors">
                                        <td className="py-4 px-5">
                                            <div className="font-mono font-bold text-slate-900 dark:text-white break-all">
                                                {b.filename}
                                            </div>
                                            {b.note && (
                                                <div className="text-[11px] text-slate-500 dark:text-slate-400 mt-0.5">{b.note}</div>
                                            )}
                                            {b.error_message && (
                                                <div className="text-[11px] text-rose-600 mt-1">{b.error_message}</div>
                                            )}
                                        </td>

                                        <td className="py-4 px-4 space-y-1">
                                            <div>{getScopeBadge(b.scope)}</div>
                                            <div>
                                                {b.trigger_type === 'scheduled' ? (
                                                    <span className="inline-flex items-center gap-1 px-2 py-0.5 rounded-md text-[10px] font-bold bg-purple-100 dark:bg-purple-950/60 text-purple-700 dark:text-purple-300">
                                                        <Clock className="w-3 h-3" />
                                                        <span>Auto ({b.schedule_label || 'scheduled'})</span>
                                                    </span>
                                                ) : (
                                                    <span className="inline-flex items-center gap-1 px-2 py-0.5 rounded-md text-[10px] font-bold bg-slate-100 dark:bg-slate-800 text-slate-600 dark:text-slate-300">
                                                        <span>Manual</span>
                                                    </span>
                                                )}
                                            </div>
                                        </td>

                                        <td className="py-4 px-4">
                                            <div className="font-black text-slate-900 dark:text-white">{b.formatted_size}</div>
                                            <div className="text-[11px] text-slate-500 mt-0.5">
                                                {b.tables_count > 0 && <span>{b.tables_count} tables</span>}
                                                {b.tables_count > 0 && b.files_count > 0 && <span> • </span>}
                                                {b.files_count > 0 && <span>{b.files_count.toLocaleString()} files</span>}
                                            </div>
                                        </td>

                                        <td className="py-4 px-4">
                                            {b.google_drive_uploaded ? (
                                                <div className="space-y-1">
                                                    <span className="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-emerald-100 dark:bg-emerald-950/60 text-emerald-700 dark:text-emerald-300">
                                                        <Cloud className="w-3 h-3" />
                                                        <span>Uploaded</span>
                                                    </span>
                                                    {b.google_drive_file_url && (
                                                        <div>
                                                            <a
                                                                href={b.google_drive_file_url}
                                                                target="_blank"
                                                                rel="noreferrer"
                                                                className="inline-flex items-center gap-1 text-[11px] font-bold text-sky-600 hover:underline"
                                                            >
                                                                <span>Open in Drive</span>
                                                                <ExternalLink className="w-3 h-3" />
                                                            </a>
                                                        </div>
                                                    )}
                                                </div>
                                            ) : b.google_drive_error ? (
                                                <span className="text-[11px] text-rose-500 font-semibold" title={b.google_drive_error}>
                                                    Upload Failed
                                                </span>
                                            ) : (
                                                <span className="text-[11px] text-slate-400 font-semibold">Local Only</span>
                                            )}
                                        </td>

                                        <td className="py-4 px-4">
                                            <div className="font-semibold text-slate-800 dark:text-slate-200">{formatDateTime(b.created_at)}</div>
                                            <div className="mt-1">
                                                {b.status === 'completed' ? (
                                                    <span className="inline-flex items-center gap-1 text-[10px] font-bold text-emerald-600">
                                                        <CheckCircle2 className="w-3 h-3" />
                                                        <span>Completed</span>
                                                    </span>
                                                ) : b.status === 'running' ? (
                                                    <span className="inline-flex items-center gap-1 text-[10px] font-bold text-amber-600">
                                                        <Loader2 className="w-3 h-3 animate-spin" />
                                                        <span>Running</span>
                                                    </span>
                                                ) : (
                                                    <span className="inline-flex items-center gap-1 text-[10px] font-bold text-rose-600">
                                                        <AlertCircle className="w-3 h-3" />
                                                        <span>Failed</span>
                                                    </span>
                                                )}
                                            </div>
                                        </td>

                                        <td className="py-4 px-5 text-right">
                                            <div className="inline-flex items-center gap-1.5">
                                                {b.status === 'completed' && b.local_exists && (
                                                    <button
                                                        type="button"
                                                        onClick={() => handleDownloadBackup(b)}
                                                        disabled={downloadingId === b.id}
                                                        className="inline-flex items-center gap-1 px-3 py-1.5 rounded-xl bg-sky-600 hover:bg-sky-700 text-white font-bold text-xs shadow-xs cursor-pointer disabled:opacity-50"
                                                        title="Download Backup Archive"
                                                    >
                                                        {downloadingId === b.id ? (
                                                            <Loader2 className="w-3.5 h-3.5 animate-spin" />
                                                        ) : (
                                                            <Download className="w-3.5 h-3.5" />
                                                        )}
                                                        <span>Download</span>
                                                    </button>
                                                )}

                                                {b.status === 'completed' && b.local_exists && !b.google_drive_uploaded && settings?.google_connected && (
                                                    <button
                                                        type="button"
                                                        onClick={() => handleUploadToDrive(b)}
                                                        disabled={uploadingDriveId === b.id}
                                                        className="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-xl bg-emerald-50 dark:bg-emerald-950/60 hover:bg-emerald-100 text-emerald-700 dark:text-emerald-300 border border-emerald-200 dark:border-emerald-800 font-bold text-xs cursor-pointer disabled:opacity-50"
                                                        title="Upload to Google Drive"
                                                    >
                                                        {uploadingDriveId === b.id ? (
                                                            <Loader2 className="w-3.5 h-3.5 animate-spin" />
                                                        ) : (
                                                            <CloudUpload className="w-3.5 h-3.5" />
                                                        )}
                                                        <span>Drive</span>
                                                    </button>
                                                )}

                                                <button
                                                    type="button"
                                                    onClick={() => handleDeleteBackup(b)}
                                                    disabled={deletingId === b.id}
                                                    className="p-1.5 rounded-xl text-slate-400 hover:text-rose-600 hover:bg-rose-50 dark:hover:bg-rose-950/40 cursor-pointer disabled:opacity-50"
                                                    title="Delete Backup"
                                                >
                                                    {deletingId === b.id ? (
                                                        <Loader2 className="w-4 h-4 animate-spin" />
                                                    ) : (
                                                        <Trash2 className="w-4 h-4" />
                                                    )}
                                                </button>
                                            </div>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </div>

            {/* ============================================================== */}
            {/* SECTION 3: SCHEDULED AUTO-BACKUP & GOOGLE DRIVE CONNECT         */}
            {/* ============================================================== */}
            <div className="bg-white dark:bg-slate-900 rounded-3xl border border-slate-200/90 dark:border-slate-800 shadow-xs overflow-hidden">
                <div className="p-6 sm:p-8 border-b border-slate-100 dark:border-slate-800 bg-gradient-to-r from-emerald-50/70 via-sky-50/50 to-white dark:from-slate-900 dark:via-slate-900 dark:to-slate-900">
                    <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                        <div className="flex items-start gap-4">
                            <div className="w-12 h-12 rounded-2xl bg-emerald-600 text-white flex items-center justify-center shrink-0 shadow-md shadow-emerald-600/25">
                                <Calendar className="w-6 h-6" />
                            </div>
                            <div>
                                <h3 className="text-lg font-black text-slate-900 dark:text-white flex items-center gap-2 flex-wrap">
                                    <span>২. শিডিউল অটো-ব্যাকআপ ও Google Drive (Schedule Backup)</span>
                                    {scheduleEnabled ? (
                                        <span className="px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-emerald-100 text-emerald-700 border border-emerald-200">
                                            Auto-Backup সক্রিয়
                                        </span>
                                    ) : (
                                        <span className="px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-slate-100 text-slate-600 border border-slate-200">
                                            নিষ্ক্রিয়
                                        </span>
                                    )}
                                </h3>
                                <p className="text-xs text-slate-600 dark:text-slate-400 mt-1 max-w-2xl leading-relaxed">
                                    নিচে <strong>Continue with Google</strong> করে আপনার Google Drive কানেক্ট করুন এবং <strong>Daily / Weekly / Monthly / Custom Days</strong> সিলেক্ট করুন। নির্ধারিত দিন পর পর স্বয়ংক্রিয়ভাবে সম্পূর্ণ ওয়েবসাইট + ডাটাবেজ ব্যাকআপ হয়ে আপনার Google Drive-এ জমা হতে থাকবে।
                                </p>
                            </div>
                        </div>

                        <label className="relative inline-flex items-center cursor-pointer select-none shrink-0">
                            <input
                                type="checkbox"
                                checked={scheduleEnabled}
                                onChange={(e) => setScheduleEnabled(e.target.checked)}
                                className="sr-only peer"
                            />
                            <div className="w-14 h-7 bg-slate-200 dark:bg-slate-700 rounded-full peer peer-checked:after:translate-x-full peer-checked:after:border-white after:content-[''] after:absolute after:top-[2px] after:left-[4px] after:bg-white after:border-slate-300 after:border after:rounded-full after:h-6 after:w-6 after:transition-all peer-checked:bg-emerald-600" />
                            <span className="ml-3 text-xs font-black text-slate-700 dark:text-slate-200">
                                {scheduleEnabled ? 'ON' : 'OFF'}
                            </span>
                        </label>
                    </div>
                </div>

                <form onSubmit={handleSaveSettings} className="p-6 sm:p-8 space-y-8">
                    {/* STEP A: GOOGLE DRIVE CONNECTION CARD */}
                    <div className="rounded-2xl border border-slate-200 dark:border-slate-700 bg-slate-50/70 dark:bg-slate-800/40 p-5 sm:p-6 space-y-5">
                        <div className="flex flex-col md:flex-row md:items-center justify-between gap-4">
                            <div className="flex items-center gap-3.5">
                                <div className="w-11 h-11 rounded-2xl bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700 flex items-center justify-center shadow-2xs shrink-0">
                                    <GoogleLogoIcon className="w-6 h-6" />
                                </div>
                                <div>
                                    <h4 className="text-sm font-black text-slate-900 dark:text-white flex items-center gap-2">
                                        <span>Google Drive ক্লাউড স্টোরেজ কানেকশন</span>
                                        {settings?.google_connected && (
                                            <span className="px-2 py-0.5 rounded-full text-[10px] font-bold bg-emerald-100 text-emerald-700">
                                                Connected ✓
                                            </span>
                                        )}
                                    </h4>
                                    {settings?.google_connected ? (
                                        <p className="text-xs text-slate-600 dark:text-slate-300 mt-0.5">
                                            কানেক্টেড অ্যাকাউন্ট: <strong>{settings.google_account_name || 'Google Account'}</strong> ({settings.google_account_email}) • ফোল্ডার: <strong>{settings.google_drive_folder_name}</strong>
                                        </p>
                                    ) : (
                                        <p className="text-xs text-slate-500 dark:text-slate-400 mt-0.5">
                                            স্বয়ংক্রিয়ভাবে Google Drive-এ ব্যাকআপ পাঠাতে আপনার Google অ্যাকাউন্ট কানেক্ট করুন
                                        </p>
                                    )}
                                </div>
                            </div>

                            <div className="flex flex-wrap items-center gap-2.5">
                                {settings?.google_connected ? (
                                    <>
                                        <button
                                            type="button"
                                            onClick={handleTestGoogleDrive}
                                            disabled={testingGoogle}
                                            className="px-3.5 py-2 rounded-xl bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700 hover:bg-slate-100 text-slate-700 dark:text-slate-200 text-xs font-bold inline-flex items-center gap-1.5 cursor-pointer disabled:opacity-50"
                                        >
                                            {testingGoogle ? <Loader2 className="w-3.5 h-3.5 animate-spin" /> : <CheckCircle2 className="w-3.5 h-3.5 text-emerald-600" />}
                                            <span>Test Connection</span>
                                        </button>
                                        <button
                                            type="button"
                                            onClick={handleContinueWithGoogle}
                                            disabled={connectingGoogle}
                                            className="px-3.5 py-2 rounded-xl bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700 hover:bg-slate-100 text-slate-700 dark:text-slate-200 text-xs font-bold inline-flex items-center gap-1.5 cursor-pointer disabled:opacity-50"
                                        >
                                            <GoogleLogoIcon className="w-4 h-4" />
                                            <span>Reconnect Account</span>
                                        </button>
                                        <button
                                            type="button"
                                            onClick={handleDisconnectGoogle}
                                            disabled={disconnectingGoogle}
                                            className="px-3.5 py-2 rounded-xl bg-rose-50 dark:bg-rose-950/50 hover:bg-rose-100 text-rose-700 dark:text-rose-300 border border-rose-200 dark:border-rose-800 text-xs font-bold inline-flex items-center gap-1.5 cursor-pointer disabled:opacity-50"
                                        >
                                            {disconnectingGoogle ? <Loader2 className="w-3.5 h-3.5 animate-spin" /> : <CloudOff className="w-3.5 h-3.5" />}
                                            <span>Disconnect</span>
                                        </button>
                                    </>
                                ) : (
                                    <button
                                        type="button"
                                        onClick={handleContinueWithGoogle}
                                        disabled={connectingGoogle}
                                        className="inline-flex items-center gap-3 px-5 py-2.5 rounded-xl bg-white hover:bg-slate-50 text-slate-800 border-2 border-slate-200 hover:border-sky-400 font-bold text-sm shadow-sm transition-all cursor-pointer disabled:opacity-60"
                                    >
                                        {connectingGoogle ? (
                                            <Loader2 className="w-5 h-5 animate-spin text-sky-600" />
                                        ) : (
                                            <GoogleLogoIcon className="w-5 h-5" />
                                        )}
                                        <span>Continue with Google</span>
                                    </button>
                                )}
                            </div>
                        </div>

                        {/* Drive Folder Name & Collapsible Google OAuth Credentials */}
                        <div className="pt-3 border-t border-slate-200/80 dark:border-slate-700/80 space-y-4">
                            <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                                <div className="flex-1 max-w-sm">
                                    <label className="block text-[11px] font-bold text-slate-600 dark:text-slate-400 mb-1">
                                        Google Drive ব্যাকআপ ফোল্ডারের নাম
                                    </label>
                                    <input
                                        type="text"
                                        value={driveFolderName}
                                        onChange={(e) => setDriveFolderName(e.target.value)}
                                        placeholder="MonologueEdu Backups"
                                        className="w-full px-3.5 py-2 rounded-xl border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-900 text-xs font-semibold text-slate-900 dark:text-white"
                                    />
                                </div>

                                <button
                                    type="button"
                                    onClick={() => setShowOAuthConfig(prev => !prev)}
                                    className="inline-flex items-center gap-1.5 text-xs font-bold text-sky-600 dark:text-sky-400 hover:underline self-start sm:self-end cursor-pointer pb-2"
                                >
                                    <KeyRound className="w-3.5 h-3.5" />
                                    <span>Google OAuth Setup (Client ID & Secret)</span>
                                    {showOAuthConfig ? <ChevronUp className="w-4 h-4" /> : <ChevronDown className="w-4 h-4" />}
                                </button>
                            </div>

                            {showOAuthConfig && (
                                <div className="p-4 rounded-2xl bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700 space-y-4 text-xs">
                                    <div className="p-3 rounded-xl bg-sky-50/70 dark:bg-sky-950/30 border border-sky-200 dark:border-sky-800 text-slate-700 dark:text-slate-300 space-y-1.5">
                                        <div className="font-bold text-sky-900 dark:text-sky-200">
                                            Google Drive OAuth কনফিগারেশন নির্দেশিকা (১ মিনিট):
                                        </div>
                                        <ol className="list-decimal list-inside space-y-1 text-[11px]">
                                            <li>Google Cloud Console এ গিয়ে <strong>Google Drive API</strong> এনাবল করুন।</li>
                                            <li><strong>APIs &amp; Services → Credentials → Create OAuth Client ID (Web Application)</strong> তৈরি করুন।</li>
                                            <li>নিচের <strong>Authorized Redirect URI</strong> কপি করে Google OAuth Client-এ যোগ করুন, তারপর Client ID ও Client Secret নিচে বসিয়ে সেভ করে <strong>Continue with Google</strong> ক্লিক করুন।</li>
                                        </ol>
                                        {systemInfo?.google_redirect_uri && (
                                            <div className="mt-2 flex items-center gap-2 bg-white dark:bg-slate-950 px-3 py-2 rounded-lg border border-sky-200 dark:border-sky-800">
                                                <code className="font-mono text-[11px] text-sky-700 dark:text-sky-300 flex-1 break-all">
                                                    {systemInfo.google_redirect_uri}
                                                </code>
                                                <button
                                                    type="button"
                                                    onClick={() => copyText(systemInfo.google_redirect_uri, 'redirect_uri')}
                                                    className="px-2.5 py-1 rounded-md bg-sky-100 dark:bg-sky-900 text-sky-700 dark:text-sky-200 font-bold text-[11px] inline-flex items-center gap-1 cursor-pointer shrink-0"
                                                >
                                                    {copiedKey === 'redirect_uri' ? <Check className="w-3 h-3" /> : <Copy className="w-3 h-3" />}
                                                    <span>{copiedKey === 'redirect_uri' ? 'Copied' : 'Copy URI'}</span>
                                                </button>
                                            </div>
                                        )}
                                    </div>

                                    <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                                        <div>
                                            <label className="block font-bold text-slate-700 dark:text-slate-300 mb-1">
                                                Google Client ID
                                            </label>
                                            <input
                                                type="text"
                                                value={googleClientId}
                                                onChange={(e) => setGoogleClientId(e.target.value)}
                                                placeholder="1234567890-xxxx.apps.googleusercontent.com"
                                                className="w-full px-3.5 py-2.5 rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-800 font-mono text-xs text-slate-900 dark:text-white"
                                            />
                                        </div>
                                        <div>
                                            <label className="block font-bold text-slate-700 dark:text-slate-300 mb-1">
                                                Google Client Secret{' '}
                                                {settings?.has_google_client_secret && (
                                                    <span className="text-emerald-600 font-semibold">(Saved: {settings.google_client_secret_masked})</span>
                                                )}
                                            </label>
                                            <input
                                                type="password"
                                                value={googleClientSecret}
                                                onChange={(e) => setGoogleClientSecret(e.target.value)}
                                                placeholder={settings?.has_google_client_secret ? 'পরিবর্তন করতে চাইলে নতুন Secret দিন' : 'GOCSPX-xxxxxxxxxxxx'}
                                                className="w-full px-3.5 py-2.5 rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-800 font-mono text-xs text-slate-900 dark:text-white"
                                            />
                                        </div>
                                    </div>
                                </div>
                            )}
                        </div>
                    </div>

                    {/* STEP B: SCHEDULE FREQUENCY SELECTION */}
                    <div className="space-y-4">
                        <label className="block text-sm font-black text-slate-900 dark:text-white flex items-center gap-2">
                            <Clock className="w-4 h-4 text-emerald-600" />
                            <span>কতদিন পর পর অটো-ব্যাকআপ হবে? (Select Backup Frequency)</span>
                        </label>

                        <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
                            {[
                                {
                                    key: 'daily' as const,
                                    title: 'Daily Backup',
                                    bn: 'প্রতিদিন (১ দিন পর পর)',
                                    desc: 'প্রতিদিন স্বয়ংক্রিয়ভাবে ফুল ব্যাকআপ হয়ে Google Drive-এ যাবে।',
                                },
                                {
                                    key: 'weekly' as const,
                                    title: 'Weekly Backup',
                                    bn: 'সাপ্তাহিক (৭ দিন পর পর)',
                                    desc: 'প্রতি সপ্তাহে একবার অটো ব্যাকআপ Google Drive-এ সংরক্ষিত হবে।',
                                },
                                {
                                    key: 'monthly' as const,
                                    title: 'Monthly Backup',
                                    bn: 'মাসিক (প্রতি মাসে ১ বার)',
                                    desc: 'প্রতি মাসে নির্ধারিত তারিখে সম্পূর্ণ ব্যাকআপ Google Drive-এ যাবে।',
                                },
                                {
                                    key: 'custom_days' as const,
                                    title: 'Custom Days',
                                    bn: 'নিজের মতো দিন সিলেক্ট',
                                    desc: 'প্রতি ২ দিন, ৩ দিন বা যেকোনো নির্দিষ্ট দিন পর পর অটো ব্যাকআপ।',
                                },
                            ].map((opt) => (
                                <button
                                    key={opt.key}
                                    type="button"
                                    onClick={() => {
                                        setScheduleFrequency(opt.key);
                                        if (opt.key === 'daily') setScheduleIntervalDays(1);
                                        if (opt.key === 'weekly') setScheduleIntervalDays(7);
                                        if (opt.key === 'monthly') setScheduleIntervalDays(30);
                                    }}
                                    className={`p-4 rounded-2xl border-2 text-left transition-all cursor-pointer ${
                                        scheduleFrequency === opt.key
                                            ? 'border-emerald-600 bg-emerald-50/70 dark:bg-emerald-950/30 shadow-xs'
                                            : 'border-slate-200 dark:border-slate-700 hover:border-slate-300'
                                    }`}
                                >
                                    <div className="font-black text-sm text-slate-900 dark:text-white">{opt.title}</div>
                                    <div className="text-xs font-bold text-emerald-700 dark:text-emerald-400 mt-0.5">{opt.bn}</div>
                                    <p className="text-[11px] text-slate-500 dark:text-slate-400 mt-1.5 leading-snug">{opt.desc}</p>
                                </button>
                            ))}
                        </div>

                        {scheduleFrequency === 'custom_days' && (
                            <div className="p-4 rounded-2xl bg-emerald-50/60 dark:bg-emerald-950/20 border border-emerald-200 dark:border-emerald-800 flex flex-col sm:flex-row sm:items-center gap-3">
                                <label className="text-xs font-bold text-emerald-900 dark:text-emerald-200">
                                    কত দিন পর পর ব্যাকআপ নিতে চান? (প্রতি N দিন):
                                </label>
                                <div className="flex items-center gap-2">
                                    <input
                                        type="number"
                                        min={1}
                                        max={365}
                                        value={scheduleIntervalDays}
                                        onChange={(e) => setScheduleIntervalDays(Math.max(1, Math.min(365, Number(e.target.value) || 1)))}
                                        className="w-24 px-3 py-2 rounded-xl border border-emerald-300 dark:border-emerald-700 bg-white dark:bg-slate-900 text-sm font-black text-center text-slate-900 dark:text-white"
                                    />
                                    <span className="text-xs font-bold text-emerald-800 dark:text-emerald-300">দিন পর পর অটো ব্যাকআপ</span>
                                </div>
                            </div>
                        )}
                    </div>

                    {/* STEP C: DETAILED SCHEDULE OPTIONS */}
                    <div className="grid grid-cols-1 md:grid-cols-3 gap-5 pt-4 border-t border-slate-100 dark:border-slate-800">
                        <div>
                            <label className="block text-xs font-bold text-slate-700 dark:text-slate-300 mb-1.5">
                                ব্যাকআপের সময় (Asia/Dhaka)
                            </label>
                            <input
                                type="time"
                                value={scheduleTime}
                                onChange={(e) => setScheduleTime(e.target.value)}
                                className="w-full px-3.5 py-2.5 rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-800 text-sm font-bold text-slate-900 dark:text-white"
                            />
                            <p className="text-[11px] text-slate-400 mt-1">রাত ০২:০০ টায় ট্র্যাফিক কম থাকায় ব্যাকআপ নেওয়া সবচেয়ে নিরাপদ।</p>
                        </div>

                        <div>
                            <label className="block text-xs font-bold text-slate-700 dark:text-slate-300 mb-1.5">
                                অটো ব্যাকআপের ধরন (Scope)
                            </label>
                            <select
                                value={scheduleScope}
                                onChange={(e) => setScheduleScope(e.target.value as any)}
                                className="w-full px-3.5 py-2.5 rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-800 text-sm font-semibold text-slate-900 dark:text-white"
                            >
                                <option value="full">Database + Full Website (Recommended)</option>
                                <option value="database">Database Only (.sql)</option>
                                <option value="files">Website Files Only</option>
                            </select>
                        </div>

                        <div className="grid grid-cols-2 gap-3">
                            <div>
                                <label className="block text-xs font-bold text-slate-700 dark:text-slate-300 mb-1.5">
                                    লোকাল কপি রাখবে
                                </label>
                                <input
                                    type="number"
                                    min={1}
                                    max={30}
                                    value={localRetention}
                                    onChange={(e) => setLocalRetention(Number(e.target.value) || 5)}
                                    className="w-full px-3 py-2.5 rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-800 text-sm font-bold text-slate-900 dark:text-white"
                                />
                                <p className="text-[10px] text-slate-400 mt-1">সর্বশেষ N টি ফাইল</p>
                            </div>
                            <div>
                                <label className="block text-xs font-bold text-slate-700 dark:text-slate-300 mb-1.5">
                                    Drive কপি রাখবে
                                </label>
                                <input
                                    type="number"
                                    min={1}
                                    max={50}
                                    value={driveRetention}
                                    onChange={(e) => setDriveRetention(Number(e.target.value) || 10)}
                                    className="w-full px-3 py-2.5 rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-800 text-sm font-bold text-slate-900 dark:text-white"
                                />
                                <p className="text-[10px] text-slate-400 mt-1">সর্বশেষ N টি ফাইল</p>
                            </div>
                        </div>
                    </div>

                    <div className="grid grid-cols-1 md:grid-cols-3 gap-4 text-xs">
                        <label className="flex items-start gap-2.5 p-3.5 rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-50/70 dark:bg-slate-800/40 cursor-pointer">
                            <input
                                type="checkbox"
                                checked={scheduleUploadToDrive}
                                onChange={(e) => setScheduleUploadToDrive(e.target.checked)}
                                className="mt-0.5 w-4 h-4 accent-emerald-600 rounded"
                            />
                            <div>
                                <div className="font-bold text-slate-900 dark:text-white">Auto-Upload to Google Drive</div>
                                <div className="text-[11px] text-slate-500 mt-0.5">প্রতিবার শিডিউল ব্যাকআপ তৈরি হলে Google Drive-এ পাঠিয়ে দেবে।</div>
                            </div>
                        </label>

                        <label className="flex items-start gap-2.5 p-3.5 rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-50/70 dark:bg-slate-800/40 cursor-pointer">
                            <input
                                type="checkbox"
                                checked={keepLocalAfterDrive}
                                onChange={(e) => setKeepLocalAfterDrive(e.target.checked)}
                                className="mt-0.5 w-4 h-4 accent-sky-600 rounded"
                            />
                            <div>
                                <div className="font-bold text-slate-900 dark:text-white">Keep Local Copy on Server</div>
                                <div className="text-[11px] text-slate-500 mt-0.5">আনচেক করলে Drive-এ আপলোড শেষে সার্ভারের স্পেস খালি করবে।</div>
                            </div>
                        </label>

                        <label className="flex items-start gap-2.5 p-3.5 rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-50/70 dark:bg-slate-800/40 cursor-pointer">
                            <input
                                type="checkbox"
                                checked={scheduleIncludeVendor}
                                onChange={(e) => setScheduleIncludeVendor(e.target.checked)}
                                className="mt-0.5 w-4 h-4 accent-indigo-600 rounded"
                            />
                            <div>
                                <div className="font-bold text-slate-900 dark:text-white">Include vendor/ Folder</div>
                                <div className="text-[11px] text-slate-500 mt-0.5">অন্য ডোমেইনে সরাসরি এক্সট্রাক্ট করে ডিপ্লয় করার জন্য।</div>
                            </div>
                        </label>
                    </div>

                    {/* Last Scheduled Run Info */}
                    {settings?.last_scheduled_run_at && (
                        <div className={`p-3.5 rounded-xl border text-xs flex flex-col sm:flex-row sm:items-center justify-between gap-2 ${
                            settings.last_scheduled_status === 'success'
                                ? 'bg-emerald-50/60 dark:bg-emerald-950/20 border-emerald-200 dark:border-emerald-800 text-emerald-800 dark:text-emerald-200'
                                : 'bg-rose-50/60 dark:bg-rose-950/20 border-rose-200 dark:border-rose-800 text-rose-800 dark:text-rose-200'
                        }`}>
                            <div>
                                <strong>সর্বশেষ শিডিউল ব্যাকআপ:</strong> {formatDateTime(settings.last_scheduled_run_at)} • স্ট্যাটাস:{' '}
                                <strong className="uppercase">{settings.last_scheduled_status}</strong>
                                {settings.last_scheduled_error && <span className="block mt-1">{settings.last_scheduled_error}</span>}
                            </div>
                            {settings.next_scheduled_run_at && settings.schedule_enabled && (
                                <div className="font-bold">
                                    পরবর্তী ব্যাকআপ: {formatDateTime(settings.next_scheduled_run_at)}
                                </div>
                            )}
                        </div>
                    )}

                    {/* Action Buttons */}
                    <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-3 pt-4 border-t border-slate-100 dark:border-slate-800">
                        <button
                            type="button"
                            onClick={() => setShowCronInfo(prev => !prev)}
                            className="inline-flex items-center gap-1.5 text-xs font-bold text-slate-500 hover:text-slate-800 dark:text-slate-400 cursor-pointer self-start"
                        >
                            <Server className="w-4 h-4" />
                            <span>Server Cron &amp; Automation Details</span>
                            {showCronInfo ? <ChevronUp className="w-4 h-4" /> : <ChevronDown className="w-4 h-4" />}
                        </button>

                        <div className="flex flex-wrap items-center gap-3">
                            <button
                                type="button"
                                onClick={handleRunScheduledNow}
                                disabled={runningScheduledNow}
                                className="inline-flex items-center gap-2 px-5 py-3 rounded-xl border border-emerald-600 text-emerald-700 dark:text-emerald-300 bg-emerald-50 dark:bg-emerald-950/40 hover:bg-emerald-100 font-bold text-xs cursor-pointer disabled:opacity-50"
                            >
                                {runningScheduledNow ? <Loader2 className="w-4 h-4 animate-spin" /> : <Play className="w-4 h-4" />}
                                <span>Run Scheduled Backup Now</span>
                            </button>

                            <button
                                type="submit"
                                disabled={savingSettings}
                                className="inline-flex items-center gap-2 px-6 py-3 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-black text-sm shadow-md shadow-emerald-600/20 cursor-pointer disabled:opacity-50"
                            >
                                {savingSettings ? <Loader2 className="w-4 h-4 animate-spin" /> : <Save className="w-4 h-4" />}
                                <span>Save Schedule Settings</span>
                            </button>
                        </div>
                    </div>

                    {showCronInfo && systemInfo && (
                        <div className="p-4 rounded-2xl bg-slate-50 dark:bg-slate-800/50 border border-slate-200 dark:border-slate-700 space-y-3 text-xs">
                            <div>
                                <div className="font-bold text-slate-700 dark:text-slate-200 mb-1">Hostinger / Linux Cron Command:</div>
                                <div className="flex items-center gap-2 bg-white dark:bg-slate-900 px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700">
                                    <code className="font-mono text-[11px] text-slate-700 dark:text-slate-300 flex-1 break-all">
                                        {systemInfo.cron_command}
                                    </code>
                                    <button
                                        type="button"
                                        onClick={() => copyText(systemInfo.cron_command, 'cron_cmd')}
                                        className="px-2 py-1 rounded bg-slate-100 dark:bg-slate-800 text-slate-700 dark:text-slate-200 font-bold text-[11px] cursor-pointer"
                                    >
                                        {copiedKey === 'cron_cmd' ? 'Copied' : 'Copy'}
                                    </button>
                                </div>
                            </div>

                            <div>
                                <div className="font-bold text-slate-700 dark:text-slate-200 mb-1">Secret Webhook Cron URL (Alternative):</div>
                                <div className="flex items-center gap-2 bg-white dark:bg-slate-900 px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700">
                                    <code className="font-mono text-[11px] text-slate-700 dark:text-slate-300 flex-1 break-all">
                                        {systemInfo.cron_webhook_url}
                                    </code>
                                    <button
                                        type="button"
                                        onClick={() => copyText(systemInfo.cron_webhook_url, 'cron_url')}
                                        className="px-2 py-1 rounded bg-slate-100 dark:bg-slate-800 text-slate-700 dark:text-slate-200 font-bold text-[11px] cursor-pointer"
                                    >
                                        {copiedKey === 'cron_url' ? 'Copied' : 'Copy'}
                                    </button>
                                </div>
                            </div>
                        </div>
                    )}
                </form>
            </div>
        </div>
    );
};
