export type UserRole = 'admin' | 'teacher' | 'student' | 'custom' | string;
export type UserStatus = 'active' | 'inactive';

export interface Role {
    id: number;
    name: string;
    slug: string;
    description?: string | null;
    permissions: string[];
    is_system?: boolean;
    users_count?: number;
    created_at?: string;
    updated_at?: string;
}

export interface SuccessShowcaseItem {
    id: number;
    category: 'testimonial' | 'review' | 'result';
    title: string;
    subtitle?: string | null;
    badge?: string | null;
    image_url?: string | null;
    video_url?: string | null;
    quote?: string | null;
    sort_order: number;
    is_active: boolean;
    created_at?: string;
    updated_at?: string;
}

export interface PermissionCatalogModule {
    module: string;
    name: string;
    icon: string;
    permissions: {
        key: string;
        label: string;
    }[];
}

export interface User {
    id: number;
    name: string;
    phone: string;
    email: string;
    registration_number?: string | null;
    hsc_batch?: string | null;
    avatar_url?: string | null;
    guardian_phone?: string | null;
    guardian_address?: string | null;
    t_shirt_size?: string | null;
    date_of_birth?: string | null;
    role: UserRole;
    custom_role_id?: number | null;
    custom_role?: Role | null;
    status: UserStatus;
    enrolled_courses_count?: number;
    unread_notifications_count?: number;
    enrolled_courses?: Course[];
    instructed_courses?: Course[];
    photo_url?: string | null;
    designation?: string | null;
    institution?: string | null;
    teacher_profile?: {
        photo_url?: string | null;
        designation?: string | null;
        institution?: string | null;
        bio?: string | null;
    } | null;
    created_at?: string;
}

export interface Category {
    id: number;
    name: string;
    slug: string;
    description?: string;
    courses_count?: number;
}

export interface Course {
    id: number;
    title: string;
    slug: string;
    short_description?: string;
    description?: string;
    price: number;
    sale_price?: number | null;
    effective_price?: number;
    discount_percent?: number;
    thumbnail?: string | null;
    is_featured: boolean;
    enable_manual_payment?: boolean;
    enable_sslcommerz?: boolean;
    status: 'draft' | 'published' | 'archived';
    features?: string[] | null;
    faqs?: { question: string; answer: string }[] | null;
    fake_enrollment_count?: number;
    class_starts_at?: string | null;
    action_buttons?: {
        id: string;
        label: string;
        type: 'upload' | 'link' | 'file';
        url: string;
        file_name?: string;
    }[] | null;
    enrolled_action_buttons?: {
        id: string;
        label: string;
        url: string;
        requires_access_key?: boolean;
    }[] | null;
    enable_discount_timer?: boolean;
    coupon_code?: string | null;
    coupon_discount_text?: string | null;
    discount_deadline?: string | null;
    how_to_buy_url?: string | null;
    instructors?: User[];
    instructor?: User;
    categories?: Category[];
    sections?: CourseSection[];
    lessons?: Lesson[];
    lessons_count?: number;
    enrollments_count?: number;
    nexpilot?: any;
    created_at?: string;
}

export interface CourseSection {
    id: number;
    course_id: number;
    title: string;
    description?: string | null;
    sort_order: number;
    lessons: Lesson[];
    courses?: { id: number; title: string; slug: string; status?: string }[];
}

export interface LessonAttachment {
    id: number;
    lesson_id: number;
    file_name: string;
    file_type: string;
    file_size: number;
    file_path?: string | null;
    formatted_size?: string;
    is_private: boolean;
    available_at?: string | null;
    is_locked?: boolean;
    is_scheduled?: boolean;
    created_at?: string;
}

export interface Lesson {
    id: number;
    course_id: number;
    section_id: number;
    title: string;
    slug?: string;
    content?: string | null;
    video_url?: string | null;
    duration_minutes: number;
    is_preview: boolean;
    status: 'draft' | 'published';
    sort_order: number;
    attachments?: LessonAttachment[];
    section?: CourseSection;
    is_completed?: boolean;
}

export interface LessonComment {
    id: number;
    lesson_id: number;
    user_id: number;
    parent_id?: number | null;
    content: string;
    created_at: string;
    user: {
        id: number;
        name: string;
        role: UserRole;
    };
    replies?: LessonComment[];
}

export interface Order {
    id: number;
    order_number: string;
    user_id: number;
    course_id: number;
    original_price: number;
    discount_amount: number;
    final_amount: number;
    payment_status: 'pending' | 'paid' | 'failed' | 'cancelled' | 'refunded';
    order_status: 'processing' | 'completed' | 'cancelled';
    payment_method: string;
    notes?: string | null;
    created_at: string;
    user?: User;
    course?: Course;
    latest_payment?: Payment;
}

export interface Payment {
    id: number;
    order_id: number;
    transaction_ref?: string;
    sender_phone?: string;
    amount: number;
    payment_method: string;
    status: 'pending' | 'approved' | 'rejected';
    verified_at?: string;
    notes?: string | null;
}

export interface HeaderSubMenuItem {
    id: string;
    label: string;
    label_en?: string;
    url: string;
    is_external?: boolean;
    description?: string;
}

export interface HeaderMenuItem {
    id: string;
    label: string;
    label_en?: string;
    url: string;
    is_external?: boolean;
    highlight?: boolean;
    children?: HeaderSubMenuItem[];
}

export interface HeaderSettings {
    sticky?: boolean;
    show_theme_toggle?: boolean;
    show_auth_buttons?: boolean;
    logo_url?: string | null;
    logo_height?: number;
    brand_title?: string;
    brand_title_en?: string;
    brand_subtitle?: string;
    brand_subtitle_en?: string;
    announcement_enabled?: boolean;
    announcement_text?: string;
    announcement_text_en?: string;
    announcement_link?: string;
    announcement_bg?: string;
    cta_button_enabled?: boolean;
    cta_button_text?: string;
    cta_button_text_en?: string;
    cta_button_link?: string;
    menu_items?: HeaderMenuItem[];

    // 10 Minute School Style Sub-Header Banner
    banner_enabled?: boolean;
    banner_mode?: 'image' | 'text';
    banner_image_url?: string | null;
    banner_link?: string;
    banner_link_open_new_tab?: boolean;
    banner_bg_color?: string;
    banner_text_color?: string;
    banner_title?: string;
    banner_subtitle?: string;
    banner_btn_text?: string;
    banner_btn_link?: string;
    banner_btn_bg?: string;
    banner_btn_text_color?: string;
    banner_secondary_text?: string;
    banner_secondary_link?: string;
    banner_closeable?: boolean;
    banner_show_on?: 'all' | 'home';
}

export interface FooterLink {
    id: string;
    label: string;
    label_en?: string;
    url: string;
}

export interface FooterSocialLink {
    id: string;
    platform: string;
    url: string;
}

export interface FooterSettings {
    bg_color?: string;
    brand_title?: string;
    brand_title_en?: string;
    brand_subtitle?: string;
    brand_subtitle_en?: string;
    description?: string;
    description_en?: string;
    badge_text?: string;
    badge_text_en?: string;
    show_badge?: boolean;
    column_2_title?: string;
    column_2_title_en?: string;
    column_2_links?: FooterLink[];
    column_3_title?: string;
    column_3_title_en?: string;
    column_3_links?: FooterLink[];
    column_4_title?: string;
    column_4_title_en?: string;
    phone?: string;
    phone_hours?: string;
    phone_hours_en?: string;
    email?: string;
    address?: string;
    address_en?: string;
    social_links?: FooterSocialLink[];
    copyright_text?: string;
    copyright_text_en?: string;
    bottom_credit?: string;
    bottom_credit_en?: string;
    trade_license?: string;
    payment_banner_url?: string;
}

export type ManualPaymentType = 'send_money' | 'payment' | 'cash_out';

export interface ManualPaymentGatewayConfig {
    enabled: boolean;
    name: string;
    account_number: string;
    type: ManualPaymentType;
    instructions?: string;
    instructions_en?: string;
}

export interface ManualPaymentSettings {
    bkash: ManualPaymentGatewayConfig;
    nagad: ManualPaymentGatewayConfig;
    rocket: ManualPaymentGatewayConfig;
}

export interface SslcommerzSettings {
    enabled: boolean;
    environment: 'sandbox' | 'live';
    live_store_id: string;
    live_store_password?: string;
    sandbox_store_id: string;
    sandbox_store_password?: string;
    display_name?: string;
    description?: string;
}

export interface BkashSettings {
    enabled: boolean;
    environment: 'sandbox' | 'live';
    live_app_key: string;
    live_app_secret?: string;
    live_username: string;
    live_password?: string;
    sandbox_app_key: string;
    sandbox_app_secret?: string;
    sandbox_username: string;
    sandbox_password?: string;
    merchant_number?: string;
    display_name?: string;
    description?: string;
}

export interface PlyrSettings {
    watermark_enabled: boolean;
    watermark_fields: ('name' | 'email' | 'phone' | 'reg_no')[];
    watermark_format?: string;
    watermark_opacity: number;
    watermark_speed: 'slow' | 'normal' | 'fast';
    watermark_font_size: 'xs' | 'small' | 'medium';
    watermark_color?: string;
    watermark_style?: 'badge' | 'text';
}

export interface WebsiteSetting {
    id?: number;
    site_name: string;
    site_name_en?: string;
    site_tagline?: string;
    site_tagline_en?: string;
    default_language?: 'en' | 'bn';
    logo_url?: string | null;
    favicon_url?: string | null;
    contact_email?: string;
    contact_phone?: string;
    primary_color: string;
    secondary_color: string;
    copyright_text?: string;
    copyright_text_en?: string;
    header_settings?: HeaderSettings;
    footer_settings?: FooterSettings;
    manual_payment_settings?: ManualPaymentSettings;
    sslcommerz_settings?: SslcommerzSettings;
    bkash_settings?: BkashSettings;
    plyr_settings?: PlyrSettings;
}

export interface SmsSetting {
    provider: string;
    api_token_masked?: string;
    has_token: boolean;
    sender_id?: string;
    sms_enabled: boolean;
    otp_enabled: boolean;
    otp_expiration_minutes: number;
    otp_resend_cooldown_seconds: number;
    recent_logs?: Array<{
        id: number;
        phone: string;
        message: string;
        status: string;
        created_at: string;
    }>;
}

export interface AppNotification {
    id: string;
    data: {
        type?: string;
        title: string;
        message: string;
        link?: string;
        [key: string]: any;
    };
    read_at?: string | null;
    created_at: string;
}

export interface MediaItem {
    id: number;
    user_id?: number | null;
    file_name: string;
    file_path: string;
    file_type: 'image' | 'document' | 'video' | 'audio' | 'other' | string;
    mime_type?: string | null;
    file_size: number;
    formatted_size?: string;
    url: string;
    created_at: string;
    user?: {
        id: number;
        name: string;
        email?: string;
    };
}

export interface SmsCampaign {
    id: number;
    user_id?: number | null;
    title: string;
    target_type: 'all' | 'students' | 'teachers' | 'course' | 'custom' | string;
    course_id?: number | null;
    message: string;
    total_recipients: number;
    sent_count: number;
    failed_count: number;
    status: 'completed' | 'processing' | 'failed' | string;
    created_at: string;
    course?: {
        id: number;
        title: string;
    };
    user?: {
        id: number;
        name: string;
    };
}

export * from './page';

export interface Exam {
    id: number;
    course_id?: number | null;
    created_by: number;
    title: string;
    slug: string;
    description?: string | null;
    total_marks: number;
    pass_marks?: number | null;
    has_negative_marking: boolean;
    negative_marks: number;
    duration_minutes: number;
    status: 'draft' | 'published' | 'archived';
    exam_type?: 'practice' | 'live';
    effective_type?: 'practice' | 'live';
    can_retake?: boolean;
    start_time?: string | null;
    end_time?: string | null;
    one_attempt_only?: boolean;
    require_phone_verification?: boolean;
    randomize_questions?: boolean;
    randomize_options?: boolean;
    enforce_single_device?: boolean;
    detect_tab_switching?: boolean;
    max_tab_switches?: number;
    require_admin_verification?: boolean;
    questions_count?: number;
    submissions_count?: number;
    course?: {
        id: number;
        title: string;
        slug: string;
    } | null;
    courses?: {
        id: number;
        title: string;
        slug: string;
    }[];
    creator?: {
        id: number;
        name: string;
        email: string;
    } | null;
    created_at: string;
    updated_at: string;
}

export interface ExamQuestion {
    id: number;
    exam_id: number;
    question_text: string;
    question_type: 'single_choice' | 'multiple_choice' | 'written_paper' | 'fill_in_the_blank';
    marks: number;
    negative_marks?: number | null;
    is_advanced?: boolean;
    attachment_url?: string | null;
    explanation?: string | null;
    order: number;
    options?: { id: string; text: string }[] | null;
    correct_answers?: string[] | null;
    created_at?: string;
    updated_at?: string;
}

export interface SuccessShowcaseItem {
    id: number;
    category: 'testimonial' | 'review' | 'result';
    title: string;
    subtitle?: string | null;
    badge?: string | null;
    image_url?: string | null;
    video_url?: string | null;
    quote?: string | null;
    sort_order: number;
    is_active: boolean;
    created_at?: string;
    updated_at?: string;
}

export interface ExamSubmissionAnswer {
    id: number;
    submission_id: number;
    question_id: number;
    student_answer?: string[] | null;
    is_correct?: boolean | null;
    marks_obtained: number;
    attachments?: { url: string; file_name?: string; file_type?: string }[] | null;
    teacher_feedback?: string | null;
    question?: ExamQuestion;
}

export interface ExamActivityLog {
    id: number;
    exam_id: number;
    submission_id: number;
    user_id: number;
    event_type: string;
    severity: 'low' | 'medium' | 'high' | 'critical';
    details?: Record<string, any> | null;
    ip_address?: string | null;
    user_agent?: string | null;
    occurred_at: string;
}

export interface ExamSubmission {
    id: number;
    exam_id: number;
    user_id: number;
    started_at: string;
    expires_at?: string | null;
    submitted_at?: string | null;
    completion_time_seconds?: number | null;
    total_marks: number;
    obtained_marks: number;
    total_questions: number;
    total_answered: number;
    total_skipped: number;
    total_correct: number;
    advanced_correct_count?: number;
    total_wrong: number;
    negative_marks_deducted: number;
    status: 'in_progress' | 'submitted' | 'evaluated';
    auto_submitted?: boolean;
    auto_submit_reason?: string | null;
    tab_switch_count?: number;
    suspicious_events_count?: number;
    is_flagged_suspicious?: boolean;
    verification_status?: 'pending' | 'verified' | 'flagged' | 'disqualified';
    verified_by?: number | null;
    verified_at?: string | null;
    verification_notes?: string | null;
    merit_position?: number | null;
    evaluated_by?: number | null;
    evaluation_notes?: string | null;
    evaluated_at?: string | null;
    created_at: string;
    user?: {
        id: number;
        name: string;
        email: string;
        phone?: string;
        phone_verified_at?: string | null;
    };
    evaluator?: {
        id: number;
        name: string;
    };
    verifier?: {
        id: number;
        name: string;
    };
    answers?: ExamSubmissionAnswer[];
    activity_logs?: ExamActivityLog[];
    exam?: Exam;
}

export interface CourseBundle {
    id: number;
    title: string;
    slug: string;
    thumbnail?: string | null;
    short_description?: string | null;
    description?: string | null;
    regular_price: number | string;
    sale_price: number | string;
    status: 'draft' | 'published';
    converted_course_id?: number | null;
    courses_count?: number;
    total_regular_value?: number;
    discount_percentage?: number;
    courses?: Course[];
    created_at?: string;
    updated_at?: string;
}

export interface SuccessShowcaseItem {
    id: number;
    category: 'testimonial' | 'review' | 'result';
    title: string;
    subtitle?: string | null;
    badge?: string | null;
    image_url?: string | null;
    video_url?: string | null;
    quote?: string | null;
    sort_order: number;
    is_active: boolean;
    created_at?: string;
    updated_at?: string;
}

export interface CoursePurchaseSmsSetting {
    id: number;
    enabled: boolean;
    general_template: string;
    created_at?: string;
    updated_at?: string;
}

export interface SuccessShowcaseItem {
    id: number;
    category: 'testimonial' | 'review' | 'result';
    title: string;
    subtitle?: string | null;
    badge?: string | null;
    image_url?: string | null;
    video_url?: string | null;
    quote?: string | null;
    sort_order: number;
    is_active: boolean;
    created_at?: string;
    updated_at?: string;
}

export interface CourseSmsTemplate {
    id: number;
    type?: 'course' | 'bundle';
    course_id?: number | null;
    bundle_id?: number | null;
    template: string;
    is_active: boolean;
    course?: {
        id: number;
        title: string;
        price: number;
        slug: string;
    };
    bundle?: {
        id: number;
        title: string;
        regular_price: number | string;
        sale_price: number | string;
        slug: string;
    };
    created_at?: string;
    updated_at?: string;
}

export interface SuccessShowcaseItem {
    id: number;
    category: 'testimonial' | 'review' | 'result';
    title: string;
    subtitle?: string | null;
    badge?: string | null;
    image_url?: string | null;
    video_url?: string | null;
    quote?: string | null;
    sort_order: number;
    is_active: boolean;
    created_at?: string;
    updated_at?: string;
}

