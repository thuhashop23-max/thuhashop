import React, { useState, useEffect, useRef } from 'react';
import { Link, useNavigate, useLocation } from 'react-router-dom';
import { useAuth } from '../../context/AuthContext';
import { useLanguage } from '../../context/LanguageContext';
import { useSettings } from '../../context/SettingsContext';
import { ThemeSwitcher } from '../ui/ThemeSwitcher';
import { CourseSearchCard } from './CourseSearchCard';
import { getLocalizedText } from '../../utils/localization';
import { apiClient, formatBDT, getImageUrl } from '../../api/client';
import { 
    Home,
    GraduationCap, 
    BookOpen, 
    FileText, 
    Users, 
    ClipboardList,
    Search,
    Menu, 
    X, 
    User as UserIcon, 
    LayoutDashboard, 
    LogOut, 
    ChevronDown,
    Zap,
    Boxes,
    PhoneCall,
    BookMarked,
    Shield,
    Bell,
    CheckCheck,
    ExternalLink,
    ChevronRight,
    Loader2
} from 'lucide-react';
import { Course, HeaderMenuItem } from '../../types';

const DEFAULT_NAV_ITEMS: HeaderMenuItem[] = [
    {
        id: '1',
        label: 'হোম',
        label_en: 'Home',
        url: '/',
        is_external: false,
        highlight: false,
    },
    {
        id: '2',
        label: 'EdGenie এর প্রোগ্রামসমূহ',
        label_en: 'EdGenie Programs',
        url: '/courses',
        is_external: false,
        highlight: false,
        children: [
            { id: '2-1', label: "HSC'25 ব্যাচের প্রোগ্রামসমূহ", label_en: "HSC'25 Programs", url: '/?tab=hsc25#programs' },
            { id: '2-2', label: "HSC'26 ব্যাচের প্রোগ্রামসমূহ", label_en: "HSC'26 Programs", url: '/?tab=hsc26#programs' },
            { id: '2-3', label: "HSC'27 ব্যাচের প্রোগ্রামসমূহ", label_en: "HSC'27 Programs", url: '/?tab=hsc27#programs' },
            { id: '2-4', label: "HSC'28 ব্যাচের প্রোগ্রামসমূহ", label_en: "HSC'28 Programs", url: '/?tab=hsc28#programs' },
        ],
    },
    {
        id: '3',
        label: 'সকল কোর্স',
        label_en: 'All Courses',
        url: '/courses',
        is_external: false,
        highlight: false,
    },
    {
        id: '4',
        label: 'অনলাইন এক্সাম',
        label_en: 'Online Exams',
        url: '/student/exams',
        is_external: false,
        highlight: true,
    },
];

export const Navbar: React.FC = () => {
    const { user, logout } = useAuth();
    const { t, language } = useLanguage();
    const { settings, loading } = useSettings();
    const navigate = useNavigate();
    const location = useLocation();

    const [mobileMenuOpen, setMobileMenuOpen] = useState(false);
    const [userDropdownOpen, setUserDropdownOpen] = useState(false);
    const [openDropdownId, setOpenDropdownId] = useState<string | null>(null);
    const dropdownCloseTimerRef = useRef<number | null>(null);

    const handleDropdownEnter = (id: string) => {
        if (dropdownCloseTimerRef.current !== null) {
            window.clearTimeout(dropdownCloseTimerRef.current);
            dropdownCloseTimerRef.current = null;
        }
        setOpenDropdownId(id);
    };

    const handleDropdownLeave = () => {
        if (dropdownCloseTimerRef.current !== null) {
            window.clearTimeout(dropdownCloseTimerRef.current);
        }
        dropdownCloseTimerRef.current = window.setTimeout(() => {
            setOpenDropdownId(null);
            dropdownCloseTimerRef.current = null;
        }, 200);
    };

    useEffect(() => {
        return () => {
            if (dropdownCloseTimerRef.current !== null) {
                window.clearTimeout(dropdownCloseTimerRef.current);
            }
        };
    }, []);
    const [searchModalOpen, setSearchModalOpen] = useState(false);
    const [searchQuery, setSearchQuery] = useState('');
    const [searchYear, setSearchYear] = useState('');
    const [searchResults, setSearchResults] = useState<Course[]>([]);
    const [searchTotal, setSearchTotal] = useState(0);
    const [searchLoading, setSearchLoading] = useState(false);
    const searchSeqRef = useRef(0);
    const [logoError, setLogoError] = useState(false);
    const [notifications, setNotifications] = useState<any[]>([]);
    const [unreadCount, setUnreadCount] = useState(0);
    const [notifDropdownOpen, setNotifDropdownOpen] = useState(false);

    const headerSettings = settings?.header_settings;
    const logoUrl = headerSettings?.logo_url ?? settings?.logo_url;
    const logoHeight = headerSettings?.logo_height || 42;

    const brandTitle = getLocalizedText(
        headerSettings?.brand_title,
        headerSettings?.brand_title_en,
        language
    ) || settings?.site_name || 'EdGenie';

    const brandSubtitle = getLocalizedText(
        headerSettings?.brand_subtitle,
        headerSettings?.brand_subtitle_en,
        language
    ) || '';

    const announcementText = getLocalizedText(
        headerSettings?.announcement_text,
        headerSettings?.announcement_text_en,
        language
    );

    const ctaButtonText = getLocalizedText(
        headerSettings?.cta_button_text,
        headerSettings?.cta_button_text_en,
        language
    );

    const menuItems: HeaderMenuItem[] = (headerSettings?.menu_items && headerSettings.menu_items.length > 0)
        ? headerSettings.menu_items
        : DEFAULT_NAV_ITEMS;

    useEffect(() => {
        setLogoError(false);
    }, [logoUrl]);

    // Close dropdowns on route change
    useEffect(() => {
        setMobileMenuOpen(false);
        setOpenDropdownId(null);
        setUserDropdownOpen(false);
        setSearchModalOpen(false);
        setNotifDropdownOpen(false);
    }, [location.pathname]);

    useEffect(() => {
        if (!user) return;
        const fetchNotifs = async () => {
            try {
                const { data } = await apiClient.get('/notifications');
                setNotifications(data.data || []);
                const unreadRes = await apiClient.get('/notifications/unread-count');
                setUnreadCount(unreadRes.data.unread_count || 0);
            } catch {}
        };
        fetchNotifs();
        const interval = setInterval(fetchNotifs, 30000);
        return () => clearInterval(interval);
    }, [user]);

    const markAllRead = async () => {
        try {
            await apiClient.post('/notifications/read-all');
            setUnreadCount(0);
            setNotifications(prev => prev.map(n => ({ ...n, read_at: new Date().toISOString() })));
        } catch {}
    };

    const handleNotificationClick = async (n: any) => {
        try {
            if (!n.read_at) {
                await apiClient.post(`/notifications/${n.id}/read`);
                setNotifications(prev => prev.map(item => item.id === n.id ? { ...item, read_at: new Date().toISOString() } : item));
                setUnreadCount(prev => Math.max(0, prev - 1));
            }
        } catch {}
        setNotifDropdownOpen(false);
        const targetLink = n.data?.link || n.link;
        if (targetLink) {
            navigate(targetLink);
        }
    };

    const getDashboardPath = () => {
        if (!user) return '/login';
        if (user.role === 'admin' || Boolean(user.custom_role_id || user.custom_role)) return '/admin';
        if (user.role === 'teacher') return '/teacher';
        return '/student';
    };

    // Live debounced course search inside Quick Search Modal as user types or picks a batch year
    useEffect(() => {
        if (!searchModalOpen) {
            return;
        }
        const q = searchQuery.trim();
        if (!q && !searchYear) {
            searchSeqRef.current++;
            setSearchResults([]);
            setSearchTotal(0);
            setSearchLoading(false);
            return;
        }

        const seq = ++searchSeqRef.current;
        setSearchLoading(true);
        const timer = window.setTimeout(async () => {
            try {
                const params = new URLSearchParams({ per_page: '8' });
                if (q) params.set('search', q);
                if (searchYear) params.set('year', searchYear);
                const { data } = await apiClient.get(`/courses?${params.toString()}`);
                if (seq !== searchSeqRef.current) {
                    return;
                }
                const list: Course[] = data?.data || [];
                setSearchResults(list);
                setSearchTotal(data?.total ?? list.length);
            } catch {
                if (seq === searchSeqRef.current) {
                    setSearchResults([]);
                    setSearchTotal(0);
                }
            } finally {
                if (seq === searchSeqRef.current) {
                    setSearchLoading(false);
                }
            }
        }, 180);

        return () => window.clearTimeout(timer);
    }, [searchQuery, searchYear, searchModalOpen]);

    const handleSearchSubmit = (e: React.FormEvent) => {
        e.preventDefault();
        const q = searchQuery.trim();
        if (q || searchYear) {
            const params = new URLSearchParams();
            if (q) params.set('search', q);
            if (searchYear) params.set('year', searchYear);
            navigate(`/courses?${params.toString()}`);
            setSearchModalOpen(false);
            setSearchQuery('');
            setSearchYear('');
        }
    };

    const handleSelectSearchCourse = (slug: string) => {
        setSearchModalOpen(false);
        setSearchQuery('');
        setSearchYear('');
        navigate(`/courses/${slug}`);
    };

    const isHome = location.pathname === '/';

    // 10MS Style Header Banner Dismissal State
    const bannerKey = `${headerSettings?.banner_image_url || ''}_${headerSettings?.banner_title || ''}_${headerSettings?.banner_bg_color || ''}`;
    const [bannerDismissed, setBannerDismissed] = useState<boolean>(() => {
        try {
            return sessionStorage.getItem(`EdGenie_header_banner_dismissed_${bannerKey}`) === 'true';
        } catch {
            return false;
        }
    });

    useEffect(() => {
        try {
            const isDismissed = sessionStorage.getItem(`EdGenie_header_banner_dismissed_${bannerKey}`) === 'true';
            setBannerDismissed(isDismissed);
        } catch {
            setBannerDismissed(false);
        }
    }, [bannerKey]);

    const handleDismissBanner = () => {
        setBannerDismissed(true);
        try {
            sessionStorage.setItem(`EdGenie_header_banner_dismissed_${bannerKey}`, 'true');
        } catch {}
    };

    const shouldShowBanner = Boolean(
        headerSettings?.banner_enabled &&
        !bannerDismissed &&
        (headerSettings?.banner_show_on === 'home' ? isHome : true)
    );

    return (
        <div className={`${headerSettings?.sticky !== false ? 'sticky top-0' : 'relative'} z-50`}>
            {/* Announcement Top Banner */}
            {headerSettings?.announcement_enabled && announcementText && (
                <div
                    style={{ backgroundColor: headerSettings.announcement_bg || '#e81140' }}
                    className="w-full text-white text-xs font-semibold py-1.5 px-4 text-center shadow-xs transition-colors"
                >
                    <div className="max-w-7xl mx-auto flex items-center justify-center gap-2">
                        <span>{announcementText}</span>
                        {headerSettings.announcement_link && (
                            headerSettings.announcement_link.startsWith('http') ? (
                                <a
                                    href={headerSettings.announcement_link}
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    className="underline font-bold text-[11px] opacity-90 hover:opacity-100 inline-flex items-center gap-0.5 ml-1"
                                >
                                    <span>বিস্তারিত দেখুন</span>
                                    <ChevronRight className="w-3 h-3" />
                                </a>
                            ) : (
                                <Link
                                    to={headerSettings.announcement_link}
                                    className="underline font-bold text-[11px] opacity-90 hover:opacity-100 inline-flex items-center gap-0.5 ml-1"
                                >
                                    <span>বিস্তারিত দেখুন</span>
                                    <ChevronRight className="w-3 h-3" />
                                </Link>
                            )
                        )}
                    </div>
                </div>
            )}

            <header className="bg-white/95 dark:bg-slate-900/95 backdrop-blur-md border-b border-slate-200/80 dark:border-slate-800 shadow-xs transition-all">
                {/* Clean EdGenie / ThuhaShop Style Header */}
                <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 h-16 sm:h-[72px] relative flex items-center justify-between">

                {/* Brand Logo (Left) */}
                <div className="relative z-10 pl-2 sm:pl-3 flex items-center shrink-0">
                    <Link to="/" className="flex items-center gap-2 sm:gap-2.5 group">
                        {logoUrl && !logoError ? (
                            <img
                                src={logoUrl}
                                alt={settings?.site_name || 'EdGenie'}
                                onError={() => setLogoError(true)}
                                style={{ height: `${logoHeight}px` }}
                                className="w-auto max-w-[140px] sm:max-w-[190px] object-contain group-hover:scale-105 transition-transform drop-shadow-xs"
                            />
                        ) : loading ? (
                            <div style={{ height: `${logoHeight}px`, width: '120px' }} className="shrink-0" />
                        ) : (
                            <div className="flex items-center gap-2">
                                <div className="w-9 h-9 sm:w-10 sm:h-10 rounded-xl bg-white text-sky-700 shadow-md flex items-center justify-center font-black group-hover:rotate-6 transition-transform">
                                    <GraduationCap className="w-5 h-5 sm:w-6 sm:h-6 text-sky-600" />
                                </div>
                                <div className="flex flex-col leading-none">
                                    <span className="text-base sm:text-xl font-black tracking-tight text-white drop-shadow-xs">
                                        {brandTitle}
                                    </span>
                                    <span className="text-[10px] sm:text-xs font-black tracking-widest text-amber-300 drop-shadow-xs">
                                        {brandSubtitle}
                                    </span>
                                </div>
                            </div>
                        )}
                    </Link>
                </div>

                {/* Center Dynamic Navigation Menu Items (Bondi Pathshala Style) */}
                <nav className="hidden lg:flex items-center gap-1 sm:gap-1.5 relative z-10 px-2">
                    {menuItems.map((item) => {
                        const hasChildren = Boolean(item.children && item.children.length > 0);
                        const isCurrentActive = location.pathname === item.url && !hasChildren;
                        const isOpen = openDropdownId === item.id;
                        const itemLabel = getLocalizedText(item.label, item.label_en, language) || item.label;

                        if (hasChildren) {
                            return (
                                <div
                                    key={item.id}
                                    className="relative"
                                    onMouseEnter={() => handleDropdownEnter(item.id)}
                                    onMouseLeave={handleDropdownLeave}
                                >
                                    <Link
                                        to={item.url}
                                        onClick={() => setOpenDropdownId(null)}
                                        className={`flex items-center gap-1.5 px-3.5 py-2 rounded-full font-bold text-xs sm:text-sm transition-colors ${
                                            isOpen || (location.pathname.startsWith(item.url) && item.url !== '/')
                                                ? 'text-sky-600 dark:text-sky-400 bg-sky-50 dark:bg-slate-800'
                                                : 'text-slate-700 dark:text-slate-200 hover:text-sky-600 dark:hover:text-sky-400 hover:bg-slate-50 dark:hover:bg-slate-800'
                                        }`}
                                    >
                                        {item.url.includes('course') ? (
                                            <GraduationCap className="w-4 h-4 text-sky-500" />
                                        ) : item.label.includes('বই') || item.label.toLowerCase().includes('book') ? (
                                            <BookOpen className="w-4 h-4 text-amber-500" />
                                        ) : (
                                            <Zap className="w-4 h-4 text-sky-500" />
                                        )}
                                        <span>{itemLabel}</span>
                                        {item.highlight && <span className="w-2 h-2 rounded-full bg-amber-400 animate-pulse" />}
                                        <ChevronDown className={`w-3.5 h-3.5 text-slate-400 transition-transform duration-200 ${isOpen ? 'rotate-180' : ''}`} />
                                    </Link>

                                    {/* Dropdown Menu with invisible hover bridge (no gap) */}
                                    {isOpen && (
                                        <div
                                            className="absolute left-0 top-full pt-2 z-50"
                                            onMouseEnter={() => handleDropdownEnter(item.id)}
                                            onMouseLeave={handleDropdownLeave}
                                        >
                                            <div className="min-w-[230px] w-max max-w-xs bg-white dark:bg-slate-900 rounded-2xl shadow-xl border border-slate-100 dark:border-slate-800 py-2.5 animate-in fade-in slide-in-from-top-2 duration-150">
                                                {item.children!.map((sub) => {
                                                    const subLabel = getLocalizedText(sub.label, sub.label_en, language) || sub.label;
                                                    return sub.is_external || sub.url.startsWith('http') ? (
                                                        <a
                                                            key={sub.id}
                                                            href={sub.url}
                                                            target="_blank"
                                                            rel="noopener noreferrer"
                                                            onClick={() => setOpenDropdownId(null)}
                                                            className="flex items-center justify-between gap-2.5 px-4 py-2.5 text-xs font-bold text-slate-700 dark:text-slate-200 hover:bg-sky-50 dark:hover:bg-slate-800 hover:text-sky-600 transition-colors"
                                                        >
                                                            <div className="flex items-center gap-2">
                                                                <Zap className="w-3.5 h-3.5 text-sky-500 shrink-0" />
                                                                <span>{subLabel}</span>
                                                            </div>
                                                            <ExternalLink className="w-3 h-3 text-slate-400" />
                                                        </a>
                                                    ) : (
                                                        <Link
                                                            key={sub.id}
                                                            to={sub.url}
                                                            onClick={() => setOpenDropdownId(null)}
                                                            className="flex items-center gap-2.5 px-4 py-2.5 text-xs font-bold text-slate-700 dark:text-slate-200 hover:bg-sky-50 dark:hover:bg-slate-800 hover:text-sky-600 transition-colors"
                                                        >
                                                            <Zap className="w-3.5 h-3.5 text-sky-500 shrink-0" />
                                                            <span>{subLabel}</span>
                                                        </Link>
                                                    );
                                                })}
                                            </div>
                                        </div>
                                    )}
                                </div>
                            );
                        }

                        if (item.is_external || item.url.startsWith('http')) {
                            return (
                                <a
                                    key={item.id}
                                    href={item.url}
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    className={`flex items-center gap-1.5 px-3.5 py-2 rounded-full font-bold text-xs sm:text-sm text-slate-700 dark:text-slate-200 hover:text-sky-600 dark:hover:text-sky-400 hover:bg-slate-50 dark:hover:bg-slate-800 transition-colors ${
                                        item.highlight ? 'bg-amber-50 dark:bg-amber-950/30 text-amber-600 dark:text-amber-400 font-extrabold' : ''
                                    }`}
                                >
                                    <span>{itemLabel}</span>
                                    {item.highlight && <Zap className="w-3 h-3 text-amber-500" />}
                                    <ExternalLink className="w-3 h-3 text-slate-400" />
                                </a>
                            );
                        }

                        return (
                            <Link
                                key={item.id}
                                to={item.url}
                                className={`flex items-center gap-1.5 px-3.5 py-2 rounded-lg font-bold text-xs sm:text-sm transition-all ${
                                    isCurrentActive
                                        ? 'bg-[#e81140]/10 text-[#e81140] font-extrabold'
                                        : item.highlight
                                            ? 'bg-[#e81140]/10 text-[#e81140] hover:bg-[#e81140]/20 font-bold'
                                            : 'text-slate-700 dark:text-slate-200 hover:text-[#e81140] hover:bg-slate-50 dark:hover:bg-slate-800'
                                }`}
                            >
                                {item.url === '/' && <Home className={`w-4 h-4 ${isCurrentActive ? 'text-sky-600 fill-sky-600' : 'text-slate-400'}`} />}
                                {item.url.includes('contact') && <Users className="w-4 h-4 text-purple-500" />}
                                {item.url.includes('free') && <FileText className="w-4 h-4 text-emerald-500" />}
                                {item.url.includes('exam') && <ClipboardList className="w-4 h-4 text-sky-500" />}
                                <span>{itemLabel}</span>
                                {item.highlight && <Zap className="w-3 h-3 text-amber-500" />}
                            </Link>
                        );
                    })}
                </nav>

                {/* Right Side Actions (Search, Login & Enroll CTA Buttons) */}
                <div className="relative z-10 flex items-center gap-2 sm:gap-3 pr-1 sm:pr-2 shrink-0">
                    {/* Search Icon Button */}
                    <button
                        type="button"
                        onClick={() => setSearchModalOpen(true)}
                        className="p-2 sm:p-2.5 text-slate-700 dark:text-slate-200 hover:text-sky-600 dark:hover:text-sky-400 hover:bg-slate-100 dark:hover:bg-slate-800 rounded-full transition-colors cursor-pointer"
                        title="কোর্স খুঁজুন"
                    >
                        <Search className="w-4 h-4 sm:w-5 sm:h-5" />
                    </button>

                    {/* Theme switcher */}
                    {headerSettings?.show_theme_toggle !== false && (
                        <div className="hidden sm:block">
                            <ThemeSwitcher variant="compact" />
                        </div>
                    )}

                    {/* Optional Custom Header CTA Button */}
                    {headerSettings?.cta_button_enabled && ctaButtonText && (
                        headerSettings.cta_button_link?.startsWith('http') ? (
                            <a
                                href={headerSettings.cta_button_link}
                                target="_blank"
                                rel="noopener noreferrer"
                                className="px-3.5 py-1.5 sm:px-4 sm:py-2 rounded-full text-xs font-bold text-sky-700 dark:text-sky-300 bg-sky-50 dark:bg-sky-950/60 hover:bg-sky-100 dark:hover:bg-sky-900 border border-sky-200 dark:border-sky-800 transition-colors shadow-2xs hidden md:inline-flex items-center gap-1"
                            >
                                <Zap className="w-3.5 h-3.5 text-sky-500" />
                                <span>{ctaButtonText}</span>
                            </a>
                        ) : (
                            <Link
                                to={headerSettings.cta_button_link || '/courses'}
                                className="px-3.5 py-1.5 sm:px-4 sm:py-2 rounded-full text-xs font-bold text-sky-700 dark:text-sky-300 bg-sky-50 dark:bg-sky-950/60 hover:bg-sky-100 dark:hover:bg-sky-900 border border-sky-200 dark:border-sky-800 transition-colors shadow-2xs hidden md:inline-flex items-center gap-1"
                            >
                                <Zap className="w-3.5 h-3.5 text-sky-500" />
                                <span>{ctaButtonText}</span>
                            </Link>
                        )
                    )}

                    {/* Authentication and CTA Buttons */}
                    {user ? (
                        <div className="flex items-center gap-1 sm:gap-1.5">
                            {/* Notification Bell */}
                            <div className="relative">
                                <button
                                    type="button"
                                    onClick={() => setNotifDropdownOpen(!notifDropdownOpen)}
                                    className="p-2 sm:p-2.5 text-slate-700 dark:text-slate-200 hover:text-sky-600 dark:hover:text-sky-400 hover:bg-slate-100 dark:hover:bg-slate-800 rounded-full transition-colors cursor-pointer relative"
                                    title="নোটিফিকেশনসমূহ"
                                >
                                    <Bell className="w-4 h-4 sm:w-4.5 sm:h-4.5" />
                                    {unreadCount > 0 && (
                                        <span className="absolute top-1.5 right-1.5 w-2.5 h-2.5 bg-rose-500 rounded-full ring-2 ring-white animate-pulse" />
                                    )}
                                </button>

                                {notifDropdownOpen && (
                                    <div 
                                        className="absolute right-0 mt-2 w-72 sm:w-80 bg-white dark:bg-slate-900 rounded-2xl shadow-xl border border-slate-100 dark:border-slate-800 py-2 z-50 animate-in fade-in slide-in-from-top-2 duration-150"
                                        onMouseLeave={() => setNotifDropdownOpen(false)}
                                    >
                                        <div className="px-4 py-2 border-b border-slate-100 dark:border-slate-800 flex items-center justify-between">
                                            <span className="text-xs font-bold text-slate-800 dark:text-slate-100">নোটিফিকেশনসমূহ</span>
                                            {unreadCount > 0 && (
                                                <button
                                                    onClick={markAllRead}
                                                    className="text-[10px] font-bold text-sky-600 hover:text-sky-700 hover:underline flex items-center gap-1 cursor-pointer"
                                                >
                                                    <CheckCheck className="w-3 h-3" />
                                                    <span>পড়েছি চিহ্নিত করুন</span>
                                                </button>
                                            )}
                                        </div>
                                        <div className="max-h-60 overflow-y-auto divide-y divide-slate-50 dark:divide-slate-800">
                                            {notifications.length === 0 ? (
                                                <div className="p-4 text-center text-xs text-slate-400">
                                                    কোনো নতুন নোটিফিকেশন নেই
                                                </div>
                                            ) : (
                                                notifications.slice(0, 8).map((n) => (
                                                    <div 
                                                        key={n.id} 
                                                        onClick={() => handleNotificationClick(n)}
                                                        className={`p-3 hover:bg-slate-50 dark:hover:bg-slate-800/60 transition-colors cursor-pointer ${
                                                            !n.read_at ? 'bg-sky-50/50 dark:bg-sky-950/40' : ''
                                                        }`}
                                                    >
                                                        <div className="flex items-center justify-between gap-1">
                                                            <p className="text-xs font-bold text-slate-800 dark:text-slate-100 line-clamp-1">
                                                                {n.data?.title || n.title || 'বিজ্ঞপ্তি'}
                                                            </p>
                                                            {!n.read_at && (
                                                                <span className="w-1.5 h-1.5 rounded-full bg-sky-500 shrink-0" />
                                                            )}
                                                        </div>
                                                        <p className="text-[11px] text-slate-500 dark:text-slate-400 mt-0.5 line-clamp-2">
                                                            {n.data?.message || n.message}
                                                        </p>
                                                    </div>
                                                ))
                                            )}
                                        </div>
                                    </div>
                                )}
                            </div>

                            {/* Click on User / Admin directly goes to Admin Panel / Dashboard */}
                            <Link
                                to={getDashboardPath()}
                                className="flex items-center gap-2 px-3 sm:px-4 py-1.5 sm:py-2 rounded-full bg-white/90 dark:bg-slate-800/90 text-slate-800 dark:text-white border border-slate-200/90 dark:border-slate-700 shadow-xs hover:border-sky-400 hover:text-sky-600 transition-all cursor-pointer group"
                                title={user.role === 'admin' ? 'অ্যাডমিন প্যানেলে যান' : 'ড্যাশবোর্ডে যান'}
                            >
                                <div className="w-7 h-7 rounded-full bg-gradient-to-tr from-sky-500 to-amber-500 text-white font-bold text-xs flex items-center justify-center">
                                    {user.name.charAt(0).toUpperCase()}
                                </div>
                                <span className="font-extrabold text-xs sm:text-sm hidden sm:inline max-w-[100px] truncate">
                                    {user.name.split(' ')[0]}
                                </span>
                            </Link>

                            {/* Quick Logout Button */}
                            <button
                                type="button"
                                onClick={logout}
                                className="p-2 text-slate-400 hover:text-rose-500 hover:bg-rose-50 dark:hover:bg-rose-950/40 rounded-full transition-colors cursor-pointer"
                                title="লগআউট"
                            >
                                <LogOut className="w-4 h-4" />
                            </button>
                        </div>
                    ) : (
                        <div className="flex items-center gap-2">
                            {/* Join Now (#e81140 EdGenie Primary Button) */}
                            <Link
                                to="/login"
                                className="px-5 sm:px-6 py-2 sm:py-2.5 rounded-lg text-xs sm:text-sm font-bold text-white bg-[#e81140] hover:bg-[#c70d36] shadow-md shadow-[#e81140]/25 transition-all transform active:scale-95 cursor-pointer whitespace-nowrap"
                            >
                                Join Now
                            </Link>
                        </div>
                    )}

                    {/* Mobile Hamburger Button */}
                    <button
                        type="button"
                        onClick={() => setMobileMenuOpen(!mobileMenuOpen)}
                        className="p-2 text-slate-700 dark:text-slate-200 hover:text-sky-600 lg:hidden rounded-full hover:bg-slate-100 dark:hover:bg-slate-800 cursor-pointer"
                    >
                        {mobileMenuOpen ? <X className="w-5 h-5" /> : <Menu className="w-5 h-5" />}
                    </button>
                </div>
            </div>

            {/* Mobile Drawer (Bondi Pathshala Style) */}
            {mobileMenuOpen && (
                <div className="lg:hidden mt-2 max-w-7xl mx-auto bg-white dark:bg-slate-900 rounded-3xl border border-slate-200 dark:border-slate-800 p-4 shadow-xl space-y-2 animate-in slide-in-from-top-2 duration-200">
                    {menuItems.map((item) => {
                        const itemLabel = getLocalizedText(item.label, item.label_en, language) || item.label;
                        const hasChildren = Boolean(item.children && item.children.length > 0);

                        return (
                            <div key={item.id} className="space-y-1">
                                {item.is_external || item.url.startsWith('http') ? (
                                    <a
                                        href={item.url}
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        onClick={() => setMobileMenuOpen(false)}
                                        className="flex items-center justify-between px-3.5 py-2.5 rounded-xl font-bold text-xs sm:text-sm text-slate-800 dark:text-slate-200 hover:bg-sky-50 dark:hover:bg-slate-800 hover:text-sky-600"
                                    >
                                        <div className="flex items-center gap-2">
                                            <Zap className="w-4 h-4 text-sky-600" />
                                            <span>{itemLabel}</span>
                                        </div>
                                        <ExternalLink className="w-3.5 h-3.5 text-slate-400" />
                                    </a>
                                ) : (
                                    <Link
                                        to={item.url}
                                        onClick={() => setMobileMenuOpen(false)}
                                        className="flex items-center justify-between px-3.5 py-2.5 rounded-xl font-bold text-xs sm:text-sm text-slate-800 dark:text-slate-200 hover:bg-sky-50 dark:hover:bg-slate-800 hover:text-sky-600"
                                    >
                                        <div className="flex items-center gap-2">
                                            {item.url === '/' ? (
                                                <Home className="w-4 h-4 text-sky-600" />
                                            ) : item.url.includes('course') ? (
                                                <GraduationCap className="w-4 h-4 text-sky-500" />
                                            ) : item.url.includes('contact') ? (
                                                <Users className="w-4 h-4 text-amber-500" />
                                            ) : (
                                                <Zap className="w-4 h-4 text-sky-600" />
                                            )}
                                            <span>{itemLabel}</span>
                                        </div>
                                        {item.highlight && (
                                            <span className="text-[10px] bg-amber-100 text-amber-700 px-2 py-0.5 rounded-full font-extrabold">NEW</span>
                                        )}
                                    </Link>
                                )}

                                {/* Sub-items if any */}
                                {hasChildren && (
                                    <div className="pl-6 space-y-1 border-l-2 border-sky-100 dark:border-slate-800 ml-4 my-1">
                                        {item.children!.map((sub) => {
                                            const subLabel = getLocalizedText(sub.label, sub.label_en, language) || sub.label;
                                            return sub.is_external || sub.url.startsWith('http') ? (
                                                <a
                                                    key={sub.id}
                                                    href={sub.url}
                                                    target="_blank"
                                                    rel="noopener noreferrer"
                                                    onClick={() => setMobileMenuOpen(false)}
                                                    className="flex items-center justify-between px-3 py-1.5 text-xs font-semibold text-slate-600 dark:text-slate-400 hover:text-sky-600"
                                                >
                                                    <span>• {subLabel}</span>
                                                    <ExternalLink className="w-3 h-3 text-slate-400" />
                                                </a>
                                            ) : (
                                                <Link
                                                    key={sub.id}
                                                    to={sub.url}
                                                    onClick={() => setMobileMenuOpen(false)}
                                                    className="block px-3 py-1.5 text-xs font-semibold text-slate-600 dark:text-slate-400 hover:text-sky-600"
                                                >
                                                    • {subLabel}
                                                </Link>
                                            );
                                        })}
                                    </div>
                                )}
                            </div>
                        );
                    })}

                    <div className="pt-3 border-t border-slate-100 dark:border-slate-800 flex items-center justify-between gap-3">
                        {user ? (
                            <div className="flex items-center gap-2 w-full">
                                <Link
                                    to={getDashboardPath()}
                                    onClick={() => setMobileMenuOpen(false)}
                                    className="flex-1 py-2.5 text-center font-bold text-white bg-gradient-to-r from-sky-500 via-sky-600 to-sky-700 hover:from-sky-600 hover:to-sky-800 rounded-full text-xs shadow-md shadow-sky-500/25 flex items-center justify-center gap-1.5 transition-colors"
                                >
                                    <Shield className="w-4 h-4" />
                                    <span>{user.role === 'admin' ? 'অ্যাডমিন প্যানেল' : `ড্যাশবোর্ড (${user.name.split(' ')[0]})`}</span>
                                </Link>
                                <button
                                    type="button"
                                    onClick={() => {
                                        setMobileMenuOpen(false);
                                        logout();
                                    }}
                                    className="p-2.5 text-rose-500 hover:text-rose-600 bg-rose-50 dark:bg-rose-950/40 hover:bg-rose-100 dark:hover:bg-rose-900/50 rounded-full transition-colors cursor-pointer"
                                    title="লগআউট"
                                >
                                    <LogOut className="w-4 h-4" />
                                </button>
                            </div>
                        ) : (
                            <div className="grid grid-cols-2 gap-2 w-full">
                                <Link
                                    to="/login"
                                    onClick={() => setMobileMenuOpen(false)}
                                    className="py-2.5 text-center font-bold text-white bg-sky-600 rounded-full text-xs shadow-sm"
                                >
                                    লগইন
                                </Link>
                                <Link
                                    to="/courses"
                                    onClick={() => setMobileMenuOpen(false)}
                                    className="py-2.5 text-center font-bold text-white bg-gradient-to-r from-orange-500 to-amber-500 rounded-full text-xs shadow-sm"
                                >
                                    এখনই শুরু করুন
                                </Link>
                            </div>
                        )}
                    </div>
                </div>
            )}

            {/* Quick Search Modal */}
            {searchModalOpen && (
                <div
                    className="fixed inset-0 z-50 flex items-start justify-center pt-16 sm:pt-20 px-4 bg-black/60 backdrop-blur-xs"
                    onClick={(e) => {
                        if (e.target === e.currentTarget) {
                            setSearchModalOpen(false);
                        }
                    }}
                >
                    <div className="bg-white dark:bg-slate-900 rounded-3xl max-w-lg w-full p-5 sm:p-6 shadow-2xl border border-slate-200 dark:border-slate-800 relative animate-in fade-in zoom-in-95 duration-150">
                        <div className="flex items-center justify-between pb-3 border-b border-slate-100 dark:border-slate-800">
                            <div className="flex items-center gap-2 font-bold text-slate-800 dark:text-white text-sm">
                                <Search className="w-4 h-4 text-sky-600" />
                                <span>কোর্স বা বিষয় খুঁজুন</span>
                            </div>
                            <button
                                type="button"
                                onClick={() => setSearchModalOpen(false)}
                                className="p-1 text-slate-400 hover:text-slate-600 dark:hover:text-slate-200 rounded-lg cursor-pointer"
                                aria-label="Close search"
                            >
                                <X className="w-5 h-5" />
                            </button>
                        </div>

                        <CourseSearchCard
                            searchValue={searchQuery}
                            onSearchChange={setSearchQuery}
                            activeYear={searchYear}
                            onYearChange={setSearchYear}
                            onSubmit={handleSearchSubmit}
                            autoFocus
                            placeholder="কোর্স খুঁজুন..."
                            className="mt-4 bg-transparent! border-0! shadow-none! p-0!"
                        >
                            {/* Live Suggestions as User Types or Selects Year */}
                            {(searchQuery.trim() !== '' || searchYear !== '') && (
                                <div className="mt-4 space-y-3">
                                    <div className="max-h-72 overflow-y-auto rounded-2xl border border-slate-200/80 dark:border-slate-800 bg-slate-50/70 dark:bg-slate-950/60 divide-y divide-slate-100 dark:divide-slate-800">
                                        {searchLoading ? (
                                            <div className="flex items-center justify-center gap-2 py-6 text-xs font-semibold text-slate-500 dark:text-slate-400">
                                                <Loader2 className="w-4 h-4 animate-spin text-[#e81140]" />
                                                <span>সামঞ্জস্যপূর্ণ কোর্স খোঁজা হচ্ছে...</span>
                                            </div>
                                        ) : searchResults.length > 0 ? (
                                            <>
                                                {searchResults.map((course) => {
                                                    const thumb = getImageUrl(course.thumbnail || (course as any).thumbnail_url);
                                                    const effectivePrice = course.sale_price !== null && course.sale_price !== undefined && Number(course.sale_price) < Number(course.price)
                                                        ? Number(course.sale_price)
                                                        : (course.effective_price ?? Number(course.price));
                                                    return (
                                                        <button
                                                            key={course.id}
                                                            type="button"
                                                            onClick={() => handleSelectSearchCourse(course.slug)}
                                                            className="w-full flex items-center gap-3 p-3 text-left hover:bg-white dark:hover:bg-slate-900 transition-colors cursor-pointer group"
                                                        >
                                                            <div className="w-16 h-10 rounded-lg bg-slate-200 dark:bg-slate-800 overflow-hidden shrink-0 flex items-center justify-center">
                                                                {thumb ? (
                                                                    <img src={thumb} alt={course.title} className="w-full h-full object-cover" />
                                                                ) : (
                                                                    <BookOpen className="w-4 h-4 text-slate-400" />
                                                                )}
                                                            </div>
                                                            <div className="min-w-0 flex-1">
                                                                <p className="text-xs sm:text-sm font-bold text-slate-800 dark:text-slate-100 truncate group-hover:text-[#e81140] transition-colors">
                                                                    {course.title}
                                                                </p>
                                                                <div className="flex items-center gap-2 text-[11px] text-slate-500 dark:text-slate-400 mt-0.5">
                                                                    {course.categories && course.categories.length > 0 && (
                                                                        <span className="truncate">{course.categories[0].name}</span>
                                                                    )}
                                                                    <span className="font-bold text-[#e81140]">
                                                                        {course.price === 0 ? 'ফ্রি' : formatBDT(effectivePrice)}
                                                                    </span>
                                                                </div>
                                                            </div>
                                                            <ChevronRight className="w-4 h-4 text-slate-400 group-hover:text-[#e81140] shrink-0" />
                                                        </button>
                                                    );
                                                })}
                                            </>
                                        ) : (
                                            <div className="py-6 text-center text-xs text-slate-500 dark:text-slate-400">
                                                কোনো কোর্স পাওয়া যায়নি
                                            </div>
                                        )}
                                    </div>

                                    {searchResults.length > 0 && (
                                        <button
                                            type="button"
                                            onClick={() => {
                                                const params = new URLSearchParams();
                                                if (searchQuery.trim()) params.set('search', searchQuery.trim());
                                                if (searchYear) params.set('year', searchYear);
                                                navigate(`/courses?${params.toString()}`);
                                                setSearchModalOpen(false);
                                                setSearchQuery('');
                                                setSearchYear('');
                                            }}
                                            className="w-full py-3 bg-sky-600 hover:bg-sky-700 text-white font-bold rounded-2xl text-xs sm:text-sm shadow-md transition-all cursor-pointer"
                                        >
                                            {searchTotal > searchResults.length
                                                ? `সব ${searchTotal}টি ফলাফল দেখুন`
                                                : 'সব ফলাফল দেখুন'}
                                        </button>
                                    )}
                                </div>
                            )}
                        </CourseSearchCard>
                    </div>
                </div>
            )}
        </header>

        {/* 10 MINUTE SCHOOL STYLE SUB-HEADER BANNER */}
        {shouldShowBanner && (
            <div
                style={{
                    backgroundColor: headerSettings?.banner_bg_color || '#8a0000',
                    color: headerSettings?.banner_text_color || '#ffffff',
                }}
                className="w-full relative shadow-xs overflow-hidden border-b border-black/10 z-40 transition-all duration-300"
            >
                {/* Mode 1: Image Banner */}
                {headerSettings?.banner_mode !== 'text' && headerSettings?.banner_image_url ? (
                    headerSettings.banner_link ? (
                        headerSettings.banner_link.startsWith('http') ? (
                            <a
                                href={headerSettings.banner_link}
                                target={headerSettings.banner_link_open_new_tab ? '_blank' : '_self'}
                                rel={headerSettings.banner_link_open_new_tab ? 'noopener noreferrer' : undefined}
                                className="block relative w-full h-[55px] sm:h-[70px] md:h-[80px] lg:h-[85px] group overflow-hidden"
                            >
                                <img
                                    src={headerSettings.banner_image_url}
                                    alt={headerSettings.banner_title || 'Promotional Banner'}
                                    className="w-full h-full object-cover sm:object-contain object-center mx-auto transition-transform duration-300 group-hover:scale-[1.008]"
                                />
                            </a>
                        ) : (
                            <Link
                                to={headerSettings.banner_link}
                                className="block relative w-full h-[55px] sm:h-[70px] md:h-[80px] lg:h-[85px] group overflow-hidden"
                            >
                                <img
                                    src={headerSettings.banner_image_url}
                                    alt={headerSettings.banner_title || 'Promotional Banner'}
                                    className="w-full h-full object-cover sm:object-contain object-center mx-auto transition-transform duration-300 group-hover:scale-[1.008]"
                                />
                            </Link>
                        )
                    ) : (
                        <div className="relative w-full h-[55px] sm:h-[70px] md:h-[80px] lg:h-[85px] overflow-hidden">
                            <img
                                src={headerSettings.banner_image_url}
                                alt={headerSettings.banner_title || 'Promotional Banner'}
                                className="w-full h-full object-cover sm:object-contain object-center mx-auto"
                            />
                        </div>
                    )
                ) : (
                    /* Mode 2: Custom Text & Background Color Banner */
                    <div className="py-2.5 sm:py-3 px-4 sm:px-6 lg:px-8">
                        <div className="max-w-7xl mx-auto flex items-center justify-between gap-3 text-xs sm:text-sm">
                            <div className="flex items-center gap-2.5 min-w-0 pr-6 sm:pr-0">
                                <span className="w-2.5 h-2.5 rounded-full bg-amber-400 animate-pulse shrink-0" />
                                <span className="font-extrabold truncate text-white">
                                    {headerSettings?.banner_title || 'নতুন ব্যাচে প্রথম ক্লাস একদম ফ্রি!'}
                                </span>
                                {headerSettings?.banner_subtitle && (
                                    <span className="hidden md:inline text-xs text-white/90 truncate font-medium">
                                        • {headerSettings.banner_subtitle}
                                    </span>
                                )}
                            </div>

                            <div className="flex items-center gap-2 shrink-0">
                                {headerSettings?.banner_btn_text && (
                                    headerSettings.banner_btn_link?.startsWith('http') ? (
                                        <a
                                            href={headerSettings.banner_btn_link}
                                            target={headerSettings.banner_link_open_new_tab ? '_blank' : '_self'}
                                            rel="noopener noreferrer"
                                            style={{
                                                backgroundColor: headerSettings.banner_btn_bg || '#e81140',
                                                color: headerSettings.banner_btn_text_color || '#ffffff',
                                            }}
                                            className="px-3 py-1 sm:px-4 sm:py-1.5 rounded-lg text-xs font-black shadow-xs hover:brightness-110 transition-all flex items-center gap-1"
                                        >
                                            <span>{headerSettings.banner_btn_text}</span>
                                            <ChevronRight className="w-3.5 h-3.5" />
                                        </a>
                                    ) : (
                                        <Link
                                            to={headerSettings.banner_btn_link || headerSettings.banner_link || '/courses'}
                                            style={{
                                                backgroundColor: headerSettings.banner_btn_bg || '#e81140',
                                                color: headerSettings.banner_btn_text_color || '#ffffff',
                                            }}
                                            className="px-3 py-1 sm:px-4 sm:py-1.5 rounded-lg text-xs font-black shadow-xs hover:brightness-110 transition-all flex items-center gap-1"
                                        >
                                            <span>{headerSettings.banner_btn_text}</span>
                                            <ChevronRight className="w-3.5 h-3.5" />
                                        </Link>
                                    )
                                )}

                                {headerSettings?.banner_secondary_text && (
                                    headerSettings.banner_secondary_link ? (
                                        <a
                                            href={headerSettings.banner_secondary_link}
                                            className="hidden lg:flex items-center gap-1 px-3 py-1.5 rounded-lg bg-rose-600/90 hover:bg-rose-600 text-white text-xs font-bold transition-colors shadow-xs"
                                        >
                                            <PhoneCall className="w-3.5 h-3.5" />
                                            <span>{headerSettings.banner_secondary_text}</span>
                                        </a>
                                    ) : (
                                        <span className="hidden lg:flex items-center gap-1 px-3 py-1.5 rounded-lg bg-white/15 text-white text-xs font-bold shadow-xs">
                                            <PhoneCall className="w-3.5 h-3.5" />
                                            <span>{headerSettings.banner_secondary_text}</span>
                                        </span>
                                    )
                                )}
                            </div>
                        </div>
                    </div>
                )}

                {/* Dismiss / Close 'X' Button */}
                {headerSettings?.banner_closeable !== false && (
                    <button
                        type="button"
                        onClick={(e) => {
                            e.preventDefault();
                            e.stopPropagation();
                            handleDismissBanner();
                        }}
                        className="absolute top-1/2 -translate-y-1/2 right-2 sm:right-4 w-6 h-6 rounded-full bg-black/40 hover:bg-black/75 text-white flex items-center justify-center transition-all cursor-pointer z-30 backdrop-blur-xs"
                        title="ব্যানার বন্ধ করুন"
                        aria-label="Close banner"
                    >
                        <X className="w-3.5 h-3.5" />
                    </button>
                )}
            </div>
        )}
    </div>
    );
};
