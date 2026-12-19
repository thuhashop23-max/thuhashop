import React, { Suspense, lazy } from 'react';
import { Routes, Route, Navigate } from 'react-router-dom';
import { PublicLayout } from '../layouts/PublicLayout';
import { HomePage } from '../pages/public/HomePage';
import { isDynamicImportError, reloadOnceForStaleChunk } from '../components/shared/AppErrorBoundary';

const lazyNamed = <T extends React.ComponentType<any>>(
    loader: () => Promise<Record<string, any>>,
    exportName: string
) =>
    lazy(() =>
        loader()
            .then((m) => ({ default: m[exportName] as T }))
            .catch((err) => {
                if (isDynamicImportError(err)) {
                    reloadOnceForStaleChunk();
                }
                throw err;
            })
    );

// Layouts (lazy-loaded only when entering dashboards)
const DashboardLayout = lazyNamed(() => import('../layouts/DashboardLayout'), 'DashboardLayout');
const StudentDashboardLayout = lazyNamed(() => import('../layouts/StudentDashboardLayout'), 'StudentDashboardLayout');

// Public pages (secondary routes lazy-loaded)
const CoursesPage = lazyNamed(() => import('../pages/public/CoursesPage'), 'CoursesPage');
const CourseDetailsPage = lazyNamed(() => import('../pages/public/CourseDetailsPage'), 'CourseDetailsPage');
const LoginPage = lazyNamed(() => import('../pages/public/LoginPage'), 'LoginPage');
const RegisterPage = lazyNamed(() => import('../pages/public/RegisterPage'), 'RegisterPage');
const ForgotPasswordPage = lazyNamed(() => import('../pages/public/ForgotPasswordPage'), 'ForgotPasswordPage');
const CheckoutPage = lazyNamed(() => import('../pages/public/CheckoutPage'), 'CheckoutPage');
const OrderStatusPage = lazyNamed(() => import('../pages/public/OrderStatusPage'), 'OrderStatusPage');
const TeacherProfilePage = lazyNamed(() => import('../pages/public/TeacherProfilePage'), 'TeacherProfilePage');
const SuccessStoriesPage = lazyNamed(() => import('../pages/public/SuccessStoriesPage'), 'SuccessStoriesPage');
const CustomPageView = lazyNamed(() => import('../pages/public/CustomPageView'), 'CustomPageView');
const NotFoundPage = lazyNamed(() => import('../pages/public/NotFoundPage'), 'NotFoundPage');

// Admin pages
const AdminDashboardPage = lazyNamed(() => import('../pages/admin/AdminDashboardPage'), 'AdminDashboardPage');
const AdminCoursesPage = lazyNamed(() => import('../pages/admin/AdminCoursesPage'), 'AdminCoursesPage');
const AdminCourseEditPage = lazyNamed(() => import('../pages/admin/AdminCourseEditPage'), 'AdminCourseEditPage');
const AdminCourseBuilderPage = lazyNamed(() => import('../pages/admin/AdminCourseBuilderPage'), 'AdminCourseBuilderPage');
const AdminManualEnrollmentPage = lazyNamed(() => import('../pages/admin/AdminManualEnrollmentPage'), 'AdminManualEnrollmentPage');
const AdminCourseStudentsPage = lazyNamed(() => import('../pages/admin/AdminCourseStudentsPage'), 'AdminCourseStudentsPage');
const AdminAccessKeysPage = lazyNamed(() => import('../pages/admin/AdminAccessKeysPage'), 'AdminAccessKeysPage');
const AdminUsersPage = lazyNamed(() => import('../pages/admin/AdminUsersPage'), 'AdminUsersPage');
const AdminUserCreatePage = lazyNamed(() => import('../pages/admin/AdminUserCreatePage'), 'AdminUserCreatePage');
const AdminRolesPage = lazyNamed(() => import('../pages/admin/roles/AdminRolesPage'), 'AdminRolesPage');
const AdminOrdersPage = lazyNamed(() => import('../pages/admin/AdminOrdersPage'), 'AdminOrdersPage');
const AdminAnalyticsPage = lazyNamed(() => import('../pages/admin/AdminAnalyticsPage'), 'AdminAnalyticsPage');
const AdminSmsPage = lazyNamed(() => import('../pages/admin/AdminSmsPage'), 'AdminSmsPage');
const AdminAutoSmsPushPage = lazyNamed(() => import('../pages/admin/AdminAutoSmsPushPage'), 'AdminAutoSmsPushPage');
const AdminSmsMarketingPage = lazyNamed(() => import('../pages/admin/AdminSmsMarketingPage'), 'AdminSmsMarketingPage');
const AdminBundlesPage = lazyNamed(() => import('../pages/admin/AdminBundlesPage'), 'AdminBundlesPage');
const AdminBundleFormPage = lazyNamed(() => import('../pages/admin/AdminBundleFormPage'), 'AdminBundleFormPage');
const AdminBundleBuilderPage = lazyNamed(() => import('../pages/admin/AdminBundleBuilderPage'), 'AdminBundleBuilderPage');
const AdminSettingsPage = lazyNamed(() => import('../pages/admin/AdminSettingsPage'), 'AdminSettingsPage');
const AdminBackupPage = lazyNamed(() => import('../pages/admin/AdminBackupPage'), 'AdminBackupPage');
const AdminMediaPage = lazyNamed(() => import('../pages/admin/AdminMediaPage'), 'AdminMediaPage');
const AdminCourseCategoriesPage = lazyNamed(() => import('../pages/admin/AdminCourseCategoriesPage'), 'AdminCourseCategoriesPage');
const AdminPagesPage = lazyNamed(() => import('../pages/admin/AdminPagesPage'), 'AdminPagesPage');
const AdminPageBuilderPage = lazyNamed(() => import('../pages/admin/AdminPageBuilderPage'), 'AdminPageBuilderPage');
const AdminHeaderBuilderPage = lazyNamed(() => import('../pages/admin/AdminHeaderBuilderPage'), 'AdminHeaderBuilderPage');
const AdminFooterBuilderPage = lazyNamed(() => import('../pages/admin/AdminFooterBuilderPage'), 'AdminFooterBuilderPage');
const AdminAppearanceGeneralPage = lazyNamed(() => import('../pages/admin/AdminAppearanceGeneralPage'), 'AdminAppearanceGeneralPage');
const AdminSuccessShowcasePage = lazyNamed(() => import('../pages/admin/AdminSuccessShowcasePage'), 'AdminSuccessShowcasePage');
const AdminManualPaymentPage = lazyNamed(() => import('../pages/admin/AdminManualPaymentPage'), 'AdminManualPaymentPage');
const AdminBkashPage = lazyNamed(() => import('../pages/admin/AdminBkashPage'), 'AdminBkashPage');
const AdminSslcommerzPage = lazyNamed(() => import('../pages/admin/AdminSslcommerzPage'), 'AdminSslcommerzPage');
const AdminNexPilotsPage = lazyNamed(() => import('../pages/admin/AdminNexPilotsPage'), 'AdminNexPilotsPage');
const AdminNexPilotEditPage = lazyNamed(() => import('../pages/admin/AdminNexPilotEditPage'), 'AdminNexPilotEditPage');
const AdminNexPilotBuilderPage = lazyNamed(() => import('../pages/admin/AdminNexPilotBuilderPage'), 'AdminNexPilotBuilderPage');
const AdminNexPilotAiConfigPage = lazyNamed(() => import('../pages/admin/AdminNexPilotAiConfigPage'), 'AdminNexPilotAiConfigPage');
const AdminCouponsPage = lazyNamed(() => import('../pages/admin/AdminCouponsPage'), 'AdminCouponsPage');
const AdminTrashPage = lazyNamed(() => import('../pages/admin/AdminTrashPage'), 'AdminTrashPage');
const NotifyStudentPage = lazyNamed(() => import('../pages/shared/NotifyStudentPage'), 'NotifyStudentPage');

// Teacher pages
const TeacherDashboardPage = lazyNamed(() => import('../pages/teacher/TeacherDashboardPage'), 'TeacherDashboardPage');
const TeacherCoursesPage = lazyNamed(() => import('../pages/teacher/TeacherCoursesPage'), 'TeacherCoursesPage');
const TeacherQuestionsPage = lazyNamed(() => import('../pages/teacher/TeacherQuestionsPage'), 'TeacherQuestionsPage');

// Student pages
const StudentDashboardPage = lazyNamed(() => import('../pages/student/StudentDashboardPage'), 'StudentDashboardPage');
const StudentCoursesPage = lazyNamed(() => import('../pages/student/StudentCoursesPage'), 'StudentCoursesPage');
const StudentOrdersPage = lazyNamed(() => import('../pages/student/StudentOrdersPage'), 'StudentOrdersPage');
const StudentNexPilotPage = lazyNamed(() => import('../pages/student/StudentNexPilotPage'), 'StudentNexPilotPage');
const StudentAffiliatePage = lazyNamed(() => import('../pages/student/StudentAffiliatePage'), 'StudentAffiliatePage');
const StudentExamsPage = lazyNamed(() => import('../pages/student/StudentExamsPage'), 'StudentExamsPage');
const StudentLeaderboardPage = lazyNamed(() => import('../pages/student/StudentLeaderboardPage'), 'StudentLeaderboardPage');
const StudentRoutinePage = lazyNamed(() => import('../pages/student/StudentRoutinePage'), 'StudentRoutinePage');
const StudentLiveClassesPage = lazyNamed(() => import('../pages/student/StudentLiveClassesPage'), 'StudentLiveClassesPage');
const StudentLiveClassRoomPage = lazyNamed(() => import('../pages/student/StudentLiveClassRoomPage'), 'StudentLiveClassRoomPage');
const StudentSettingsPage = lazyNamed(() => import('../pages/student/StudentSettingsPage'), 'StudentSettingsPage');

// Affiliate Admin pages
const AdminAffiliateGeneralSettingsPage = lazyNamed(() => import('../pages/admin/affiliate/AdminAffiliateGeneralSettingsPage'), 'AdminAffiliateGeneralSettingsPage');
const AdminAffiliateCourseSettingsPage = lazyNamed(() => import('../pages/admin/affiliate/AdminAffiliateCourseSettingsPage'), 'AdminAffiliateCourseSettingsPage');
const AdminAffiliateMembersPage = lazyNamed(() => import('../pages/admin/affiliate/AdminAffiliateMembersPage'), 'AdminAffiliateMembersPage');

// Learning & Exam pages
const LessonPlayerPage = lazyNamed(() => import('../pages/learning/LessonPlayerPage'), 'LessonPlayerPage');
const ExamListPage = lazyNamed(() => import('../pages/exam/ExamListPage'), 'ExamListPage');
const ExamFormPage = lazyNamed(() => import('../pages/exam/ExamFormPage'), 'ExamFormPage');
const ExamConfigPage = lazyNamed(() => import('../pages/exam/ExamConfigPage'), 'ExamConfigPage');
const ExamBuilderPage = lazyNamed(() => import('../pages/exam/ExamBuilderPage'), 'ExamBuilderPage');
const ExamSubmissionsPage = lazyNamed(() => import('../pages/exam/ExamSubmissionsPage'), 'ExamSubmissionsPage');
const StudentExamRoomPage = lazyNamed(() => import('../pages/exam/StudentExamRoomPage'), 'StudentExamRoomPage');

const RouteFallback: React.FC = () => (
    <div className="min-h-[60vh] flex flex-col items-center justify-center gap-3 text-slate-500 dark:text-slate-400">
        <div className="w-7 h-7 rounded-full border-2 border-[#e81140]/20 border-t-[#e81140] animate-spin" />
        <span className="text-xs font-medium tracking-wide">Loading...</span>
    </div>
);

export const AppRoutes: React.FC = () => {
    return (
        <Suspense fallback={<RouteFallback />}>
        <Routes>
            {/* Public Pages */}
            <Route element={<PublicLayout />}>
                <Route path="/" element={<HomePage />} />
                <Route path="/courses" element={<CoursesPage />} />
                <Route path="/courses/:slug" element={<CourseDetailsPage />} />
                <Route path="/login" element={<LoginPage />} />
                <Route path="/forgot-password" element={<ForgotPasswordPage />} />
                <Route path="/register" element={<RegisterPage />} />
                <Route path="/checkout/:slug" element={<CheckoutPage />} />
                <Route path="/order-status/:orderNumber" element={<OrderStatusPage />} />
                <Route path="/teachers/:id" element={<TeacherProfilePage />} />
                <Route path="/instructors/:id" element={<TeacherProfilePage />} />
                <Route path="/success-stories" element={<SuccessStoriesPage />} />
                <Route path="/hsc-26-medical-success-story-page-1" element={<Navigate to="/success-stories" replace />} />
                <Route path="/p/:slug" element={<CustomPageView />} />
                <Route path="/about-us" element={<CustomPageView slugOverride="about-us" />} />
                <Route path="/privacy-policy" element={<CustomPageView slugOverride="privacy-policy" />} />
                <Route path="/terms" element={<CustomPageView slugOverride="terms" />} />
                <Route path="/terms-and-conditions" element={<CustomPageView slugOverride="terms" />} />
                <Route path="/refund-policy" element={<CustomPageView slugOverride="refund-policy" />} />
                <Route path="/return-and-refund-policy" element={<CustomPageView slugOverride="refund-policy" />} />
                <Route path="*" element={<NotFoundPage />} />
            </Route>

            {/* Visual Page Builder (Full-Screen) */}
            <Route path="/admin/pages/:id/builder" element={<AdminPageBuilderPage />} />

            {/* Admin Dashboard */}
            <Route path="/admin" element={<DashboardLayout />}>
                <Route index element={<AdminDashboardPage />} />
                <Route path="courses" element={<AdminCoursesPage />} />
                <Route path="courses/create" element={<AdminCourseEditPage />} />
                <Route path="courses/categories" element={<AdminCourseCategoriesPage />} />
                <Route path="courses/manual-enrollment" element={<AdminManualEnrollmentPage />} />
                <Route path="courses/students" element={<AdminCourseStudentsPage />} />
                <Route path="courses/access-keys" element={<AdminAccessKeysPage />} />
                <Route path="access-keys" element={<AdminAccessKeysPage />} />
                <Route path="courses/:id/edit" element={<AdminCourseEditPage />} />
                <Route path="courses/:id/builder" element={<AdminCourseBuilderPage />} />
                {/* Course Bundles & Bundle Builder */}
                <Route path="bundles" element={<AdminBundlesPage />} />
                <Route path="bundles/create" element={<AdminBundleFormPage />} />
                <Route path="bundles/:id/edit" element={<AdminBundleFormPage />} />
                <Route path="bundles/:id/builder" element={<AdminBundleBuilderPage />} />
                <Route path="nexpilot" element={<AdminNexPilotsPage />} />
                <Route path="nexpilot/new" element={<AdminNexPilotEditPage />} />
                <Route path="nexpilot/ai-configuration" element={<AdminNexPilotAiConfigPage />} />
                <Route path="nexpilot/:id/edit" element={<AdminNexPilotEditPage />} />
                <Route path="nexpilot/:id/builder" element={<AdminNexPilotBuilderPage />} />
                {/* AI Configuration */}
                <Route path="ai" element={<Navigate to="/admin/ai/configuration" replace />} />
                <Route path="ai/configuration" element={<AdminNexPilotAiConfigPage />} />
                {/* Exam Management */}
                <Route path="exams" element={<ExamListPage />} />
                <Route path="exams/create" element={<ExamFormPage />} />
                <Route path="exams/config" element={<ExamConfigPage />} />
                <Route path="exams/:id/edit" element={<ExamFormPage />} />
                <Route path="exams/:id/builder" element={<ExamBuilderPage />} />
                <Route path="exams/:id/submissions" element={<ExamSubmissionsPage />} />
                <Route path="pages" element={<AdminPagesPage />} />
                <Route path="appearance" element={<Navigate to="/admin/appearance/general" replace />} />
                <Route path="appearance/general" element={<AdminAppearanceGeneralPage />} />
                <Route path="appearance/header" element={<AdminHeaderBuilderPage />} />
                <Route path="appearance/footer" element={<AdminFooterBuilderPage />} />
                <Route path="appearance/showcase" element={<AdminSuccessShowcasePage />} />
                {/* User & Role Management */}
                <Route path="users" element={<AdminUsersPage />} />
                <Route path="users/create" element={<AdminUserCreatePage />} />
                <Route path="users/roles" element={<AdminRolesPage />} />
                <Route path="orders" element={<AdminOrdersPage />} />
                {/* Marketing & Coupons */}
                <Route path="marketing" element={<Navigate to="/admin/marketing/coupons" replace />} />
                <Route path="marketing/coupons" element={<AdminCouponsPage />} />
                <Route path="marketing/coupons/create" element={<AdminCouponsPage autoOpenCreate={true} />} />
                {/* Announcements & Notifications */}
                <Route path="announcements" element={<Navigate to="/admin/announcements/notify" replace />} />
                <Route path="announcements/notify" element={<NotifyStudentPage role="admin" />} />
                <Route path="payments" element={<Navigate to="/admin/payments/manual" replace />} />
                <Route path="payments/manual" element={<AdminManualPaymentPage />} />
                <Route path="payments/bkash" element={<AdminBkashPage />} />
                <Route path="payments/sslcommerz" element={<AdminSslcommerzPage />} />
                {/* Affiliate Management */}
                <Route path="affiliate" element={<Navigate to="/admin/affiliate/settings" replace />} />
                <Route path="affiliate/settings" element={<AdminAffiliateGeneralSettingsPage />} />
                <Route path="affiliate/courses" element={<AdminAffiliateCourseSettingsPage />} />
                <Route path="affiliate/members" element={<AdminAffiliateMembersPage />} />
                <Route path="analytics" element={<AdminAnalyticsPage />} />
                <Route path="sms" element={<AdminSmsPage />} />
                <Route path="sms/auto-push" element={<AdminAutoSmsPushPage />} />
                <Route path="sms-marketing" element={<AdminSmsMarketingPage />} />
                <Route path="settings" element={<AdminSettingsPage />} />
                <Route path="settings/backup" element={<AdminBackupPage />} />
                <Route path="media" element={<AdminMediaPage />} />
                <Route path="trash" element={<AdminTrashPage />} />
                <Route path="profile" element={<StudentSettingsPage defaultView="profile" />} />
            </Route>

            {/* Teacher Dashboard */}
            <Route path="/teacher" element={<DashboardLayout />}>
                <Route index element={<TeacherDashboardPage />} />
                <Route path="courses" element={<TeacherCoursesPage />} />
                <Route path="courses/:id/builder" element={<AdminCourseBuilderPage />} />
                <Route path="questions" element={<TeacherQuestionsPage />} />
                {/* Exam Management */}
                <Route path="exams" element={<ExamListPage />} />
                <Route path="exams/create" element={<ExamFormPage />} />
                <Route path="exams/config" element={<ExamConfigPage />} />
                <Route path="exams/:id/edit" element={<ExamFormPage />} />
                <Route path="exams/:id/builder" element={<ExamBuilderPage />} />
                <Route path="exams/:id/submissions" element={<ExamSubmissionsPage />} />
                {/* Announcements & Notifications */}
                <Route path="announcements" element={<Navigate to="/teacher/announcements/notify" replace />} />
                <Route path="announcements/notify" element={<NotifyStudentPage role="teacher" />} />
                <Route path="profile" element={<StudentSettingsPage defaultView="profile" />} />
            </Route>

            {/* Student Dashboard */}
            <Route path="/student" element={<StudentDashboardLayout />}>
                <Route index element={<StudentDashboardPage />} />
                <Route path="my-courses" element={<StudentCoursesPage />} />
                <Route path="routine" element={<StudentRoutinePage />} />
                <Route path="live-classes" element={<StudentLiveClassesPage />} />
                <Route path="live-classes/:id" element={<StudentLiveClassRoomPage />} />
                <Route path="courses/:courseId/nexpilot" element={<StudentNexPilotPage />} />
                <Route path="exams" element={<StudentExamsPage />} />
                <Route path="leaderboard" element={<StudentLeaderboardPage />} />
                <Route path="orders" element={<StudentOrdersPage />} />
                <Route path="affiliate" element={<StudentAffiliatePage />} />
                <Route path="profile" element={<StudentSettingsPage defaultView="profile" />} />
                <Route path="settings" element={<Navigate to="/student/settings/devices" replace />} />
                <Route path="settings/devices" element={<StudentSettingsPage defaultView="devices" />} />
                <Route path="settings/profile" element={<StudentSettingsPage defaultView="profile" />} />
                <Route path="settings/password" element={<StudentSettingsPage defaultView="password" />} />
            </Route>

            {/* Student Exam Room */}
            <Route path="/exams/:examId/take" element={<StudentExamRoomPage />} />

            {/* Learning Room / Video Player */}
            <Route path="/learning/:courseId/lessons/:lessonId" element={<LessonPlayerPage />} />
        </Routes>
        </Suspense>
    );
};
