import React, { useState, useEffect } from 'react';
import { useLocation } from 'react-router-dom';
import { useAuth } from '../../context/AuthContext';
import { apiClient } from '../../api/client';
import {
    Smartphone,
    Laptop,
    ShieldCheck,
    AlertCircle,
    CheckCircle2,
    LogOut,
    KeyRound,
    User as UserIcon,
    Lock,
    Eye,
    EyeOff,
    RefreshCw,
    Clock,
    Globe,
    Shield,
    Camera,
    Trash2
} from 'lucide-react';

const HSC_BATCH_OPTIONS = Array.from({ length: 13 }, (_, i) => `HSC'${20 + i}`);

interface DeviceItem {
    id: number;
    name: string;
    ip_address: string | null;
    user_agent: string | null;
    is_current: boolean;
    last_used_at: string | null;
    created_at: string | null;
}

interface StudentSettingsPageProps {
    defaultView?: 'devices' | 'profile' | 'password';
}

export const StudentSettingsPage: React.FC<StudentSettingsPageProps> = ({ defaultView }) => {
    const { user, updateUser } = useAuth();
    const location = useLocation();

    // Determine active view strictly based on route URL (No internal tabs needed)
    const activeView = (() => {
        const path = location.pathname;
        if (path.includes('/devices')) return 'devices';
        if (path.includes('/password')) return 'password';
        if (path.includes('/profile')) return 'profile';
        return defaultView || 'devices';
    })();

    // Devices state
    const [devices, setDevices] = useState<DeviceItem[]>([]);
    const [devicesLoading, setDevicesLoading] = useState(true);
    const [deviceActionLoading, setDeviceActionLoading] = useState<number | 'others' | null>(null);
    const [deviceSuccessMsg, setDeviceSuccessMsg] = useState('');
    const [deviceErrorMsg, setDeviceErrorMsg] = useState('');

    // Profile form state
    const [name, setName] = useState(user?.name || '');
    const [email, setEmail] = useState(user?.email || '');
    const [hscBatch, setHscBatch] = useState(user?.hsc_batch || '');
    const [guardianPhone, setGuardianPhone] = useState(user?.guardian_phone || '');
    const [guardianAddress, setGuardianAddress] = useState(user?.guardian_address || '');
    const [tShirtSize, setTShirtSize] = useState(user?.t_shirt_size || '');
    const [dateOfBirth, setDateOfBirth] = useState(user?.date_of_birth ? String(user.date_of_birth).slice(0, 10) : '');
    const [profileLoading, setProfileLoading] = useState(false);
    const [profileSuccessMsg, setProfileSuccessMsg] = useState('');
    const [profileErrorMsg, setProfileErrorMsg] = useState('');
    const [avatarUploading, setAvatarUploading] = useState(false);

    // Password form state
    const [currentPassword, setCurrentPassword] = useState('');
    const [newPassword, setNewPassword] = useState('');
    const [newPasswordConfirm, setNewPasswordConfirm] = useState('');
    const [showCurrentPassword, setShowCurrentPassword] = useState(false);
    const [showNewPassword, setShowNewPassword] = useState(false);
    const [showConfirmPassword, setShowConfirmPassword] = useState(false);
    const [passwordLoading, setPasswordLoading] = useState(false);
    const [passwordSuccessMsg, setPasswordSuccessMsg] = useState('');
    const [passwordErrorMsg, setPasswordErrorMsg] = useState('');

    useEffect(() => {
        if (user) {
            setName(user.name || '');
            setEmail(user.email || '');
            setHscBatch(user.hsc_batch || '');
            setGuardianPhone(user.guardian_phone || '');
            setGuardianAddress(user.guardian_address || '');
            setTShirtSize(user.t_shirt_size || '');
            setDateOfBirth(user.date_of_birth ? String(user.date_of_birth).slice(0, 10) : '');
        }
    }, [user]);

    useEffect(() => {
        if (activeView === 'devices') {
            fetchDevices();
        }
    }, [activeView]);

    const fetchDevices = async () => {
        setDevicesLoading(true);
        setDeviceErrorMsg('');
        try {
            const { data } = await apiClient.get('/user/devices');
            setDevices(data.devices || []);
        } catch (err: any) {
            setDeviceErrorMsg('ডিভাইস তালিকা লোড করা যায়নি। আবার চেষ্টা করুন।');
        } finally {
            setDevicesLoading(false);
        }
    };

    const handleRevokeDevice = async (id: number) => {
        if (!window.confirm('আপনি কি নিশ্চিত যে এই ডিভাইসটি লগআউট করতে চান?')) {
            return;
        }

        setDeviceActionLoading(id);
        setDeviceSuccessMsg('');
        setDeviceErrorMsg('');
        try {
            const { data } = await apiClient.delete(`/user/devices/${id}`);
            setDeviceSuccessMsg(data.message || 'ডিভাইসটি সফলভাবে লগআউট করা হয়েছে।');
            await fetchDevices();
        } catch (err: any) {
            setDeviceErrorMsg(err.response?.data?.message || 'ডিভাইস লগআউট করতে সমস্যা হয়েছে।');
        } finally {
            setDeviceActionLoading(null);
        }
    };

    const handleLogoutOthers = async () => {
        if (!window.confirm('বর্তমান ডিভাইসটি ব্যতীত অন্য সকল ডিভাইস থেকে লগআউট করতে চান?')) {
            return;
        }

        setDeviceActionLoading('others');
        setDeviceSuccessMsg('');
        setDeviceErrorMsg('');
        try {
            const { data } = await apiClient.post('/user/devices/logout-others');
            setDeviceSuccessMsg(data.message || 'অন্যান্য সকল ডিভাইস থেকে সফলভাবে লগআউট হয়েছে।');
            await fetchDevices();
        } catch (err: any) {
            setDeviceErrorMsg(err.response?.data?.message || 'লগআউট করতে সমস্যা হয়েছে।');
        } finally {
            setDeviceActionLoading(null);
        }
    };

    const handleUpdateProfile = async (e: React.FormEvent) => {
        e.preventDefault();
        setProfileLoading(true);
        setProfileSuccessMsg('');
        setProfileErrorMsg('');

        try {
            const payload: Record<string, any> = {
                name,
                email,
                hsc_batch: hscBatch || null,
                guardian_address: guardianAddress.trim() || null,
                t_shirt_size: tShirtSize || null,
                date_of_birth: dateOfBirth || null,
            };
            const isGuardianPhoneLocked = user?.role === 'student' && Boolean(user?.guardian_phone);
            if (!isGuardianPhoneLocked) {
                payload.guardian_phone = guardianPhone.trim() || null;
            }
            const { data } = await apiClient.put('/user/profile', payload);
            setProfileSuccessMsg(data.message || 'প্রোফাইল সফলভাবে আপডেট হয়েছে!');
            if (updateUser && data.user) {
                updateUser(data.user);
            }
        } catch (err: any) {
            const msg = err.response?.data?.message || 'প্রোফাইল আপডেট ব্যর্থ হয়েছে। তথ্য যাচাই করুন।';
            setProfileErrorMsg(msg);
        } finally {
            setProfileLoading(false);
        }
    };

    const handleAvatarChange = async (e: React.ChangeEvent<HTMLInputElement>) => {
        const file = e.target.files?.[0];
        if (!file) return;
        e.target.value = '';

        setAvatarUploading(true);
        setProfileSuccessMsg('');
        setProfileErrorMsg('');

        try {
            const formData = new FormData();
            formData.append('avatar', file);
            const { data } = await apiClient.post('/user/avatar', formData, {
                headers: { 'Content-Type': 'multipart/form-data' },
            });
            if (updateUser && data.user) {
                updateUser(data.user);
            }
            setProfileSuccessMsg(data.message || 'প্রোফাইল ছবি সফলভাবে আপলোড হয়েছে।');
        } catch (err: any) {
            setProfileErrorMsg(err.response?.data?.message || 'ছবি আপলোড করা যায়নি। সর্বোচ্চ ২ MB এর JPG/PNG/WEBP ছবি দিন।');
        } finally {
            setAvatarUploading(false);
        }
    };

    const handleRemoveAvatar = async () => {
        if (!window.confirm('প্রোফাইল ছবি মুছে ফেলতে চান?')) return;
        setAvatarUploading(true);
        setProfileSuccessMsg('');
        setProfileErrorMsg('');
        try {
            const { data } = await apiClient.delete('/user/avatar');
            if (updateUser && data.user) {
                updateUser(data.user);
            }
            setProfileSuccessMsg(data.message || 'প্রোফাইল ছবি মুছে ফেলা হয়েছে।');
        } catch (err: any) {
            setProfileErrorMsg(err.response?.data?.message || 'ছবি মুছে ফেলা যায়নি।');
        } finally {
            setAvatarUploading(false);
        }
    };

    const handleChangePassword = async (e: React.FormEvent) => {
        e.preventDefault();
        setPasswordLoading(true);
        setPasswordSuccessMsg('');
        setPasswordErrorMsg('');

        if (newPassword.length < 8) {
            setPasswordErrorMsg('নতুন পাসওয়ার্ড কমপক্ষে ৮ অক্ষরের হতে হবে।');
            setPasswordLoading(false);
            return;
        }

        if (newPassword !== newPasswordConfirm) {
            setPasswordErrorMsg('নতুন পাসওয়ার্ড ও কনফার্ম পাসওয়ার্ড মিলছে না।');
            setPasswordLoading(false);
            return;
        }

        try {
            const { data } = await apiClient.put('/user/change-password', {
                current_password: currentPassword,
                password: newPassword,
                password_confirmation: newPasswordConfirm
            });
            setPasswordSuccessMsg(data.message || 'পাসওয়ার্ড সফলভাবে পরিবর্তন করা হয়েছে।');
            setCurrentPassword('');
            setNewPassword('');
            setNewPasswordConfirm('');
        } catch (err: any) {
            const msg = err.response?.data?.message || err.response?.data?.errors?.current_password?.[0] || 'পাসওয়ার্ড পরিবর্তন করা যায়নি।';
            setPasswordErrorMsg(msg);
        } finally {
            setPasswordLoading(false);
        }
    };

    const isMobileDevice = (name: string, ua?: string | null) => {
        const str = `${name} ${ua || ''}`.toLowerCase();
        return str.includes('android') || str.includes('iphone') || str.includes('ipad') || str.includes('mobile');
    };

    const formatDate = (dateStr?: string | null) => {
        if (!dateStr) return 'অজানা';
        try {
            const d = new Date(dateStr);
            return d.toLocaleString('bn-BD', {
                year: 'numeric',
                month: 'short',
                day: 'numeric',
                hour: '2-digit',
                minute: '2-digit'
            });
        } catch {
            return dateStr;
        }
    };

    return (
        <div className="max-w-5xl mx-auto space-y-6">
            {/* Page Header (No Internal Tabs) */}
            <div className="bg-white rounded-3xl p-6 sm:p-8 border border-slate-200/80 shadow-xs">
                <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
                    <div className="flex items-center gap-4">
                        <div className="relative shrink-0 group">
                            {user?.photo_url || user?.avatar_url ? (
                                <img
                                    src={user.photo_url || user.avatar_url || ''}
                                    alt={user.name || 'User'}
                                    className="w-16 h-16 rounded-2xl object-cover shadow-md border border-slate-200"
                                />
                            ) : (
                                <div className="w-16 h-16 rounded-2xl bg-gradient-to-tr from-sky-500 to-indigo-600 text-white flex items-center justify-center font-black text-2xl shadow-md shadow-sky-500/20">
                                    {user?.name?.charAt(0).toUpperCase() || 'U'}
                                </div>
                            )}
                            <label
                                className={`absolute -bottom-1.5 -right-1.5 w-7 h-7 rounded-full bg-slate-900 hover:bg-sky-600 text-white flex items-center justify-center shadow-md border-2 border-white cursor-pointer transition-colors ${avatarUploading ? 'opacity-60 pointer-events-none' : ''}`}
                                title="প্রোফাইল ছবি পরিবর্তন করুন"
                            >
                                <Camera className="w-3.5 h-3.5" />
                                <input
                                    type="file"
                                    accept="image/jpeg,image/png,image/webp"
                                    className="hidden"
                                    onChange={handleAvatarChange}
                                    disabled={avatarUploading}
                                />
                            </label>
                        </div>
                        <div>
                            <h1 className="text-xl sm:text-2xl font-black text-slate-900 tracking-tight">
                                {user?.name || 'শিক্ষার্থীর নাম'}
                            </h1>
                            <div className="flex flex-wrap items-center gap-x-3 gap-y-1 text-xs sm:text-sm text-slate-500 font-medium mt-1">
                                <span>ফোন: <span className="font-semibold text-slate-700">{user?.phone}</span></span>
                                <span>•</span>
                                <span>
                                    রেজিস্ট্রেশন নং: <span className="font-extrabold text-indigo-700 font-mono bg-indigo-50 border border-indigo-200/80 px-2 py-0.5 rounded-md">{user?.registration_number || 'লোড হচ্ছে...'}</span>
                                </span>
                                {user?.hsc_batch && (
                                    <>
                                        <span>•</span>
                                        <span className="font-bold text-sky-700 bg-sky-50 border border-sky-200/80 px-2 py-0.5 rounded-md">{user.hsc_batch}</span>
                                    </>
                                )}
                            </div>
                        </div>
                    </div>

                    {/* Active Section Indicator Badge */}
                    <div>
                        {activeView === 'devices' && (
                            <div className="inline-flex items-center gap-2 px-4 py-2 rounded-2xl bg-sky-50 text-sky-700 border border-sky-200 text-xs sm:text-sm font-bold shadow-2xs">
                                <Smartphone className="w-4 h-4 text-sky-600" />
                                <span>লগইন ডিভাইস ও নিরাপত্তা</span>
                                <span className="px-2 py-0.5 text-xs rounded-full bg-sky-200/80 text-sky-800 font-extrabold">
                                    {devices.length}/2 টি সক্রিয়
                                </span>
                            </div>
                        )}
                        {activeView === 'profile' && (
                            <div className="inline-flex items-center gap-2 px-4 py-2 rounded-2xl bg-sky-50 text-sky-700 border border-sky-200 text-xs sm:text-sm font-bold shadow-2xs">
                                <UserIcon className="w-4 h-4 text-sky-600" />
                                <span>প্রোফাইল তথ্য ও একাউন্ট</span>
                            </div>
                        )}
                        {activeView === 'password' && (
                            <div className="inline-flex items-center gap-2 px-4 py-2 rounded-2xl bg-sky-50 text-sky-700 border border-sky-200 text-xs sm:text-sm font-bold shadow-2xs">
                                <KeyRound className="w-4 h-4 text-sky-600" />
                                <span>পাসওয়ার্ড পরিবর্তন</span>
                            </div>
                        )}
                    </div>
                </div>
            </div>

            {/* VIEW 1: ACTIVE DEVICES & SECURITY */}
            {activeView === 'devices' && (
                <div className="space-y-6">
                    {/* Security Policy Card */}
                    <div className="bg-gradient-to-r from-sky-50 via-indigo-50/50 to-blue-50 border border-sky-100 rounded-3xl p-6 relative overflow-hidden">
                        <div className="flex items-start gap-4 relative z-10">
                            <div className="w-12 h-12 rounded-2xl bg-white text-sky-600 shadow-sm flex items-center justify-center shrink-0">
                                <Shield className="w-6 h-6" />
                            </div>
                            <div className="space-y-1">
                                <h2 className="text-base font-extrabold text-slate-900">
                                    ডিভাইস নিরাপত্তা নীতিমালা: সর্বোচ্চ ২টি সক্রিয় ডিভাইস
                                </h2>
                                <p className="text-xs sm:text-sm text-slate-600 leading-relaxed">
                                    আপনার অ্যাকাউন্ট সুরক্ষা ও কোর্স কন্টেন্টের গোপনীয়তা নিশ্চিত করতে একটি অ্যাকাউন্ট থেকে
                                    <strong> একসাথে সর্বোচ্চ ২টি ডিভাইসে</strong> লগইন করা যাবে। আপনি ৩য় কোনো নতুন ডিভাইসে লগইন করলে আগের সবচেয়ে পুরোনো ডিভাইসটি স্বয়ংক্রিয়ভাবে লগআউট হয়ে যাবে।
                                </p>
                                <div className="pt-2 flex flex-wrap items-center gap-2">
                                    <span className="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-xs font-bold bg-white text-sky-700 border border-sky-200">
                                        <CheckCircle2 className="w-3.5 h-3.5 text-sky-600" />
                                        সর্বোচ্চ সীমা: ২ টি ডিভাইস
                                    </span>
                                    <span className="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-xs font-bold bg-white text-indigo-700 border border-indigo-200">
                                        <Clock className="w-3.5 h-3.5 text-indigo-600" />
                                        বর্তমানে লগইন আছে: {devices.length} টি
                                    </span>
                                </div>
                            </div>
                        </div>
                    </div>

                    {/* Feedback Messages */}
                    {deviceSuccessMsg && (
                        <div className="p-4 rounded-2xl bg-emerald-50 border border-emerald-200 text-emerald-800 text-xs sm:text-sm flex items-center gap-3">
                            <CheckCircle2 className="w-5 h-5 text-emerald-600 shrink-0" />
                            <span>{deviceSuccessMsg}</span>
                        </div>
                    )}
                    {deviceErrorMsg && (
                        <div className="p-4 rounded-2xl bg-rose-50 border border-rose-200 text-rose-800 text-xs sm:text-sm flex items-center gap-3">
                            <AlertCircle className="w-5 h-5 text-rose-600 shrink-0" />
                            <span>{deviceErrorMsg}</span>
                        </div>
                    )}

                    {/* Devices List Header & Actions */}
                    <div className="bg-white rounded-3xl p-6 border border-slate-200/80 shadow-xs space-y-5">
                        <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-3 border-b border-slate-100 pb-4">
                            <div>
                                <h3 className="text-base font-black text-slate-900">
                                    লগইন থাকা ডিভাইসসমূহ ({devices.length}/2)
                                </h3>
                                <p className="text-xs text-slate-500">
                                    নিচে আপনার অ্যাকাউন্টে বর্তমানে অ্যাক্টিভ থাকা ডিভাইসগুলোর বিবরণ দেওয়া হলো
                                </p>
                            </div>

                            <div className="flex items-center gap-2">
                                <button
                                    type="button"
                                    onClick={fetchDevices}
                                    disabled={devicesLoading}
                                    className="px-3.5 py-2 rounded-xl border border-slate-200 text-slate-600 hover:text-sky-600 hover:border-sky-200 text-xs font-bold flex items-center gap-2 transition-colors cursor-pointer"
                                >
                                    <RefreshCw className={`w-3.5 h-3.5 ${devicesLoading ? 'animate-spin' : ''}`} />
                                    <span>রিফ্রেশ</span>
                                </button>

                                {devices.some(d => !d.is_current) && (
                                    <button
                                        type="button"
                                        onClick={handleLogoutOthers}
                                        disabled={deviceActionLoading === 'others'}
                                        className="px-3.5 py-2 rounded-xl bg-rose-50 border border-rose-200 text-rose-600 hover:bg-rose-100 text-xs font-bold flex items-center gap-2 transition-colors cursor-pointer"
                                    >
                                        <LogOut className="w-3.5 h-3.5" />
                                        <span>অন্যান্য সব ডিভাইস লগআউট</span>
                                    </button>
                                )}
                            </div>
                        </div>

                        {/* Device Cards */}
                        {devicesLoading ? (
                            <div className="py-12 flex flex-col items-center justify-center gap-3 text-slate-400">
                                <RefreshCw className="w-8 h-8 animate-spin text-sky-500" />
                                <span className="text-xs font-semibold">ডিভাইস তালিকা লোড হচ্ছে...</span>
                            </div>
                        ) : devices.length === 0 ? (
                            <div className="py-12 text-center text-slate-400 text-sm">
                                কোনো সক্রিয় সেশন পাওয়া যায়নি।
                            </div>
                        ) : (
                            <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                                {devices.map((device) => {
                                    const isMobile = isMobileDevice(device.name, device.user_agent);
                                    return (
                                        <div
                                            key={device.id}
                                            className={`rounded-2xl p-5 border transition-all ${
                                                device.is_current
                                                    ? 'bg-sky-50/40 border-sky-200 ring-2 ring-sky-500/10'
                                                    : 'bg-white border-slate-200 hover:border-slate-300'
                                            }`}
                                        >
                                            <div className="flex items-start justify-between gap-3">
                                                <div className="flex items-center gap-3.5">
                                                    <div
                                                        className={`w-11 h-11 rounded-xl flex items-center justify-center shrink-0 ${
                                                            device.is_current
                                                                ? 'bg-sky-600 text-white shadow-xs'
                                                                : 'bg-slate-100 text-slate-600'
                                                        }`}
                                                    >
                                                        {isMobile ? (
                                                            <Smartphone className="w-5 h-5" />
                                                        ) : (
                                                            <Laptop className="w-5 h-5" />
                                                        )}
                                                    </div>
                                                    <div>
                                                        <div className="flex items-center gap-2">
                                                            <h4 className="text-sm font-extrabold text-slate-900">
                                                                {device.name}
                                                            </h4>
                                                            {device.is_current && (
                                                                <span className="px-2 py-0.5 rounded-full text-[10px] font-black bg-emerald-100 text-emerald-700 border border-emerald-200">
                                                                    বর্তমান ডিভাইস
                                                                </span>
                                                            )}
                                                        </div>
                                                        <p className="text-xs text-slate-500 flex items-center gap-1.5 mt-0.5">
                                                            <Globe className="w-3 h-3 text-slate-400" />
                                                            <span>আইপি: {device.ip_address || 'অজানা'}</span>
                                                        </p>
                                                    </div>
                                                </div>
                                            </div>

                                            <div className="mt-4 pt-3 border-t border-slate-100 flex items-center justify-between text-xs text-slate-500">
                                                <div className="flex items-center gap-1.5">
                                                    <Clock className="w-3.5 h-3.5 text-slate-400" />
                                                    <span>সর্বশেষ সক্রিয়: {formatDate(device.last_used_at)}</span>
                                                </div>

                                                {!device.is_current ? (
                                                    <button
                                                        type="button"
                                                        onClick={() => handleRevokeDevice(device.id)}
                                                        disabled={deviceActionLoading === device.id}
                                                        className="px-2.5 py-1 rounded-lg text-rose-600 hover:bg-rose-50 font-bold transition-colors cursor-pointer"
                                                    >
                                                        {deviceActionLoading === device.id ? 'লগআউট হচ্ছে...' : 'লগআউট করুন'}
                                                    </button>
                                                ) : (
                                                    <span className="text-[11px] font-bold text-sky-600">
                                                        এখন ব্যবহার করছেন
                                                    </span>
                                                )}
                                            </div>
                                        </div>
                                    );
                                })}
                            </div>
                        )}
                    </div>
                </div>
            )}

            {/* VIEW 2: PROFILE INFORMATION */}
            {activeView === 'profile' && (
                <div className="bg-white rounded-3xl p-6 sm:p-8 border border-slate-200/80 shadow-xs space-y-6">
                    <div>
                        <h3 className="text-base font-black text-slate-900">ব্যক্তিগত তথ্য</h3>
                        <p className="text-xs text-slate-500">আপনার প্রোফাইল ও অভিভাবকের তথ্য আপডেট করুন</p>
                    </div>

                    {profileSuccessMsg && (
                        <div className="p-4 rounded-2xl bg-emerald-50 border border-emerald-200 text-emerald-800 text-xs sm:text-sm flex items-center gap-3">
                            <CheckCircle2 className="w-5 h-5 text-emerald-600 shrink-0" />
                            <span>{profileSuccessMsg}</span>
                        </div>
                    )}
                    {profileErrorMsg && (
                        <div className="p-4 rounded-2xl bg-rose-50 border border-rose-200 text-rose-800 text-xs sm:text-sm flex items-center gap-3">
                            <AlertCircle className="w-5 h-5 text-rose-600 shrink-0" />
                            <span>{profileErrorMsg}</span>
                        </div>
                    )}

                    <form onSubmit={handleUpdateProfile} className="space-y-4 max-w-xl">
                        {/* Profile Picture Upload Card */}
                        <div className="flex flex-col sm:flex-row sm:items-center gap-4 p-4 rounded-2xl bg-slate-50 border border-slate-200/80">
                            {user?.photo_url || user?.avatar_url ? (
                                <img
                                    src={user.photo_url || user.avatar_url || ''}
                                    alt={user.name || 'User'}
                                    className="w-16 h-16 rounded-2xl object-cover border border-slate-200 shrink-0"
                                />
                            ) : (
                                <div className="w-16 h-16 rounded-2xl bg-gradient-to-tr from-sky-500 to-indigo-600 text-white flex items-center justify-center font-black text-2xl shrink-0">
                                    {user?.name?.charAt(0).toUpperCase() || 'U'}
                                </div>
                            )}
                            <div className="space-y-2 flex-1">
                                <div>
                                    <p className="text-xs font-bold text-slate-800">প্রোফাইল ছবি</p>
                                    <p className="text-[11px] text-slate-500">JPG, PNG বা WEBP ফরম্যাট (সর্বোচ্চ ২ MB)</p>
                                </div>
                                <div className="flex flex-wrap items-center gap-2">
                                    <label className={`inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl bg-sky-600 hover:bg-sky-700 text-white text-xs font-bold cursor-pointer transition-colors ${avatarUploading ? 'opacity-60 pointer-events-none' : ''}`}>
                                        <Camera className="w-3.5 h-3.5" />
                                        <span>{avatarUploading ? 'আপলোড হচ্ছে...' : (user?.photo_url || user?.avatar_url ? 'ছবি পরিবর্তন করুন' : 'ছবি আপলোড করুন')}</span>
                                        <input
                                            type="file"
                                            accept="image/jpeg,image/png,image/webp"
                                            className="hidden"
                                            onChange={handleAvatarChange}
                                            disabled={avatarUploading}
                                        />
                                    </label>
                                    {(user?.photo_url || user?.avatar_url) && (
                                        <button
                                            type="button"
                                            onClick={handleRemoveAvatar}
                                            disabled={avatarUploading}
                                            className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl bg-white hover:bg-rose-50 text-rose-600 border border-rose-200 text-xs font-bold cursor-pointer transition-colors disabled:opacity-50"
                                        >
                                            <Trash2 className="w-3.5 h-3.5" />
                                            <span>মুছে ফেলুন</span>
                                        </button>
                                    )}
                                </div>
                            </div>
                        </div>

                        <div>
                            <label className="block text-xs font-bold text-slate-700 mb-1.5">
                                পূর্ণ নাম
                            </label>
                            <input
                                type="text"
                                required
                                value={name}
                                onChange={(e) => setName(e.target.value)}
                                className="w-full px-4 py-2.5 rounded-xl border border-slate-200 text-sm font-medium focus:border-sky-500 focus:ring-2 focus:ring-sky-500/20 focus:outline-hidden transition-all"
                                placeholder="আপনার নাম লিখুন"
                            />
                        </div>

                        {/* Auto-Generated Registration Number */}
                        <div>
                            <label className="block text-xs font-bold text-slate-700 mb-1.5 flex items-center justify-between">
                                <span>রেজিস্ট্রেশন নম্বর (স্টুডেন্ট আইডি)</span>
                                <span className="text-[10px] font-bold text-indigo-600 bg-indigo-50 px-2 py-0.5 rounded-md border border-indigo-200">
                                    অটো-জেনারেটেড
                                </span>
                            </label>
                            <div className="relative">
                                <input
                                    type="text"
                                    disabled
                                    value={user?.registration_number || 'লোড হচ্ছে...'}
                                    className="w-full px-4 py-2.5 rounded-xl border border-indigo-200 bg-indigo-50/40 text-indigo-900 font-mono font-bold text-sm cursor-not-allowed select-all"
                                />
                                <span className="absolute right-3 top-1/2 -translate-y-1/2 text-[10px] font-bold text-indigo-700 bg-indigo-100 px-2.5 py-0.5 rounded-md">
                                    স্থায়ী আইডি
                                </span>
                            </div>
                            <p className="text-[11px] text-slate-400 mt-1">
                                এই ইউনিক রেজিস্ট্রেশন নম্বরটি আপনার প্রতিটি কোর্স, লাইভ ক্লাস, পরীক্ষা ও সার্টিফিকেটের জন্য স্থায়ী স্টুডেন্ট আইডি হিসেবে ব্যবহৃত হবে।
                            </p>
                        </div>

                        <div>
                            <label className="block text-xs font-bold text-slate-700 mb-1.5">
                                মোবাইল নম্বর (স্থায়ী)
                            </label>
                            <div className="relative">
                                <input
                                    type="text"
                                    disabled
                                    value={user?.phone || ''}
                                    className="w-full px-4 py-2.5 rounded-xl border border-slate-200 bg-slate-50 text-slate-500 text-sm font-medium cursor-not-allowed"
                                />
                                <span className="absolute right-3 top-1/2 -translate-y-1/2 text-[10px] font-bold text-slate-400 bg-slate-200 px-2 py-0.5 rounded-md">
                                    পরিবর্তনযোগ্য নয়
                                </span>
                            </div>
                            <p className="text-[11px] text-slate-400 mt-1">
                                মোবাইল নম্বরটি আপনার মূল একাউন্ট আইডি হিসেবে ব্যবহৃত হয় বিধায় এটি পরিবর্তন করা যাবে না।
                            </p>
                        </div>

                        <div>
                            <label className="block text-xs font-bold text-slate-700 mb-1.5">
                                ইমেইল ঠিকানা
                            </label>
                            <input
                                type="email"
                                required
                                value={email}
                                onChange={(e) => setEmail(e.target.value)}
                                className="w-full px-4 py-2.5 rounded-xl border border-slate-200 text-sm font-medium focus:border-sky-500 focus:ring-2 focus:ring-sky-500/20 focus:outline-hidden transition-all"
                                placeholder="yourname@gmail.com"
                            />
                        </div>

                        <div>
                            <label className="block text-xs font-bold text-slate-700 mb-1.5">
                                HSC ব্যাচ
                            </label>
                            <select
                                value={hscBatch}
                                onChange={(e) => setHscBatch(e.target.value)}
                                className="w-full px-4 py-2.5 rounded-xl border border-slate-200 bg-white text-sm font-medium focus:border-sky-500 focus:ring-2 focus:ring-sky-500/20 focus:outline-hidden transition-all cursor-pointer"
                            >
                                <option value="">নির্বাচন করুন</option>
                                {HSC_BATCH_OPTIONS.map((batch) => (
                                    <option key={batch} value={batch}>{batch}</option>
                                ))}
                            </select>
                        </div>

                        {/* Guardian Phone Number (Student can add once; only Admin can change afterwards) */}
                        <div>
                            <label className="block text-xs font-bold text-slate-700 mb-1.5 flex items-center justify-between">
                                <span>অভিভাবকের ফোন নম্বর</span>
                                <span className={`text-[10px] font-bold px-2 py-0.5 rounded-md ${
                                    user?.role === 'student' && Boolean(user?.guardian_phone)
                                        ? 'text-amber-700 bg-amber-50 border border-amber-200'
                                        : 'text-slate-500 bg-slate-100'
                                }`}>
                                    {user?.role === 'student' && Boolean(user?.guardian_phone) ? 'শুধুমাত্র অ্যাডমিন পরিবর্তনযোগ্য' : 'ঐচ্ছিক'}
                                </span>
                            </label>
                            <div className="relative">
                                <input
                                    type="tel"
                                    disabled={user?.role === 'student' && Boolean(user?.guardian_phone)}
                                    value={guardianPhone}
                                    onChange={(e) => setGuardianPhone(e.target.value)}
                                    placeholder="01XXXXXXXXX"
                                    className={`w-full px-4 py-2.5 rounded-xl border text-sm font-medium transition-all ${
                                        user?.role === 'student' && Boolean(user?.guardian_phone)
                                            ? 'border-slate-200 bg-slate-50 text-slate-500 cursor-not-allowed'
                                            : 'border-slate-200 focus:border-sky-500 focus:ring-2 focus:ring-sky-500/20 focus:outline-hidden'
                                    }`}
                                />
                                {user?.role === 'student' && Boolean(user?.guardian_phone) && (
                                    <Lock className="w-3.5 h-3.5 text-slate-400 absolute right-3.5 top-1/2 -translate-y-1/2 pointer-events-none" />
                                )}
                            </div>
                            <p className="text-[11px] text-slate-400 mt-1">
                                {user?.role === 'student' && Boolean(user?.guardian_phone)
                                    ? 'অভিভাবকের ফোন নম্বর একবার যুক্ত হলে পরবর্তীতে শুধুমাত্র অ্যাডমিন এটি পরিবর্তন করতে পারবেন।'
                                    : 'একবার সংরক্ষণ করলে পরবর্তীতে শুধুমাত্র অ্যাডমিন এটি পরিবর্তন করতে পারবেন।'}
                            </p>
                        </div>

                        {/* Guardian Address */}
                        <div>
                            <label className="block text-xs font-bold text-slate-700 mb-1.5 flex items-center justify-between">
                                <span>অভিভাবকের ঠিকানা</span>
                                <span className="text-[10px] font-bold text-slate-500 bg-slate-100 px-2 py-0.5 rounded-md">ঐচ্ছিক</span>
                            </label>
                            <textarea
                                rows={2}
                                value={guardianAddress}
                                onChange={(e) => setGuardianAddress(e.target.value)}
                                className="w-full px-4 py-2.5 rounded-xl border border-slate-200 text-sm font-medium focus:border-sky-500 focus:ring-2 focus:ring-sky-500/20 focus:outline-hidden transition-all resize-y"
                                placeholder="বাসা নং, রোড, থানা, জেলা..."
                            />
                        </div>

                        {/* T-Shirt Size & Date of Birth */}
                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                            <div>
                                <label className="block text-xs font-bold text-slate-700 mb-1.5 flex items-center justify-between">
                                    <span>টি-শার্ট সাইজ</span>
                                    <span className="text-[10px] font-bold text-slate-500 bg-slate-100 px-2 py-0.5 rounded-md">ঐচ্ছিক</span>
                                </label>
                                <select
                                    value={tShirtSize}
                                    onChange={(e) => setTShirtSize(e.target.value)}
                                    className="w-full px-4 py-2.5 rounded-xl border border-slate-200 bg-white text-sm font-medium text-slate-800 focus:border-sky-500 focus:ring-2 focus:ring-sky-500/20 focus:outline-hidden transition-all"
                                >
                                    <option value="">নির্বাচন করুন</option>
                                    <option value="S">S</option>
                                    <option value="M">M</option>
                                    <option value="L">L</option>
                                    <option value="XL">XL</option>
                                    <option value="XXL">XXL</option>
                                    <option value="3XL">3XL</option>
                                </select>
                            </div>

                            <div>
                                <label className="block text-xs font-bold text-slate-700 mb-1.5 flex items-center justify-between">
                                    <span>জন্ম তারিখ</span>
                                    <span className="text-[10px] font-bold text-slate-500 bg-slate-100 px-2 py-0.5 rounded-md">ঐচ্ছিক</span>
                                </label>
                                <input
                                    type="date"
                                    value={dateOfBirth}
                                    onChange={(e) => setDateOfBirth(e.target.value)}
                                    max={new Date().toISOString().split('T')[0]}
                                    className="w-full px-4 py-2.5 rounded-xl border border-slate-200 text-sm font-medium text-slate-800 focus:border-sky-500 focus:ring-2 focus:ring-sky-500/20 focus:outline-hidden transition-all"
                                />
                            </div>
                        </div>

                        <div className="pt-2">
                            <button
                                type="submit"
                                disabled={profileLoading}
                                className="px-6 py-2.5 rounded-xl bg-gradient-to-r from-sky-600 to-indigo-600 text-white font-bold text-xs sm:text-sm shadow-md shadow-sky-600/20 hover:from-sky-700 hover:to-indigo-700 transition-all flex items-center gap-2 cursor-pointer disabled:opacity-60"
                            >
                                {profileLoading && <RefreshCw className="w-4 h-4 animate-spin" />}
                                <span>{profileLoading ? 'সংরক্ষণ হচ্ছে...' : 'তথ্য সংরক্ষণ করুন'}</span>
                            </button>
                        </div>
                    </form>
                </div>
            )}

            {/* VIEW 3: CHANGE PASSWORD */}
            {activeView === 'password' && (
                <div className="bg-white rounded-3xl p-6 sm:p-8 border border-slate-200/80 shadow-xs space-y-6">
                    <div>
                        <h3 className="text-base font-black text-slate-900">পাসওয়ার্ড পরিবর্তন করুন</h3>
                        <p className="text-xs text-slate-500">আপনার বর্তমান পাসওয়ার্ড যাচাই করে নতুন পাসওয়ার্ড দিন</p>
                    </div>

                    {passwordSuccessMsg && (
                        <div className="p-4 rounded-2xl bg-emerald-50 border border-emerald-200 text-emerald-800 text-xs sm:text-sm flex items-center gap-3">
                            <CheckCircle2 className="w-5 h-5 text-emerald-600 shrink-0" />
                            <span>{passwordSuccessMsg}</span>
                        </div>
                    )}
                    {passwordErrorMsg && (
                        <div className="p-4 rounded-2xl bg-rose-50 border border-rose-200 text-rose-800 text-xs sm:text-sm flex items-center gap-3">
                            <AlertCircle className="w-5 h-5 text-rose-600 shrink-0" />
                            <span>{passwordErrorMsg}</span>
                        </div>
                    )}

                    <form onSubmit={handleChangePassword} className="space-y-4 max-w-xl">
                        <div>
                            <label className="block text-xs font-bold text-slate-700 mb-1.5">
                                বর্তমান পাসওয়ার্ড
                            </label>
                            <div className="relative">
                                <input
                                    type={showCurrentPassword ? 'text' : 'password'}
                                    required
                                    value={currentPassword}
                                    onChange={(e) => setCurrentPassword(e.target.value)}
                                    className="w-full px-4 py-2.5 pr-11 rounded-xl border border-slate-200 text-sm font-medium focus:border-sky-500 focus:ring-2 focus:ring-sky-500/20 focus:outline-hidden transition-all"
                                    placeholder="আপনার বর্তমান পাসওয়ার্ড লিখুন"
                                />
                                <button
                                    type="button"
                                    onClick={() => setShowCurrentPassword(!showCurrentPassword)}
                                    className="absolute right-3 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-600 cursor-pointer p-1"
                                >
                                    {showCurrentPassword ? <EyeOff className="w-4 h-4" /> : <Eye className="w-4 h-4" />}
                                </button>
                            </div>
                        </div>

                        <div>
                            <label className="block text-xs font-bold text-slate-700 mb-1.5">
                                নতুন পাসওয়ার্ড (কমপক্ষে ৮ অক্ষর)
                            </label>
                            <div className="relative">
                                <input
                                    type={showNewPassword ? 'text' : 'password'}
                                    required
                                    value={newPassword}
                                    onChange={(e) => setNewPassword(e.target.value)}
                                    className="w-full px-4 py-2.5 pr-11 rounded-xl border border-slate-200 text-sm font-medium focus:border-sky-500 focus:ring-2 focus:ring-sky-500/20 focus:outline-hidden transition-all"
                                    placeholder="নতুন গোপন পাসওয়ার্ড"
                                />
                                <button
                                    type="button"
                                    onClick={() => setShowNewPassword(!showNewPassword)}
                                    className="absolute right-3 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-600 cursor-pointer p-1"
                                >
                                    {showNewPassword ? <EyeOff className="w-4 h-4" /> : <Eye className="w-4 h-4" />}
                                </button>
                            </div>
                        </div>

                        <div>
                            <label className="block text-xs font-bold text-slate-700 mb-1.5">
                                নতুন পাসওয়ার্ড নিশ্চিত করুন
                            </label>
                            <div className="relative">
                                <input
                                    type={showConfirmPassword ? 'text' : 'password'}
                                    required
                                    value={newPasswordConfirm}
                                    onChange={(e) => setNewPasswordConfirm(e.target.value)}
                                    className="w-full px-4 py-2.5 pr-11 rounded-xl border border-slate-200 text-sm font-medium focus:border-sky-500 focus:ring-2 focus:ring-sky-500/20 focus:outline-hidden transition-all"
                                    placeholder="নতুন পাসওয়ার্ডটি পুনরায় লিখুন"
                                />
                                <button
                                    type="button"
                                    onClick={() => setShowConfirmPassword(!showConfirmPassword)}
                                    className="absolute right-3 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-600 cursor-pointer p-1"
                                >
                                    {showConfirmPassword ? <EyeOff className="w-4 h-4" /> : <Eye className="w-4 h-4" />}
                                </button>
                            </div>
                        </div>

                        <div className="pt-2">
                            <button
                                type="submit"
                                disabled={passwordLoading}
                                className="px-6 py-2.5 rounded-xl bg-gradient-to-r from-sky-600 to-indigo-600 text-white font-bold text-xs sm:text-sm shadow-md shadow-sky-600/20 hover:from-sky-700 hover:to-indigo-700 transition-all flex items-center gap-2 cursor-pointer disabled:opacity-60"
                            >
                                {passwordLoading && <RefreshCw className="w-4 h-4 animate-spin" />}
                                <span>{passwordLoading ? 'পরিবর্তন হচ্ছে...' : 'পাসওয়ার্ড আপডেট করুন'}</span>
                            </button>
                        </div>
                    </form>
                </div>
            )}
        </div>
    );
};
