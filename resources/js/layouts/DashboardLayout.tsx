import React, { useState, useEffect } from 'react';
import { Link, useLocation, useNavigate, Outlet, Navigate } from 'react-router-dom';
import { useAuth } from '../context/AuthContext';
import { useLanguage } from '../context/LanguageContext';
import { useSettings } from '../context/SettingsContext';
import { ThemeSwitcher } from '../components/ui/ThemeSwitcher';
import { apiClient } from '../api/client';
import { AppNotification } from '../types';
import {
    LayoutDashboard,
    BookOpen,
    Users,
    ShoppingCart,
    BarChart3,
    MessageSquare,
    Settings,
    LogOut,
    Bell,
    Menu,
    X,
    ChevronRight,
    ChevronDown,
    MessageSquareText,
    Shield,
    GraduationCap,
    CheckCheck,
    ExternalLink,
    Image as ImageIcon,
    Layers,
    Palette,
    CreditCard,
    Bot,
    Zap,
    ClipboardList,
    Share2,
    Boxes,
    TicketPercent,
    Megaphone,
    Loader2,
    Trash2,
    KeyRound,
    PanelLeftClose,
    PanelLeftOpen
} from 'lucide-react';

export const DashboardLayout: React.FC = () => {
    const { user, logout, isLoading } = useAuth();
    const { t } = useLanguage();
    const { settings } = useSettings();
    const location = useLocation();
    const navigate = useNavigate();
    const [sidebarOpen, setSidebarOpen] = useState(false);
    const [sidebarCollapsed, setSidebarCollapsed] = useState(() => {
        try {
            return window.localStorage.getItem('edgenie_admin_sidebar_collapsed') === 'true';
        } catch {
            return false;
        }
    });
    const [logoError, setLogoError] = useState(false);

    const toggleSidebarCollapse = () => {
        setSidebarCollapsed((prev) => {
            const next = !prev;
            try {
                window.localStorage.setItem('edgenie_admin_sidebar_collapsed', String(next));
            } catch {}
            return next;
        });
    };
    const logoUrl = settings?.logo_url || settings?.header_settings?.logo_url;
    const [notifications, setNotifications] = useState<AppNotification[]>([]);
    const [unreadCount, setUnreadCount] = useState(0);
    const [notifDropdownOpen, setNotifDropdownOpen] = useState(false);
    const [expandedMenu, setExpandedMenu] = useState<string | null>(null);

    const toggleSubmenu = (path: string, e?: React.MouseEvent) => {
        if (e) {
            e.preventDefault();
            e.stopPropagation();
        }
        setExpandedMenu(prev => (prev === path ? null : path));
    };

    useEffect(() => {
        if (location.pathname.startsWith('/admin/settings')) {
            setExpandedMenu('/admin/settings');
        }
    }, [location.pathname]);

    useEffect(() => {
        if (!user) {
            return;
        }

        fetchNotifications();
        const interval = setInterval(fetchNotifications, 30000); // 30s polling
        return () => clearInterval(interval);
    }, [user]);

    const fetchNotifications = async () => {
        try {
            const { data } = await apiClient.get('/notifications');
            setNotifications(data.data || []);
            const unreadRes = await apiClient.get('/notifications/unread-count');
            setUnreadCount(unreadRes.data.unread_count || 0);
        } catch {
            // silent fail
        }
    };

    const markAllRead = async () => {
        try {
            await apiClient.post('/notifications/read-all');
            setUnreadCount(0);
            setNotifications(prev => prev.map(n => ({ ...n, read_at: new Date().toISOString() })));
        } catch {}
    };

    const handleNotifClick = async (notif: AppNotification) => {
        if (!notif.read_at) {
            try {
                await apiClient.post(`/notifications/${notif.id}/read`);
                setUnreadCount(prev => Math.max(0, prev - 1));
            } catch {}
        }
        setNotifDropdownOpen(false);
        if (notif.data.link) {
            navigate(notif.data.link);
        }
    };

    // If auth state is still resolving, show clean loading state
    if (isLoading) {
        return (
            <div className="min-h-screen bg-slate-900 flex flex-col items-center justify-center text-white space-y-3">
                <Loader2 className="w-10 h-10 animate-spin text-sky-500" />
                <p className="text-sm font-bold text-slate-300">অ্যাডমিন প্যানেল লোড হচ্ছে...</p>
            </div>
        );
    }

    // If not authenticated, redirect to login page immediately
    if (!user) {
        return <Navigate to="/login" replace state={{ from: location }} />;
    }

    const isStaffOrAdmin = user.role === 'admin' || Boolean(user.custom_role_id || user.custom_role);

    // Role-based protection: if student or teacher attempts to access /admin, redirect safely
    if (location.pathname.startsWith('/admin') && !isStaffOrAdmin) {
        if (user.role === 'teacher') return <Navigate to="/teacher" replace />;
        return <Navigate to="/student" replace />;
    }

    const userHasPermission = (permissionKey?: string): boolean => {
        if (!permissionKey) return true;
        if (user.role === 'admin') return true;
        const permissions: string[] = user.custom_role?.permissions || [];
        if (permissions.includes('*')) return true;
        if (permissions.includes(permissionKey)) return true;
        const prefix = permissionKey.split('.')[0];
        if (permissions.includes(`${prefix}.*`)) return true;
        return false;
    };

    // Navigation links per role
    const getNavLinks = () => {
        if (isStaffOrAdmin) {
            const adminRawLinks = [
                { title: t.sidebar.dashboard, path: '/admin', icon: LayoutDashboard },
                { title: t.sidebar.media, path: '/admin/media', icon: ImageIcon, permission: 'media.manage' },
                { 
                    title: t.sidebar.courses, 
                    path: '/admin/courses', 
                    icon: BookOpen,
                    permission: 'courses.view',
                    children: [
                        { title: t.sidebar.createCourse, path: '/admin/courses/create', permission: 'courses.create' },
                        { title: t.sidebar.courseManagement, path: '/admin/courses', permission: 'courses.view' },
                        { title: 'Add New Bundle', path: '/admin/bundles/create', permission: 'bundles.manage' },
                        { title: 'All Bundles', path: '/admin/bundles', permission: 'bundles.view' },
                        { title: t.sidebar.courseCategories, path: '/admin/courses/categories', permission: 'courses.categories' },
                        { title: 'Manual Enrollment', path: '/admin/courses/manual-enrollment', permission: 'courses.view' },
                        { title: 'Student', path: '/admin/courses/students', permission: 'courses.view' },
                        { title: 'Access Keys', path: '/admin/access-keys', permission: 'courses.view' },
                    ]
                },
                { 
                    title: 'Access Key', 
                    path: '/admin/access-keys', 
                    icon: KeyRound,
                    permission: 'courses.view' 
                },
                { 
                    title: 'NexPilot', 
                    path: '/admin/nexpilot', 
                    icon: Bot,
                    permission: 'nexpilot.manage',
                    children: [
                        { title: 'New Pilot', path: '/admin/nexpilot/new', permission: 'nexpilot.manage' },
                        { title: 'All Pilots', path: '/admin/nexpilot', permission: 'nexpilot.manage' },
                    ]
                },
                { 
                    title: 'AI', 
                    path: '/admin/ai', 
                    icon: Zap,
                    permission: 'ai.manage',
                    children: [
                        { title: 'AI Configuration', path: '/admin/ai/configuration', permission: 'ai.manage' },
                    ]
                },
                { 
                    title: t.sidebar.examManagement || 'Exam Management', 
                    path: '/admin/exams', 
                    icon: ClipboardList,
                    permission: 'exams.view',
                    children: [
                        { title: t.sidebar.createExam || 'Create New Exam', path: '/admin/exams/create', permission: 'exams.create' },
                        { title: t.sidebar.allExams || 'All Exams', path: '/admin/exams', permission: 'exams.view' },
                        { title: 'Config', path: '/admin/exams/config', permission: 'exams.edit' },
                    ]
                },
                { title: t.sidebar.pages || 'Pages', path: '/admin/pages', icon: Layers, permission: 'pages.manage' },
                { 
                    title: t.sidebar.appearance, 
                    path: '/admin/appearance', 
                    icon: Palette,
                    permission: 'appearance.manage',
                    children: [
                        { title: t.sidebar.appearanceGeneral || 'General', path: '/admin/appearance/general', permission: 'appearance.manage' },
                        { title: t.sidebar.headerBuilder, path: '/admin/appearance/header', permission: 'appearance.manage' },
                        { title: t.sidebar.footerBuilder, path: '/admin/appearance/footer', permission: 'appearance.manage' },
                        { title: 'Success Showcase', path: '/admin/appearance/showcase', permission: 'appearance.manage' },
                    ]
                },
                { title: t.sidebar.orders, path: '/admin/orders', icon: ShoppingCart, permission: 'orders.view' },
                { 
                    title: 'Marketing', 
                    path: '/admin/marketing', 
                    icon: TicketPercent,
                    permission: 'marketing.coupons',
                    children: [
                        { title: 'Coupon Generator', path: '/admin/marketing/coupons/create', permission: 'marketing.coupons' },
                        { title: 'All Coupons', path: '/admin/marketing/coupons', permission: 'marketing.coupons' },
                    ]
                },
                { 
                    title: 'Announcement', 
                    path: '/admin/announcements', 
                    icon: Megaphone,
                    permission: 'announcements.manage',
                    children: [
                        { title: 'Notify Student', path: '/admin/announcements/notify', permission: 'announcements.manage' },
                    ]
                },
                { 
                    title: 'Affiliate', 
                    path: '/admin/affiliate', 
                    icon: Share2,
                    permission: 'marketing.affiliates',
                    children: [
                        { title: 'General Settings', path: '/admin/affiliate/settings', permission: 'marketing.affiliates' },
                        { title: 'Course Commissions', path: '/admin/affiliate/courses', permission: 'marketing.affiliates' },
                        { title: 'Affiliates & Payouts', path: '/admin/affiliate/members', permission: 'marketing.affiliates' },
                    ]
                },
                { 
                    title: t.sidebar.payments, 
                    path: '/admin/payments', 
                    icon: CreditCard,
                    permission: 'payments.manual',
                    children: [
                        { title: t.sidebar.manualPayment, path: '/admin/payments/manual', permission: 'payments.manual' },
                        { title: (t.sidebar as any).bkashIntegration || 'bKash Integration', path: '/admin/payments/bkash', permission: 'payments.bkash' },
                        { title: (t.sidebar as any).sslcommerzIntegration || 'SSLCommerz Integration', path: '/admin/payments/sslcommerz', permission: 'payments.sslcommerz' },
                    ]
                },
                { title: t.sidebar.analytics, path: '/admin/analytics', icon: BarChart3, permission: 'analytics.view' },
                { 
                    title: t.sidebar.sms, 
                    path: '/admin/sms', 
                    icon: MessageSquareText,
                    permission: 'sms.settings',
                    children: [
                        { title: t.sidebar.smsConfig, path: '/admin/sms', permission: 'sms.settings' },
                        { title: 'Auto SMS Push', path: '/admin/sms/auto-push', permission: 'sms.send' },
                    ]
                },
                { 
                    title: t.sidebar.users || 'Users', 
                    path: '/admin/users', 
                    icon: Users,
                    permission: 'users.view',
                    children: [
                        { title: 'Create New User', path: '/admin/users/create', permission: 'users.create' },
                        { title: 'All Users', path: '/admin/users', permission: 'users.view' },
                        { title: 'Custom Roles', path: '/admin/users/roles', permission: 'roles.manage' },
                    ]
                },
                {
                    title: t.sidebar.settings,
                    path: '/admin/settings',
                    icon: Settings,
                    permission: 'settings.manage',
                    children: [
                        { title: 'General & Player', path: '/admin/settings', permission: 'settings.manage' },
                        { title: 'Backup', path: '/admin/settings/backup', permission: 'settings.manage' },
                    ]
                },
                { title: 'Trash', path: '/admin/trash', icon: Trash2, permission: 'courses.view' },
                { title: 'My Profile', path: '/admin/profile', icon: Users },
            ];

            if (user.role === 'admin') {
                return adminRawLinks;
            }

            // Custom Role user: filter based on permissions
            return adminRawLinks
                .map(item => {
                    if (item.children) {
                        const filteredChildren = item.children.filter(child => userHasPermission((child as any).permission));
                        const canAccess = userHasPermission((item as any).permission) || filteredChildren.length > 0;
                        if (!canAccess) return null;
                        return {
                            ...item,
                            children: filteredChildren,
                        };
                    }
                    return userHasPermission((item as any).permission) ? item : null;
                })
                .filter(Boolean) as typeof adminRawLinks;
        }
        if (user.role === 'teacher') {
            return [
                { title: t.sidebar.dashboard, path: '/teacher', icon: LayoutDashboard },
                { title: t.sidebar.myCourses, path: '/teacher/courses', icon: BookOpen },
                { 
                    title: t.sidebar.examManagement || 'Exam Management', 
                    path: '/teacher/exams', 
                    icon: ClipboardList,
                    children: [
                        { title: t.sidebar.createExam || 'Create New Exam', path: '/teacher/exams/create' },
                        { title: t.sidebar.allExams || 'All Exams', path: '/teacher/exams' },
                        { title: 'Config', path: '/teacher/exams/config' },
                    ]
                },
                { 
                    title: 'Announcement', 
                    path: '/teacher/announcements', 
                    icon: Megaphone,
                    children: [
                        { title: 'Notify Student', path: '/teacher/announcements/notify' },
                    ]
                },
                { title: t.sidebar.studentQuestions, path: '/teacher/questions', icon: MessageSquare },
                { title: 'My Profile', path: '/teacher/profile', icon: Users },
            ];
        }
        // Student
        return [
            { title: t.sidebar.dashboard, path: '/student', icon: LayoutDashboard },
            { title: t.sidebar.myCourses, path: '/student/my-courses', icon: BookOpen },
            { title: 'My Exams', path: '/student/exams', icon: ClipboardList },
            { title: t.sidebar.myOrders, path: '/student/orders', icon: ShoppingCart },
            { title: 'Affiliate Program', path: '/student/affiliate', icon: Share2 },
        ];
    };

    const navLinks = getNavLinks();

    return (
        <div className="min-h-screen bg-slate-50 dark:bg-slate-950 text-slate-900 dark:text-slate-100 flex transition-colors duration-150">
            {/* Desktop Left Sidebar */}
            <aside
                className={`hidden lg:flex flex-col ${
                    sidebarCollapsed ? 'w-[72px]' : 'w-72'
                } bg-[#0C0E14] border-r border-white/10 text-slate-300 select-none shrink-0 transition-[width] duration-200 ease-in-out`}
            >
                <div className={`h-20 ${sidebarCollapsed ? 'px-2 justify-center' : 'px-5 justify-between'} flex items-center gap-2 border-b border-white/10`}>
                    {!sidebarCollapsed && (
                        <Link to={user.role === 'admin' ? '/admin' : user.role === 'teacher' ? '/teacher' : '/student'} className="flex items-center gap-3 min-w-0" title={settings?.site_name || 'EdGenie'}>
                            {logoUrl && !logoError ? (
                                <img
                                    src={logoUrl}
                                    alt={settings?.site_name || 'EdGenie'}
                                    className="h-10 w-auto max-w-[165px] object-contain"
                                    onError={() => setLogoError(true)}
                                />
                            ) : (
                                <>
                                    <div className="w-10 h-10 rounded-xl bg-gradient-to-tr from-[#e81140] to-[#c70d36] flex items-center justify-center text-white shadow-md shadow-[#e81140]/30 shrink-0">
                                        <BookOpen className="w-5 h-5" />
                                    </div>
                                    <div>
                                        <span className="text-xl font-black text-white tracking-tight">
                                            {settings?.site_name ? settings.site_name.split(' ')[0] : 'EdGenie'}
                                        </span>
                                        <span className="block text-[10px] font-bold text-[#ff5d88] uppercase tracking-widest -mt-1">
                                            {user.custom_role ? user.custom_role.name : user.role === 'admin' ? t.nav.adminPanel : user.role === 'teacher' ? t.nav.instructorPortal : t.nav.studentHub}
                                        </span>
                                    </div>
                                </>
                            )}
                        </Link>
                    )}

                    <button
                        type="button"
                        onClick={toggleSidebarCollapse}
                        title={sidebarCollapsed ? 'মেনু বড় করুন' : 'মেনু ছোট করুন'}
                        aria-label={sidebarCollapsed ? 'Expand sidebar' : 'Collapse sidebar'}
                        className="p-2 rounded-xl text-slate-400 hover:text-white hover:bg-slate-800/80 transition-colors cursor-pointer shrink-0"
                    >
                        {sidebarCollapsed ? (
                            <PanelLeftOpen className="w-5 h-5" />
                        ) : (
                            <PanelLeftClose className="w-5 h-5" />
                        )}
                    </button>
                </div>

                <div className={`flex-1 ${sidebarCollapsed ? 'px-2' : 'px-4'} py-6 space-y-1.5 overflow-y-auto overflow-x-hidden`}>
                    {navLinks.map((item) => {
                        const Icon = item.icon;
                        const hasChildren = Boolean(item.children && item.children.length > 0);
                        const isChildActive = hasChildren && (
                            item.children?.some(c => location.pathname === c.path || (c.path === '/admin/bundles' && location.pathname.startsWith('/admin/bundles'))) ||
                            (item.path !== '/admin' && location.pathname.startsWith(item.path))
                        );
                        const isActive = (!hasChildren && (location.pathname === item.path || 
                            (item.path !== '/admin' && item.path !== '/teacher' && item.path !== '/student' && location.pathname.startsWith(item.path)))) || isChildActive;
                        const isExpanded = !sidebarCollapsed && expandedMenu === item.path;

                        return (
                            <div key={item.path} className="space-y-1">
                                {hasChildren ? (
                                    <button
                                        type="button"
                                        title={sidebarCollapsed ? item.title : undefined}
                                        onClick={() => {
                                            if (sidebarCollapsed) {
                                                setSidebarCollapsed(false);
                                                try {
                                                    window.localStorage.setItem('edgenie_admin_sidebar_collapsed', 'false');
                                                } catch {}
                                                setExpandedMenu(item.path);
                                            } else {
                                                toggleSubmenu(item.path);
                                            }
                                        }}
                                        className={`w-full flex items-center ${sidebarCollapsed ? 'justify-center px-0' : 'justify-between px-4'} py-3 rounded-xl font-semibold text-sm transition-all cursor-pointer ${
                                            isActive
                                                ? 'bg-slate-800/80 text-sky-400'
                                                : 'text-slate-400 hover:text-white hover:bg-slate-800/60'
                                        }`}
                                    >
                                        <div className="flex items-center gap-3 min-w-0">
                                            <Icon className="w-5 h-5 shrink-0" />
                                            {!sidebarCollapsed && <span className="truncate">{item.title}</span>}
                                        </div>
                                        {!sidebarCollapsed && (
                                            <div
                                                onClick={(e) => {
                                                    e.stopPropagation();
                                                    toggleSubmenu(item.path);
                                                }}
                                                className="p-1 rounded-lg hover:bg-slate-700/50 transition-colors"
                                                title={isExpanded ? 'সংকোচন করুন' : 'প্রসারিত করুন'}
                                            >
                                                {isExpanded ? (
                                                    <ChevronDown className="w-4 h-4 opacity-80 transition-transform duration-200" />
                                                ) : (
                                                    <ChevronRight className="w-4 h-4 opacity-50 transition-transform duration-200" />
                                                )}
                                            </div>
                                        )}
                                    </button>
                                ) : (
                                    <Link
                                        to={item.path}
                                        title={sidebarCollapsed ? item.title : undefined}
                                        className={`flex items-center ${sidebarCollapsed ? 'justify-center px-0' : 'justify-between px-4'} py-3 rounded-xl font-semibold text-sm transition-all ${
                                            isActive
                                                ? 'bg-sky-600 text-white shadow-md shadow-sky-600/30'
                                                : 'text-slate-400 hover:text-white hover:bg-slate-800/60'
                                        }`}
                                    >
                                        <div className="flex items-center gap-3 min-w-0">
                                            <Icon className="w-5 h-5 shrink-0" />
                                            {!sidebarCollapsed && <span className="truncate">{item.title}</span>}
                                        </div>
                                        {!sidebarCollapsed && isActive && <ChevronRight className="w-4 h-4 opacity-70" />}
                                    </Link>
                                )}

                                {hasChildren && isExpanded && (
                                    <div className="pl-6 pt-1 space-y-1 animate-in fade-in slide-in-from-top-1 duration-200">
                                        {item.children?.map(child => {
                                            const isSelected = location.pathname === child.path || (
                                                child.path === '/admin/courses' && 
                                                location.pathname.startsWith('/admin/courses') && 
                                                location.pathname !== '/admin/courses/create' && 
                                                location.pathname !== '/admin/courses/categories' &&
                                                location.pathname !== '/admin/courses/manual-enrollment' &&
                                                location.pathname !== '/admin/courses/students'
                                            ) || (
                                                child.path === '/admin/bundles' &&
                                                location.pathname.startsWith('/admin/bundles') &&
                                                location.pathname !== '/admin/bundles/create'
                                            );
                                            return (
                                                <Link
                                                    key={child.path}
                                                    to={child.path}
                                                    className={`flex items-center gap-2.5 px-3 py-2 rounded-xl text-xs font-semibold transition-all ${
                                                        isSelected
                                                            ? 'bg-sky-600 text-white shadow-sm'
                                                            : 'text-slate-400 hover:text-white hover:bg-slate-800/50'
                                                    }`}
                                                >
                                                    <span className={`w-1.5 h-1.5 rounded-full ${isSelected ? 'bg-white' : 'bg-slate-500'}`} />
                                                    <span>{child.title}</span>
                                                </Link>
                                            );
                                        })}
                                    </div>
                                )}
                            </div>
                        );
                    })}
                </div>

                {/* Bottom User Box */}
                <div className={`${sidebarCollapsed ? 'p-2.5' : 'p-4'} border-t border-white/10 bg-black/30`}>
                    <div className={`flex ${sidebarCollapsed ? 'flex-col items-center gap-2' : 'items-center justify-between'}`}>
                        <div className={`flex items-center gap-3 ${sidebarCollapsed ? '' : 'truncate'}`}>
                            <div
                                title={sidebarCollapsed ? user.name : undefined}
                                className="w-10 h-10 rounded-xl bg-[#e81140]/20 text-[#ff5d88] font-bold flex items-center justify-center text-sm border border-[#e81140]/30 shrink-0"
                            >
                                {user.name.charAt(0)}
                            </div>
                            {!sidebarCollapsed && (
                                <div className="truncate">
                                    <div className="text-sm font-bold text-white truncate">{user.name}</div>
                                    <div className="text-xs text-slate-400 capitalize flex items-center gap-1">
                                        {user.custom_role ? (
                                            <>
                                                <Shield className="w-3 h-3 text-[#ff5d88]" />
                                                <span>{user.custom_role.name}</span>
                                            </>
                                        ) : user.role === 'admin' ? (
                                            <>
                                                <Shield className="w-3 h-3 text-[#e81140]" />
                                                <span>Admin</span>
                                            </>
                                        ) : (
                                            <>
                                                <GraduationCap className="w-3 h-3 text-[#ff5d88]" />
                                                <span>{user.role}</span>
                                            </>
                                        )}
                                    </div>
                                </div>
                            )}
                        </div>
                        <button
                            onClick={logout}
                            title={t.sidebar.logout}
                            className="p-2 text-slate-400 hover:text-rose-400 hover:bg-rose-500/10 rounded-xl transition-colors cursor-pointer"
                        >
                            <LogOut className="w-5 h-5" />
                        </button>
                    </div>
                </div>
            </aside>

            {/* Main Content Area */}
            <div className="flex-1 flex flex-col min-w-0">
                {/* Topbar */}
                <header className="h-20 bg-white dark:bg-slate-900 border-b border-slate-200/80 dark:border-slate-800 px-4 sm:px-8 flex items-center justify-between sticky top-0 z-30 shadow-2xs transition-colors duration-150">
                    <div className="flex items-center gap-3">
                        <button
                            onClick={() => setSidebarOpen(true)}
                            className="lg:hidden p-2 text-slate-600 dark:text-slate-300 hover:text-slate-900 dark:hover:text-white rounded-xl hover:bg-slate-100 dark:hover:bg-slate-800"
                        >
                            <Menu className="w-6 h-6" />
                        </button>
                        <h1 className="text-xl sm:text-2xl font-bold text-slate-800 dark:text-slate-100 tracking-tight">
                            {user.custom_role ? `${user.custom_role.name} Control Panel` : user.role === 'admin' ? 'Admin Control Center' : user.role === 'teacher' ? 'Instructor Dashboard' : 'Student Dashboard'}
                        </h1>
                    </div>

                    <div className="flex items-center gap-2 sm:gap-3">
                        <Link
                            to="/"
                            target="_blank"
                            className="hidden md:flex items-center gap-1.5 text-xs font-bold text-slate-500 dark:text-slate-400 hover:text-sky-600 dark:hover:text-sky-400 px-3 py-2 rounded-xl hover:bg-slate-100 dark:hover:bg-slate-800 transition-colors"
                        >
                            <span>Main Website</span>
                            <ExternalLink className="w-3.5 h-3.5" />
                        </Link>

                        {/* Notification Bell */}
                        <div className="relative">
                            <button
                                onClick={() => setNotifDropdownOpen(!notifDropdownOpen)}
                                className="relative p-2.5 text-slate-600 dark:text-slate-300 hover:text-slate-900 dark:hover:text-white hover:bg-slate-100 dark:hover:bg-slate-800 rounded-xl transition-colors"
                            >
                                <Bell className="w-5 h-5" />
                                {unreadCount > 0 && (
                                    <span className="absolute top-1.5 right-1.5 w-5 h-5 bg-rose-500 text-white text-[10px] font-extrabold rounded-full flex items-center justify-center animate-pulse">
                                        {unreadCount > 9 ? '9+' : unreadCount}
                                    </span>
                                )}
                            </button>

                            {notifDropdownOpen && (
                                <div 
                                    className="absolute right-0 mt-2 w-80 sm:w-96 bg-white dark:bg-slate-900 rounded-2xl shadow-2xl border border-slate-100 dark:border-slate-800 py-2 z-50 animate-in fade-in slide-in-from-top-2 duration-150"
                                    onMouseLeave={() => setNotifDropdownOpen(false)}
                                >
                                    <div className="px-4 py-2.5 border-b border-slate-100 dark:border-slate-800 flex items-center justify-between">
                                        <div className="flex items-center gap-2">
                                            <h4 className="font-bold text-slate-800 dark:text-slate-100 text-sm">Notifications</h4>
                                            {unreadCount > 0 && (
                                                <span className="px-2 py-0.5 text-[10px] font-bold bg-sky-100 dark:bg-sky-950 text-sky-700 dark:text-sky-300 rounded-full">
                                                    {unreadCount} New
                                                </span>
                                            )}
                                        </div>
                                        {unreadCount > 0 && (
                                            <button
                                                onClick={markAllRead}
                                                className="text-xs font-semibold text-sky-600 dark:text-sky-400 hover:text-sky-700 flex items-center gap-1 cursor-pointer"
                                            >
                                                <CheckCheck className="w-3.5 h-3.5" />
                                                Mark all as read
                                            </button>
                                        )}
                                    </div>

                                    <div className="max-h-80 overflow-y-auto divide-y divide-slate-50 dark:divide-slate-800/80">
                                        {notifications.length === 0 ? (
                                            <div className="p-6 text-center text-sm text-slate-400">
                                                No new notifications.
                                            </div>
                                        ) : (
                                            notifications.map((n) => (
                                                <div
                                                    key={n.id}
                                                    onClick={() => handleNotifClick(n)}
                                                    className={`p-3.5 hover:bg-slate-50 dark:hover:bg-slate-800/60 cursor-pointer transition-colors ${
                                                        !n.read_at ? 'bg-sky-50/40 dark:bg-sky-950/40 font-medium' : ''
                                                    }`}
                                                >
                                                    <div className="text-xs font-bold text-slate-800 dark:text-slate-100 mb-0.5">
                                                        {n.data.title || 'Notice'}
                                                    </div>
                                                    <div className="text-xs text-slate-600 dark:text-slate-300 leading-snug">
                                                        {n.data.message}
                                                    </div>
                                                    <div className="text-[10px] text-slate-400 mt-1">
                                                        {new Date(n.created_at).toLocaleTimeString('en-US', { hour: '2-digit', minute: '2-digit' })}
                                                    </div>
                                                </div>
                                            ))
                                        )}
                                    </div>
                                </div>
                            )}
                        </div>

                        {/* Theme Switcher in Dashboard Topbar */}
                        <ThemeSwitcher variant="pill" className="hidden sm:inline-flex" />
                        <ThemeSwitcher variant="compact" className="sm:hidden" />

                        {/* Topbar User Avatar */}
                        <Link
                            to={user.role === 'teacher' ? '/teacher/profile' : '/admin/profile'}
                            className="flex items-center gap-3 pl-2 border-l border-slate-200 dark:border-slate-800 group cursor-pointer"
                            title="প্রোফাইল ও ছবি পরিবর্তন"
                        >
                            {user.photo_url || user.avatar_url ? (
                                <img
                                    src={user.photo_url || user.avatar_url || ''}
                                    alt={user.name}
                                    className="w-10 h-10 rounded-xl object-cover shadow-xs border border-slate-200 dark:border-slate-700 group-hover:ring-2 group-hover:ring-sky-500/40 transition-all"
                                />
                            ) : (
                                <div className="w-10 h-10 rounded-xl bg-slate-900 dark:bg-slate-800 text-white font-bold flex items-center justify-center text-sm shadow-xs border border-transparent dark:border-slate-700 group-hover:bg-sky-600 transition-colors">
                                    {user.name.charAt(0)}
                                </div>
                            )}
                            <div className="hidden sm:block text-left">
                                <div className="text-sm font-bold text-slate-800 dark:text-slate-100 leading-tight group-hover:text-sky-600 dark:group-hover:text-sky-400 transition-colors">{user.name}</div>
                                <div className="text-xs text-slate-500 dark:text-slate-400 capitalize">{user.role}</div>
                            </div>
                        </Link>
                    </div>
                </header>

                {/* Dashboard Page Outlet */}
                <main className="flex-1 p-4 sm:p-8 overflow-y-auto">
                    <Outlet />
                </main>
            </div>

            {/* Mobile Sidebar Drawer */}
            {sidebarOpen && (
                <div className="fixed inset-0 z-50 lg:hidden flex">
                    <div 
                        className="fixed inset-0 bg-slate-900/60 backdrop-blur-xs animate-in fade-in"
                        onClick={() => setSidebarOpen(false)}
                    />
                    <div className="relative w-72 max-w-[80%] bg-[#0C0E14] text-slate-300 flex flex-col h-full shadow-2xl animate-in slide-in-from-left duration-200">
                        <div className="h-20 px-6 flex items-center justify-between border-b border-white/10">
                            <Link to={user.role === 'admin' ? '/admin' : user.role === 'teacher' ? '/teacher' : '/student'} className="flex items-center gap-3">
                                {logoUrl && !logoError ? (
                                    <img
                                        src={logoUrl}
                                        alt={settings?.site_name || 'EdGenie'}
                                        className="h-9 w-auto max-w-[150px] object-contain"
                                        onError={() => setLogoError(true)}
                                    />
                                ) : (
                                    <span className="text-xl font-black text-white">{settings?.site_name || 'EdGenie'}</span>
                                )}
                            </Link>
                            <div className="flex items-center gap-2">
                                <ThemeSwitcher variant="compact" />
                                <button
                                    onClick={() => setSidebarOpen(false)}
                                    className="p-2 text-slate-400 hover:text-white rounded-lg cursor-pointer"
                                >
                                    <X className="w-5 h-5" />
                                </button>
                            </div>
                        </div>
                        <div className="flex-1 px-4 py-6 space-y-1.5 overflow-y-auto">
                            {navLinks.map((item) => {
                                const Icon = item.icon;
                                const hasChildren = Boolean(item.children && item.children.length > 0);
                                const isChildActive = hasChildren && (
                                    item.children?.some(c => location.pathname === c.path || (c.path === '/admin/bundles' && location.pathname.startsWith('/admin/bundles'))) ||
                                    (item.path !== '/admin' && location.pathname.startsWith(item.path))
                                );
                                const isExpanded = expandedMenu === item.path;

                                return (
                                    <div key={item.path} className="space-y-1">
                                        {hasChildren ? (
                                            <>
                                                <button
                                                    type="button"
                                                    onClick={() => toggleSubmenu(item.path)}
                                                    className="w-full flex items-center justify-between px-4 py-3 rounded-xl font-semibold text-sm text-slate-400 hover:text-white hover:bg-slate-800 cursor-pointer"
                                                >
                                                    <div className="flex items-center gap-3">
                                                        <Icon className="w-5 h-5" />
                                                        <span>{item.title}</span>
                                                    </div>
                                                    <div
                                                        onClick={(e) => {
                                                            e.stopPropagation();
                                                            toggleSubmenu(item.path);
                                                        }}
                                                        className="p-1 rounded-lg hover:bg-slate-700/50 transition-colors"
                                                        title={isExpanded ? 'সংকোচন করুন' : 'প্রসারিত করুন'}
                                                    >
                                                        {isExpanded ? (
                                                            <ChevronDown className="w-4 h-4 opacity-80" />
                                                        ) : (
                                                            <ChevronRight className="w-4 h-4 opacity-50" />
                                                        )}
                                                    </div>
                                                </button>
                                                {isExpanded && (
                                                    <div className="pl-6 pt-1 space-y-1 animate-in fade-in slide-in-from-top-1 duration-200">
                                                        {item.children?.map(child => {
                                                            const isSelected = location.pathname === child.path || (
                                                                child.path === '/admin/courses' && 
                                                                location.pathname.startsWith('/admin/courses') && 
                                                                location.pathname !== '/admin/courses/create' && 
                                                                location.pathname !== '/admin/courses/categories' &&
                                                                location.pathname !== '/admin/courses/manual-enrollment' &&
                                                                location.pathname !== '/admin/courses/students'
                                                            ) || (
                                                                child.path === '/admin/bundles' &&
                                                                location.pathname.startsWith('/admin/bundles') &&
                                                                location.pathname !== '/admin/bundles/create'
                                                            );
                                                            return (
                                                                <Link
                                                                    key={child.path}
                                                                    to={child.path}
                                                                    onClick={() => setSidebarOpen(false)}
                                                                    className={`flex items-center gap-2.5 px-3 py-2 rounded-xl text-xs font-semibold ${
                                                                        isSelected
                                                                            ? 'bg-sky-600 text-white'
                                                                            : 'text-slate-400 hover:text-white hover:bg-slate-800/50'
                                                                    }`}
                                                                >
                                                                    <span className="w-1.5 h-1.5 rounded-full bg-current opacity-70" />
                                                                    <span>{child.title}</span>
                                                                </Link>
                                                            );
                                                        })}
                                                    </div>
                                                )}
                                            </>
                                        ) : (
                                            <Link
                                                to={item.path}
                                                onClick={() => setSidebarOpen(false)}
                                                className={`flex items-center gap-3 px-4 py-3 rounded-xl font-semibold text-sm ${
                                                    location.pathname === item.path
                                                        ? 'bg-sky-600 text-white'
                                                        : 'text-slate-400 hover:text-white hover:bg-slate-800'
                                                }`}
                                            >
                                                <Icon className="w-5 h-5" />
                                                <span>{item.title}</span>
                                            </Link>
                                        )}
                                    </div>
                                );
                            })}
                        </div>
                        <div className="p-4 border-t border-slate-800">
                            <button
                                onClick={() => {
                                    setSidebarOpen(false);
                                    logout();
                                }}
                                className="w-full flex items-center gap-3 px-4 py-3 font-semibold text-sm text-rose-400 hover:bg-rose-500/10 rounded-xl"
                            >
                                <LogOut className="w-5 h-5" />
                                <span>Logout</span>
                            </button>
                        </div>
                    </div>
                </div>
            )}
        </div>
    );
};
