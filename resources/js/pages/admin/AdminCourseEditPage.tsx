import React, { useState, useEffect, useRef } from 'react';
import { useParams, useNavigate, Link } from 'react-router-dom';
import { apiClient } from '../../api/client';
import { Category, User } from '../../types';
import { MediaPickerModal } from '../../components/shared/MediaPickerModal';
import { WordMathEditor } from '../../components/exam/WordMathEditor';
import {
    ArrowLeft,
    Save,
    Layers,
    AlertCircle,
    CheckCircle2,
    BookOpen,
    UploadCloud,
    Image as ImageIcon,
    Trash2,
    Loader2,
    ExternalLink,
    Plus,
    FileText,
    Calendar,
    GraduationCap,
    Users,
    Upload,
    Tag,
    Clock,
    Zap,
    PlayCircle,
    Key,
    KeyRound,
    MessageCircle,
    HelpCircle,
    ChevronDown,
    X
} from 'lucide-react';

const DEFAULT_FEATURES = [
    'Full HD video lectures & live discussions',
    'Downloadable practice sheets & lecture notes',
    'Direct Q&A doubt-solving support with instructors',
    'Lifetime course access from any device',
];

export interface CourseActionButton {
    id: string;
    label: string;
    type: 'file' | 'link';
    url: string;
    file_name?: string;
}

export interface EnrolledActionButton {
    id: string;
    label: string;
    url: string;
    requires_access_key: boolean;
}

export const AdminCourseEditPage: React.FC = () => {
    const { id } = useParams<{ id: string }>();
    const isEdit = Boolean(id);
    const navigate = useNavigate();

    const [title, setTitle] = useState('');
    const [slug, setSlug] = useState('');
    const [shortDescription, setShortDescription] = useState('');
    const [description, setDescription] = useState('');
    const [price, setPrice] = useState('0');
    const [salePrice, setSalePrice] = useState('');
    const [thumbnail, setThumbnail] = useState('');
    const [status, setStatus] = useState<'draft' | 'published' | 'archived'>('draft');
    const [selectedCategoryIds, setSelectedCategoryIds] = useState<number[]>([]);
    const [selectedTeacherIds, setSelectedTeacherIds] = useState<number[]>([]);

    // New Course Badges, Features & Action Buttons
    const [features, setFeatures] = useState<string[]>(DEFAULT_FEATURES);
    const [newFeatureText, setNewFeatureText] = useState('');
    const [faqs, setFaqs] = useState<{ question: string; answer: string }[]>([]);
    const [fakeEnrollmentCount, setFakeEnrollmentCount] = useState<string>('0');
    const [classStartsAt, setClassStartsAt] = useState<string>('');
    const [actionButtons, setActionButtons] = useState<CourseActionButton[]>([
        { id: 'btn-outline', label: 'কোর্স আউটলাইন', type: 'link', url: '' }
    ]);
    const [enrolledButtons, setEnrolledButtons] = useState<EnrolledActionButton[]>([]);
    const [uploadingButtonFileId, setUploadingButtonFileId] = useState<string | null>(null);

    // Coupon, Countdown & How-to-Buy
    const [enableDiscountTimer, setEnableDiscountTimer] = useState<boolean>(false);
    const [couponCode, setCouponCode] = useState<string>('');
    const [couponDiscountText, setCouponDiscountText] = useState<string>('');
    const [discountDeadline, setDiscountDeadline] = useState<string>('');
    const [howToBuyUrl, setHowToBuyUrl] = useState<string>('');

    const [allCategories, setAllCategories] = useState<Category[]>([]);
    const [categoryDropdownOpen, setCategoryDropdownOpen] = useState(false);
    const categoryDropdownRef = useRef<HTMLDivElement>(null);
    const [allTeachers, setAllTeachers] = useState<User[]>([]);
    const [loading, setLoading] = useState(false);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [savedCourseId, setSavedCourseId] = useState<number | null>(null);
    const [isMediaModalOpen, setIsMediaModalOpen] = useState(false);
    const [uploadingThumb, setUploadingThumb] = useState(false);
    const thumbFileInputRef = useRef<HTMLInputElement>(null);

    const handleThumbDirectUpload = async (file: File) => {
        setUploadingThumb(true);
        const formData = new FormData();
        formData.append('file', file);
        try {
            const res = await apiClient.post('/admin/media', formData, {
                headers: { 'Content-Type': 'multipart/form-data' },
            });
            if (res.data && res.data.media) {
                setThumbnail(res.data.media.url);
            }
        } catch (err: any) {
            alert(err.response?.data?.message || 'Failed to upload thumbnail.');
        } finally {
            setUploadingThumb(false);
            if (thumbFileInputRef.current) thumbFileInputRef.current.value = '';
        }
    };

    /* Feature handlers */
    const handleAddFeature = () => {
        if (!newFeatureText.trim()) return;
        setFeatures([...features, newFeatureText.trim()]);
        setNewFeatureText('');
    };

    const handleRemoveFeature = (index: number) => {
        setFeatures(features.filter((_, i) => i !== index));
    };

    const handleFeatureChange = (index: number, val: string) => {
        const updated = [...features];
        updated[index] = val;
        setFeatures(updated);
    };

    /* FAQ handlers */
    const handleAddFaq = () => {
        setFaqs([...faqs, { question: '', answer: '' }]);
    };

    const handleRemoveFaq = (index: number) => {
        setFaqs(faqs.filter((_, i) => i !== index));
    };

    const handleFaqChange = (index: number, field: 'question' | 'answer', val: string) => {
        const updated = [...faqs];
        updated[index] = { ...updated[index], [field]: val };
        setFaqs(updated);
    };

    /* Action Buttons handlers (Course Outline, etc.) */
    const handleAddActionButton = () => {
        const newBtn: CourseActionButton = {
            id: 'btn-' + Date.now(),
            label: 'কোর্স আউটলাইন',
            type: 'link',
            url: '',
        };
        setActionButtons([...actionButtons, newBtn]);
    };

    const handleRemoveActionButton = (id: string) => {
        setActionButtons(actionButtons.filter((b) => b.id !== id));
    };

    const handleUpdateButton = (id: string, updates: Partial<CourseActionButton>) => {
        setActionButtons(actionButtons.map((b) => (b.id === id ? { ...b, ...updates } : b)));
    };

    /* Enrolled Students Action Buttons (Community, Facebook Group, etc.) */
    const handleAddEnrolledButton = () => {
        const newBtn: EnrolledActionButton = {
            id: 'ebtn-' + Date.now(),
            label: 'Join our Facebook Discussion Group',
            url: '',
            requires_access_key: true,
        };
        setEnrolledButtons([...enrolledButtons, newBtn]);
    };

    const handleRemoveEnrolledButton = (id: string) => {
        setEnrolledButtons(enrolledButtons.filter((b) => b.id !== id));
    };

    const handleUpdateEnrolledButton = (id: string, updates: Partial<EnrolledActionButton>) => {
        setEnrolledButtons(enrolledButtons.map((b) => (b.id === id ? { ...b, ...updates } : b)));
    };

    const handleUploadButtonFile = async (e: React.ChangeEvent<HTMLInputElement>, btnId: string) => {
        const file = e.target.files?.[0];
        if (!file) return;

        setUploadingButtonFileId(btnId);
        const formData = new FormData();
        formData.append('file', file);

        try {
            const res = await apiClient.post('/admin/media', formData, {
                headers: { 'Content-Type': 'multipart/form-data' },
            });
            if (res.data && res.data.media) {
                handleUpdateButton(btnId, {
                    url: res.data.media.url,
                    file_name: file.name,
                });
            }
        } catch (err: any) {
            alert(err.response?.data?.message || 'ফাইল আপলোড করতে সমস্যা হয়েছে।');
        } finally {
            setUploadingButtonFileId(null);
            e.target.value = '';
        }
    };

    useEffect(() => {
        fetchMetadata();
        if (isEdit) {
            fetchCourse();
        }
    }, [id]);

    const fetchMetadata = async () => {
        try {
            const [catsRes, teachersRes] = await Promise.all([
                apiClient.get('/admin/categories').catch(() => apiClient.get('/categories')),
                apiClient.get('/admin/teachers-list'),
            ]);
            setAllCategories(catsRes.data || []);
            setAllTeachers(teachersRes.data || []);
        } catch { }
    };

    const fetchCourse = async () => {
        setLoading(true);
        try {
            const { data } = await apiClient.get(`/admin/courses/${id}`);
            const c = data.course;
            setTitle(c.title);
            setSlug(c.slug);
            setShortDescription(c.short_description || '');
            setDescription(c.description || '');
            setPrice(String(c.price));
            setSalePrice(c.sale_price ? String(c.sale_price) : '');
            setThumbnail(c.thumbnail || '');
            setStatus(c.status);
            setSelectedCategoryIds(c.categories?.map((cat: any) => cat.id) || []);
            setSelectedTeacherIds(c.instructors?.map((t: any) => t.id) || []);
            setSavedCourseId(c.id);

            // Load features, fake enroll count, class starts date, and custom buttons
            if (c.features && Array.isArray(c.features) && c.features.length > 0) {
                setFeatures(c.features);
            }
            if (Array.isArray(c.faqs)) {
                setFaqs(
                    c.faqs
                        .filter((f: any) => f && (f.question || f.answer))
                        .map((f: any) => ({ question: String(f.question || ''), answer: String(f.answer || '') }))
                );
            } else {
                setFaqs([]);
            }
            setFakeEnrollmentCount(c.fake_enrollment_count ? String(c.fake_enrollment_count) : '0');
            setClassStartsAt(c.class_starts_at || '');
            if (c.action_buttons && Array.isArray(c.action_buttons) && c.action_buttons.length > 0) {
                setActionButtons(c.action_buttons);
            }
            if (c.enrolled_action_buttons && Array.isArray(c.enrolled_action_buttons) && c.enrolled_action_buttons.length > 0) {
                setEnrolledButtons(c.enrolled_action_buttons);
            }
            setEnableDiscountTimer(Boolean(c.enable_discount_timer));
            setCouponCode(c.coupon_code || '');
            setCouponDiscountText(c.coupon_discount_text || '');
            setDiscountDeadline(c.discount_deadline ? c.discount_deadline.substring(0, 16) : '');
            setHowToBuyUrl(c.how_to_buy_url || '');
        } catch {
            navigate('/admin/courses');
        } finally {
            setLoading(false);
        }
    };

    const handleSubmit = async (e: React.FormEvent) => {
        e.preventDefault();
        setError(null);

        const numPrice = parseFloat(price) || 0;
        const numSale = salePrice ? parseFloat(salePrice) : null;

        if (numSale !== null && numSale > numPrice) {
            setError('Sale Price must be less than or equal to Regular Price.');
            return;
        }

        setSaving(true);
        try {
            const payload = {
                title,
                slug,
                short_description: shortDescription,
                description,
                price: numPrice,
                sale_price: numSale,
                thumbnail,
                status,
                category_ids: selectedCategoryIds,
                instructor_ids: selectedTeacherIds,
                features: features.filter((f) => f.trim().length > 0),
                faqs: faqs
                    .map((f) => ({ question: f.question.trim(), answer: f.answer.trim() }))
                    .filter((f) => f.question.length > 0 && f.answer.length > 0),
                fake_enrollment_count: parseInt(fakeEnrollmentCount, 10) || 0,
                class_starts_at: classStartsAt.trim() || null,
                action_buttons: actionButtons.filter((b) => b.label.trim().length > 0 && b.url.trim().length > 0),
                enrolled_action_buttons: enrolledButtons.filter((b) => b.label.trim().length > 0 && b.url.trim().length > 0),
                enable_discount_timer: enableDiscountTimer,
                coupon_code: couponCode.trim() ? couponCode.trim().toUpperCase() : null,
                coupon_discount_text: couponDiscountText.trim() || null,
                discount_deadline: discountDeadline.trim() || null,
                how_to_buy_url: howToBuyUrl.trim() || null,
            };

            let targetId = savedCourseId;
            if (isEdit) {
                await apiClient.put(`/admin/courses/${id}`, payload);
            } else {
                const { data } = await apiClient.post('/admin/courses', payload);
                targetId = data.course.id;
                setSavedCourseId(targetId);
            }

            alert('Course saved successfully!');
            if (!isEdit && targetId) {
                navigate(`/admin/courses/${targetId}/builder`);
            } else {
                navigate('/admin/courses');
            }
        } catch (err: any) {
            setError(err.response?.data?.message || 'Failed to save course.');
        } finally {
            setSaving(false);
        }
    };

    const toggleTeacher = (teacherId: number) => {
        setSelectedTeacherIds(prev =>
            prev.includes(teacherId) ? prev.filter(t => t !== teacherId) : [...prev, teacherId]
        );
    };

    const toggleCategory = (catId: number) => {
        setSelectedCategoryIds(prev =>
            prev.includes(catId) ? prev.filter(c => c !== catId) : [...prev, catId]
        );
    };

    useEffect(() => {
        if (!categoryDropdownOpen) return;
        const handleClickOutside = (e: MouseEvent) => {
            if (categoryDropdownRef.current && !categoryDropdownRef.current.contains(e.target as Node)) {
                setCategoryDropdownOpen(false);
            }
        };
        document.addEventListener('mousedown', handleClickOutside);
        return () => document.removeEventListener('mousedown', handleClickOutside);
    }, [categoryDropdownOpen]);

    if (loading) {
        return <div className="p-12 text-center text-slate-400">Loading details...</div>;
    }

    return (
        <div className="max-w-4xl mx-auto space-y-8 pb-16">
            <div className="flex items-center justify-between">
                <Link
                    to="/admin/courses"
                    className="inline-flex items-center gap-1.5 text-xs font-bold text-slate-500 hover:text-slate-800"
                >
                    <ArrowLeft className="w-4 h-4" />
                    <span>Back to Courses List</span>
                </Link>

                {savedCourseId && (
                    <Link
                        to={`/admin/courses/${savedCourseId}/builder`}
                        className="px-4 py-2 bg-sky-50 text-sky-700 hover:bg-sky-100 font-bold text-xs rounded-xl flex items-center gap-1.5 transition-colors border border-sky-200"
                    >
                        <Layers className="w-4 h-4" />
                        <span>Open Visual Curriculum Builder</span>
                    </Link>
                )}
            </div>

            <div className="bg-white p-6 sm:p-10 rounded-3xl border border-slate-200/80 shadow-xs space-y-8">
                <div>
                    <h2 className="text-2xl font-black text-slate-900 tracking-tight">
                        {isEdit ? 'Edit Course Details' : 'Create New Course'}
                    </h2>
                    <p className="text-xs text-slate-500 mt-1">
                        Configure basic information, pricing, categories, and assign instructors
                    </p>
                </div>

                {error && (
                    <div className="p-4 rounded-xl bg-rose-50 border border-rose-200 text-rose-700 text-xs flex items-center gap-2">
                        <AlertCircle className="w-4 h-4 shrink-0" />
                        <span>{error}</span>
                    </div>
                )}

                <form onSubmit={handleSubmit} className="space-y-6">
                    {/* Title */}
                    <div>
                        <label className="block text-xs font-bold text-slate-700 mb-1.5">
                            Course Title *
                        </label>
                        <input
                            type="text"
                            required
                            value={title}
                            onChange={(e) => setTitle(e.target.value)}
                            placeholder="e.g. HSC Physics 1st Paper Complete Course"
                            className="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl text-sm focus:outline-hidden focus:ring-2 focus:ring-sky-500 focus:bg-white"
                        />
                    </div>

                    {/* Slug */}
                    <div>
                        <label className="block text-xs font-bold text-slate-700 mb-1.5">
                            Course Slug (URL)
                        </label>
                        <input
                            type="text"
                            value={slug}
                            onChange={(e) => setSlug(e.target.value)}
                            placeholder="e.g. hsc-physics-1st-paper"
                            className="w-full px-4 py-3 font-mono bg-slate-50 border border-slate-200 rounded-xl text-xs focus:outline-hidden focus:ring-2 focus:ring-sky-500 focus:bg-white"
                        />
                    </div>

                    {/* Short Description */}
                    <div>
                        <label className="block text-xs font-bold text-slate-700 mb-1.5">
                            Short Description
                        </label>
                        <input
                            type="text"
                            value={shortDescription}
                            onChange={(e) => setShortDescription(e.target.value)}
                            placeholder="Brief one or two line description for cards"
                            className="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl text-sm focus:outline-hidden focus:ring-2 focus:ring-sky-500 focus:bg-white"
                        />
                    </div>

                    {/* Full Description with Microsoft Word Math Style Editor */}
                    <div>
                        <WordMathEditor
                            value={description}
                            onChange={setDescription}
                            label="Course Full Description (Microsoft Word Style Editor)"
                            placeholder="কোর্সের বিস্তারিত বিবরণ, ওভারভিউ, ফরম্যাটেড টেক্সট বা সূত্র এখানে লিখুন..."
                            minHeight="220px"
                        />
                        <p className="text-[11px] text-slate-400 mt-1">
                            মাইক্রোসফট ওয়ার্ড এর মতো বোল্ড, ইতালিক, আন্ডারলাইন, হেডিং, লিস্ট, টেবিল ও ম্যাথ সূত্র ব্যবহার করতে পারেন।
                        </p>
                    </div>

                    {/* Thumbnail URL with Direct Upload & Media Library */}
                    <div className="space-y-3">
                        <div className="flex items-center justify-between">
                            <label className="block text-xs font-bold text-slate-700">
                                Course Thumbnail
                            </label>
                            <span className="text-[11px] text-slate-400">Choose a 16:9 ratio image</span>
                        </div>

                        {/* Hidden input for direct upload */}
                        <input
                            ref={thumbFileInputRef}
                            type="file"
                            accept="image/*"
                            className="hidden"
                            onChange={(e) => {
                                if (e.target.files && e.target.files[0]) {
                                    handleThumbDirectUpload(e.target.files[0]);
                                }
                            }}
                        />

                        {/* Action buttons: Direct upload and Media Library browse */}
                        <div className="flex flex-wrap gap-2.5">
                            <button
                                type="button"
                                disabled={uploadingThumb}
                                onClick={() => thumbFileInputRef.current?.click()}
                                className="inline-flex items-center gap-2 px-3.5 py-2 bg-sky-50 text-sky-700 hover:bg-sky-100 rounded-xl text-xs font-semibold border border-sky-200 transition disabled:opacity-50"
                            >
                                {uploadingThumb ? (
                                    <>
                                        <Loader2 className="w-4 h-4 animate-spin text-sky-600" />
                                        <span>Uploading image...</span>
                                    </>
                                ) : (
                                    <>
                                        <UploadCloud className="w-4 h-4 text-sky-600" />
                                        <span>Upload from device</span>
                                    </>
                                )}
                            </button>

                            <button
                                type="button"
                                onClick={() => setIsMediaModalOpen(true)}
                                className="inline-flex items-center gap-2 px-3.5 py-2 bg-slate-100 text-slate-700 hover:bg-slate-200 rounded-xl text-xs font-semibold border border-slate-200 transition"
                            >
                                <ImageIcon className="w-4 h-4 text-slate-600" />
                                <span>Browse Media Library</span>
                            </button>
                        </div>

                        {/* Manual URL input */}
                        <div className="relative">
                            <input
                                type="text"
                                value={thumbnail}
                                onChange={(e) => setThumbnail(e.target.value)}
                                placeholder="Or paste direct image URL (e.g. https://...)"
                                className="w-full px-4 py-2.5 bg-slate-50 border border-slate-200 rounded-xl text-xs font-mono focus:outline-hidden focus:ring-2 focus:ring-sky-500 focus:bg-white"
                            />
                            {thumbnail && (
                                <button
                                    type="button"
                                    onClick={() => setThumbnail('')}
                                    className="absolute right-2.5 top-2.5 text-xs text-rose-500 hover:text-rose-700 font-semibold px-1.5 py-0.5 rounded bg-rose-50"
                                >
                                    Remove
                                </button>
                            )}
                        </div>

                        {/* Live Image Preview */}
                        {thumbnail && (
                            <div className="relative rounded-2xl border border-slate-200 bg-slate-50 p-2 max-w-sm overflow-hidden group">
                                <div className="aspect-video w-full rounded-xl overflow-hidden bg-slate-200 relative">
                                    <img
                                        src={thumbnail}
                                        alt="Thumbnail Preview"
                                        className="w-full h-full object-cover"
                                        onError={(e) => {
                                            const target = e.target as HTMLImageElement;
                                            if (!target.dataset.fallback && thumbnail.includes('/storage/')) {
                                                target.dataset.fallback = 'true';
                                                const path = thumbnail.substring(thumbnail.indexOf('/storage/'));
                                                target.src = path;
                                                return;
                                            }
                                            target.style.display = 'none';
                                        }}
                                    />
                                    <div className="absolute top-2 right-2 flex items-center gap-1.5">
                                        <a
                                            href={thumbnail}
                                            target="_blank"
                                            rel="noopener noreferrer"
                                            className="p-1.5 bg-white/90 hover:bg-white rounded-lg text-slate-700 shadow-sm transition"
                                            title="Open in new tab"
                                        >
                                            <ExternalLink className="w-3.5 h-3.5" />
                                        </a>
                                        <button
                                            type="button"
                                            onClick={() => setThumbnail('')}
                                            className="p-1.5 bg-rose-50 hover:bg-rose-100 rounded-lg text-rose-600 shadow-sm transition"
                                            title="Delete thumbnail"
                                        >
                                            <Trash2 className="w-3.5 h-3.5" />
                                        </button>
                                    </div>
                                </div>
                                <p className="text-[10px] text-slate-500 mt-1.5 text-center truncate px-2 font-mono">
                                    {thumbnail}
                                </p>
                            </div>
                        )}
                    </div>

                    {/* Pricing */}
                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div>
                            <label className="block text-xs font-bold text-slate-700 mb-1.5">
                                Regular Price (৳) - Enter 0 for Free
                            </label>
                            <input
                                type="number"
                                min={0}
                                required
                                value={price}
                                onChange={(e) => setPrice(e.target.value)}
                                className="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl text-sm focus:outline-hidden focus:ring-2 focus:ring-sky-500 focus:bg-white"
                            />
                        </div>

                        <div>
                            <label className="block text-xs font-bold text-slate-700 mb-1.5">
                                Sale Price (৳) - Optional
                            </label>
                            <input
                                type="number"
                                min={0}
                                value={salePrice}
                                onChange={(e) => setSalePrice(e.target.value)}
                                placeholder="Discounted price (must be less than regular price)"
                                className="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl text-sm focus:outline-hidden focus:ring-2 focus:ring-sky-500 focus:bg-white"
                            />
                        </div>
                    </div>

                    {/* Admission Count & Class Start Date */}
                    <div className="p-5 rounded-2xl bg-indigo-50/40 border border-indigo-100 space-y-4">
                        <div className="flex items-center justify-between">
                            <div className="flex items-center gap-2">
                                <GraduationCap className="w-5 h-5 text-indigo-600" />
                                <h3 className="text-sm font-bold text-slate-800">
                                    ব্যাজ ও সময়সূচী (ভর্তি সংখ্যা ও ক্লাস শুরু)
                                </h3>
                            </div>
                            <span className="text-[11px] font-semibold text-indigo-700 bg-indigo-100/70 px-2.5 py-0.5 rounded-full">
                                কোর্স পেজ ব্যাজ
                            </span>
                        </div>
                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                            <div>
                                <label className="block text-xs font-bold text-slate-700 mb-1.5 flex items-center gap-1.5">
                                    <Users className="w-3.5 h-3.5 text-indigo-600" />
                                    <span>ভর্তি সংখ্যা (বেস/ফেক কাউন্ট)</span>
                                </label>
                                <input
                                    type="number"
                                    min={0}
                                    value={fakeEnrollmentCount}
                                    onChange={(e) => setFakeEnrollmentCount(e.target.value)}
                                    placeholder="যেমন: 157 (আসল ভর্তির সাথে যোগ হবে)"
                                    className="w-full px-4 py-2.5 bg-white border border-slate-200 rounded-xl text-sm focus:outline-hidden focus:ring-2 focus:ring-indigo-500"
                                />
                                <p className="text-[11px] text-slate-400 mt-1">
                                    কোর্স পেজে ভর্তিকৃত মোট শিক্ষার্থী দেখানোর জন্য এই সংখ্যা ব্যবহৃত হবে।
                                </p>
                            </div>

                            <div>
                                <label className="block text-xs font-bold text-slate-700 mb-1.5 flex items-center gap-1.5">
                                    <Calendar className="w-3.5 h-3.5 text-indigo-600" />
                                    <span>ক্লাস শুরু (তারিখ বা স্ট্যাটাস)</span>
                                </label>
                                <input
                                    type="text"
                                    value={classStartsAt}
                                    onChange={(e) => setClassStartsAt(e.target.value)}
                                    placeholder="যেমন: Nov 09, 2026 অথবা ভর্তি চলছে"
                                    className="w-full px-4 py-2.5 bg-white border border-slate-200 rounded-xl text-sm focus:outline-hidden focus:ring-2 focus:ring-indigo-500"
                                />
                                <p className="text-[11px] text-slate-400 mt-1">
                                    ক্যালেন্ডার ব্যাজে ক্লাস শুরুর তারিখ বা স্ট্যাটাস প্রদর্শিত হবে।
                                </p>
                            </div>
                        </div>
                    </div>

                    {/* Coupon, Countdown & How to Buy Video (Matches user reference card) */}
                    {/* Coupon, Countdown & Promotion Section */}
                    <div className="p-5 rounded-2xl bg-indigo-50/50 border border-indigo-200/80 space-y-4">
                        <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                            <div className="flex items-center gap-2">
                                <Tag className="w-5 h-5 text-indigo-600" />
                                <div>
                                    <h3 className="text-sm font-bold text-slate-800">
                                        কুপন অফার ও কাউন্টডাউন টাইমার (কোর্স কার্ড প্রমোশন)
                                    </h3>
                                    <p className="text-xs text-slate-500">
                                        কোর্স পেজের সাইডবারে কুপন ডিসকাউন্ট ও লাইভ টাইমার বক্স দেখানোর জন্য চালু করুন।
                                    </p>
                                </div>
                            </div>
                            <label className="relative inline-flex items-center cursor-pointer shrink-0">
                                <input
                                    type="checkbox"
                                    checked={enableDiscountTimer}
                                    onChange={(e) => setEnableDiscountTimer(e.target.checked)}
                                    className="sr-only peer"
                                />
                                <div className="w-11 h-6 bg-slate-300 peer-focus:outline-hidden rounded-full peer peer-checked:after:translate-x-full peer-checked:after:border-white after:content-[''] after:absolute after:top-[2px] after:left-[2px] after:bg-white after:border-slate-300 after:border after:rounded-full after:h-5 after:w-5 after:transition-all peer-checked:bg-indigo-600"></div>
                                <span className="ml-2.5 text-xs font-bold text-slate-700">
                                    {enableDiscountTimer ? 'টাইমার সক্রিয় (ON)' : 'টাইমার বন্ধ (OFF)'}
                                </span>
                            </label>
                        </div>

                        {enableDiscountTimer && (
                            <div className="pt-2 border-t border-indigo-100">
                                <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                    <div>
                                        <label className="block text-xs font-bold text-slate-700 mb-1.5 flex items-center gap-1.5">
                                            <Tag className="w-3.5 h-3.5 text-indigo-600" />
                                            <span>কুপন কোড (Coupon Code)</span>
                                        </label>
                                        <input
                                            type="text"
                                            value={couponCode}
                                            onChange={(e) => setCouponCode(e.target.value.toUpperCase())}
                                            placeholder="যেমন: ACPPOWERPLAY500"
                                            className="w-full px-4 py-2.5 bg-white border border-slate-200 rounded-xl text-sm font-mono font-bold uppercase focus:outline-hidden focus:ring-2 focus:ring-indigo-500"
                                        />
                                        <p className="text-[11px] text-slate-400 mt-1">
                                            শিক্ষার্থীরা সাইডবার থেকে এই কোডে 'প্রয়োগ করো' ক্লিক করে সরাসরি ডিসকাউন্ট নিতে পারবে।
                                        </p>
                                    </div>

                                    <div>
                                        <label className="block text-xs font-bold text-slate-700 mb-1.5 flex items-center gap-1.5">
                                            <Zap className="w-3.5 h-3.5 text-indigo-600" />
                                            <span>ছাড়ের লেখা (Discount Text)</span>
                                        </label>
                                        <input
                                            type="text"
                                            value={couponDiscountText}
                                            onChange={(e) => setCouponDiscountText(e.target.value)}
                                            placeholder="যেমন: ৳২৪০০ ছাড় (খালি রাখলে ছাড়ের পরিমাণ অটো দেখাবে)"
                                            className="w-full px-4 py-2.5 bg-white border border-slate-200 rounded-xl text-sm focus:outline-hidden focus:ring-2 focus:ring-indigo-500"
                                        />
                                        <p className="text-[11px] text-slate-400 mt-1">
                                            কুপন কোডের পাশে ছাড়ের বিবরণ দেখাবে (যেমন: ৳২৪০০ ছাড়)।
                                        </p>
                                    </div>

                                    <div className="sm:col-span-2">
                                        <label className="block text-xs font-bold text-slate-700 mb-1.5 flex items-center gap-1.5">
                                            <Clock className="w-3.5 h-3.5 text-indigo-600" />
                                            <span>অফার শেষের তারিখ ও সময় (কাউন্টডাউন টাইমার)</span>
                                        </label>
                                        <input
                                            type="datetime-local"
                                            value={discountDeadline}
                                            onChange={(e) => setDiscountDeadline(e.target.value)}
                                            className="w-full px-4 py-2.5 bg-white border border-slate-200 rounded-xl text-sm focus:outline-hidden focus:ring-2 focus:ring-indigo-500"
                                        />
                                        <p className="text-[11px] text-slate-400 mt-1">
                                            দিন, ঘণ্টা, মিনিট ও সেকেন্ড এর লাইভ কাউন্টডাউন চলার জন্য শেষ সময় দিন।
                                        </p>
                                    </div>
                                </div>
                            </div>
                        )}

                        <div className="pt-2 border-t border-indigo-100">
                            <label className="block text-xs font-bold text-slate-700 mb-1.5 flex items-center gap-1.5">
                                <PlayCircle className="w-3.5 h-3.5 text-indigo-600" />
                                <span>'কোর্সটি কীভাবে কিনবেন' ভিডিও লিংক</span>
                            </label>
                            <input
                                type="text"
                                value={howToBuyUrl}
                                onChange={(e) => setHowToBuyUrl(e.target.value)}
                                placeholder="যেমন: https://www.youtube.com/watch?v=..."
                                className="w-full px-4 py-2.5 bg-white border border-slate-200 rounded-xl text-sm focus:outline-hidden focus:ring-2 focus:ring-indigo-500"
                            />
                            <p className="text-[11px] text-slate-400 mt-1">
                                বাটনে ক্লিক করলে ভিডিওটি পপআপে প্লে হবে।
                            </p>
                        </div>
                    </div>

                    {/* Course Outline & Custom Action Buttons */}
                    <div className="p-5 rounded-2xl bg-slate-50 border border-slate-200 space-y-4">
                        <div className="flex items-center justify-between">
                            <div className="flex items-center gap-2">
                                <FileText className="w-5 h-5 text-sky-600" />
                                <div>
                                    <h3 className="text-sm font-bold text-slate-800">
                                        কোর্স আউটলাইন ও কাস্টম বাটন
                                    </h3>
                                    <p className="text-[11px] text-slate-500">
                                        কোর্স বিস্তারিত পেজের সাইডবারে "কোর্সটি কিনুন" বাটনের নিচে এই বাটনগুলো দেখাবে।
                                    </p>
                                </div>
                            </div>
                            <button
                                type="button"
                                onClick={handleAddActionButton}
                                className="inline-flex items-center gap-1 px-3 py-1.5 rounded-lg bg-sky-600 hover:bg-sky-700 text-white text-xs font-bold shadow-xs transition cursor-pointer"
                            >
                                <Plus className="w-3.5 h-3.5" />
                                <span>+ নতুন বাটন যোগ করুন</span>
                            </button>
                        </div>

                        <div className="space-y-3">
                            {actionButtons.map((btn) => (
                                <div
                                    key={btn.id}
                                    className="p-3.5 bg-white rounded-xl border border-slate-200 space-y-3 shadow-2xs"
                                >
                                    <div className="flex flex-col sm:flex-row items-stretch sm:items-center gap-3">
                                        {/* Button Label */}
                                        <div className="flex-1">
                                            <label className="block text-[11px] font-bold text-slate-600 mb-1">
                                                বাটন নাম (যেমন: কোর্স আউটলাইন / কোর্সটি কীভাবে কিনবেন)
                                            </label>
                                            <input
                                                type="text"
                                                value={btn.label}
                                                onChange={(e) => handleUpdateButton(btn.id, { label: e.target.value })}
                                                placeholder="বাটনের নাম লিখুন"
                                                className="w-full px-3 py-2 bg-slate-50 border border-slate-200 rounded-lg text-xs font-bold text-slate-800 focus:outline-hidden focus:ring-2 focus:ring-sky-500 focus:bg-white"
                                            />
                                        </div>

                                        {/* Type Selector: File Upload vs Link */}
                                        <div className="w-full sm:w-48">
                                            <label className="block text-[11px] font-bold text-slate-600 mb-1">
                                                টাইপ
                                            </label>
                                            <div className="inline-flex p-0.5 bg-slate-100 rounded-lg border border-slate-200 w-full">
                                                <button
                                                    type="button"
                                                    onClick={() => handleUpdateButton(btn.id, { type: 'file' })}
                                                    className={`flex-1 py-1.5 text-xs font-bold rounded-md transition cursor-pointer ${btn.type === 'file'
                                                        ? 'bg-white text-sky-700 shadow-2xs'
                                                        : 'text-slate-600 hover:text-slate-900'
                                                        }`}
                                                >
                                                    File Upload
                                                </button>
                                                <button
                                                    type="button"
                                                    onClick={() => handleUpdateButton(btn.id, { type: 'link' })}
                                                    className={`flex-1 py-1.5 text-xs font-bold rounded-md transition cursor-pointer ${btn.type === 'link'
                                                        ? 'bg-white text-sky-700 shadow-2xs'
                                                        : 'text-slate-600 hover:text-slate-900'
                                                        }`}
                                                >
                                                    Link
                                                </button>
                                            </div>
                                        </div>

                                        {/* Delete Button */}
                                        <div className="sm:pt-5 flex items-center justify-end">
                                            <button
                                                type="button"
                                                onClick={() => handleRemoveActionButton(btn.id)}
                                                className="p-2 rounded-lg text-rose-500 hover:bg-rose-50 transition cursor-pointer"
                                                title="Remove button"
                                            >
                                                <Trash2 className="w-4 h-4" />
                                            </button>
                                        </div>
                                    </div>

                                    {/* Content based on type */}
                                    {btn.type === 'file' ? (
                                        <div className="flex flex-col sm:flex-row items-stretch sm:items-center gap-3 pt-1 border-t border-slate-100">
                                            <input
                                                type="file"
                                                id={`file-btn-${btn.id}`}
                                                className="hidden"
                                                onChange={(e) => handleUploadButtonFile(e, btn.id)}
                                            />
                                            <label
                                                htmlFor={`file-btn-${btn.id}`}
                                                className="inline-flex items-center justify-center gap-2 px-3 py-2 bg-slate-100 hover:bg-slate-200 text-slate-700 rounded-lg text-xs font-bold cursor-pointer transition shrink-0"
                                            >
                                                <Upload className="w-3.5 h-3.5" />
                                                <span>
                                                    {uploadingButtonFileId === btn.id ? 'Uploading...' : 'ফাইল আপলোড করুন (PDF/Doc/Image)'}
                                                </span>
                                            </label>

                                            {btn.url ? (
                                                <div className="flex-1 flex items-center justify-between px-3 py-1.5 bg-emerald-50 rounded-lg border border-emerald-200 text-xs">
                                                    <span className="font-medium text-emerald-800 truncate max-w-xs">
                                                        {btn.file_name || btn.url}
                                                    </span>
                                                    <a
                                                        href={btn.url}
                                                        target="_blank"
                                                        rel="noopener noreferrer"
                                                        className="text-emerald-700 hover:underline font-bold inline-flex items-center gap-1 ml-2"
                                                    >
                                                        ভিউ <ExternalLink className="w-3 h-3" />
                                                    </a>
                                                </div>
                                            ) : (
                                                <span className="text-xs text-slate-400">কোনো ফাইল এখনও আপলোড করা হয়নি</span>
                                            )}
                                        </div>
                                    ) : (
                                        <div className="pt-1 border-t border-slate-100">
                                            <input
                                                type="url"
                                                value={btn.url}
                                                onChange={(e) => handleUpdateButton(btn.id, { url: e.target.value })}
                                                placeholder="https://drive.google.com/... বা লিঙ্ক দিন"
                                                className="w-full px-3 py-2 bg-slate-50 border border-slate-200 rounded-lg text-xs font-mono text-slate-700 focus:outline-hidden focus:ring-2 focus:ring-sky-500 focus:bg-white"
                                            />
                                        </div>
                                    )}
                                </div>
                            ))}

                            {actionButtons.length === 0 && (
                                <p className="text-xs text-slate-400 text-center py-3 bg-white rounded-xl border border-dashed border-slate-200">
                                    কোনো পাবলিক অ্যাকশন বাটন নেই। উপরে "+ নতুন বাটন যোগ করুন" এ ক্লিক করুন।
                                </p>
                            )}
                        </div>
                    </div>

                    {/* Enrolled Students Action Buttons & Community Groups */}
                    <div className="p-5 rounded-2xl bg-gradient-to-br from-indigo-50/70 via-white to-sky-50/50 border border-indigo-200 space-y-4">
                        <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                            <div className="flex items-center gap-2.5">
                                <div className="p-2.5 bg-indigo-100 rounded-xl text-indigo-700 shrink-0">
                                    <KeyRound className="w-5 h-5" />
                                </div>
                                <div>
                                    <h3 className="text-sm font-bold text-slate-900 flex items-center gap-2">
                                        <span>এনরোল্ড শিক্ষার্থী বাটন ও অ্যাক্সেস কি (Enrolled Students Only)</span>
                                        <span className="px-2 py-0.5 rounded-full text-[10px] font-bold bg-indigo-100 text-indigo-700 border border-indigo-200">
                                            Private / Dashboard
                                        </span>
                                    </h3>
                                    <p className="text-[11px] text-slate-500 mt-0.5">
                                        কোর্সটি কেনার পর শিক্ষার্থী তার ড্যাশবোর্ড থেকে "আমার কোর্স"-এ গেলে এই বাটনগুলো ও তার ইউনিক অ্যাক্সেস কি দেখতে পারবে (যেমন: Join our Facebook Discussion Group)।
                                    </p>
                                </div>
                            </div>
                            <button
                                type="button"
                                onClick={handleAddEnrolledButton}
                                className="inline-flex items-center justify-center gap-1.5 px-3.5 py-2 rounded-xl bg-indigo-600 hover:bg-indigo-700 text-white text-xs font-bold shadow-xs transition cursor-pointer shrink-0"
                            >
                                <Plus className="w-4 h-4" />
                                <span>+ নতুন গ্রুপ বাটন যোগ করুন</span>
                            </button>
                        </div>

                        <div className="space-y-3">
                            {enrolledButtons.map((btn) => (
                                <div
                                    key={btn.id}
                                    className="p-4 bg-white rounded-xl border border-indigo-150 space-y-3 shadow-2xs"
                                >
                                    <div className="flex items-center justify-between gap-3">
                                        <div className="flex-1">
                                            <label className="block text-[11px] font-bold text-slate-700 mb-1">
                                                বাটনের নাম (যেমন: Join our Facebook Discussion Group / Telegram Group)
                                            </label>
                                            <input
                                                type="text"
                                                value={btn.label}
                                                onChange={(e) => handleUpdateEnrolledButton(btn.id, { label: e.target.value })}
                                                placeholder="বাটনের নাম লিখুন"
                                                className="w-full px-3 py-2 bg-slate-50 border border-slate-200 rounded-lg text-xs font-bold text-slate-800 focus:outline-hidden focus:ring-2 focus:ring-indigo-500 focus:bg-white"
                                            />
                                        </div>

                                        <button
                                            type="button"
                                            onClick={() => handleRemoveEnrolledButton(btn.id)}
                                            className="p-2 text-slate-400 hover:text-rose-600 hover:bg-rose-50 rounded-lg transition cursor-pointer shrink-0 mt-5"
                                            title="বাটন ডিলিট করুন"
                                        >
                                            <Trash2 className="w-4 h-4" />
                                        </button>
                                    </div>

                                    {/* URL Input */}
                                    <div>
                                        <label className="block text-[11px] font-bold text-slate-700 mb-1">
                                            গ্রুপ বা ডিসকাশন লিংক (Facebook / Telegram / Discord / WhatsApp URL)
                                        </label>
                                        <input
                                            type="url"
                                            value={btn.url}
                                            onChange={(e) => handleUpdateEnrolledButton(btn.id, { url: e.target.value })}
                                            placeholder="https://facebook.com/groups/your-group-name"
                                            className="w-full px-3 py-2 bg-slate-50 border border-slate-200 rounded-lg text-xs font-mono text-slate-700 focus:outline-hidden focus:ring-2 focus:ring-indigo-500 focus:bg-white"
                                        />
                                    </div>

                                    {/* Access Key Toggle */}
                                    <div className="pt-2 border-t border-slate-100 flex flex-col sm:flex-row sm:items-center justify-between gap-2 bg-slate-50/70 p-2.5 rounded-lg">
                                        <label className="flex items-center gap-2 cursor-pointer select-none">
                                            <input
                                                type="checkbox"
                                                checked={Boolean(btn.requires_access_key)}
                                                onChange={(e) => handleUpdateEnrolledButton(btn.id, { requires_access_key: e.target.checked })}
                                                className="w-4 h-4 rounded text-indigo-600 focus:ring-indigo-500 cursor-pointer"
                                            />
                                            <span className="text-xs font-bold text-slate-800 flex items-center gap-1.5">
                                                <Key className="w-3.5 h-3.5 text-amber-500" />
                                                <span>এই বাটনের জন্য শিক্ষার্থীর অ্যাক্সেস কি (Access Key) প্রয়োজন?</span>
                                            </span>
                                        </label>
                                        {btn.requires_access_key ? (
                                            <span className="text-[11px] font-bold text-amber-800 bg-amber-50 px-2.5 py-1 rounded-lg border border-amber-200 shrink-0">
                                                🔑 অ্যাক্সেস কি সক্রিয় (Verification Key On)
                                            </span>
                                        ) : (
                                            <span className="text-[11px] text-slate-400">
                                                সরাসরি গ্রুপে প্রবেশ করতে পারবে
                                            </span>
                                        )}
                                    </div>
                                </div>
                            ))}

                            {enrolledButtons.length === 0 && (
                                <p className="text-xs text-slate-400 text-center py-4 bg-white rounded-xl border border-dashed border-indigo-200">
                                    কোনো প্রাইভেট গ্রুপ বা এনরোল্ড শিক্ষার্থী বাটন তৈরি করা হয়নি। উপরে "+ নতুন গ্রুপ বাটন যোগ করুন" এ ক্লিক করুন।
                                </p>
                            )}
                        </div>
                    </div>

                    {/* Course Features Checklist */}
                    <div className="p-5 rounded-2xl bg-slate-50 border border-slate-200 space-y-4">
                        <div className="flex items-center justify-between">
                            <div className="flex items-center gap-2">
                                <CheckCircle2 className="w-5 h-5 text-emerald-600" />
                                <div>
                                    <h3 className="text-sm font-bold text-slate-800">
                                        কোর্স ফিচারসমূহ (Course Features)
                                    </h3>
                                    <p className="text-[11px] text-slate-500">
                                        কোর্স পেজের সাইডবারে এই সুবিধাগুলো চেকলিস্ট আকারে দেখাবে।
                                    </p>
                                </div>
                            </div>
                            <button
                                type="button"
                                onClick={() => setFeatures(DEFAULT_FEATURES)}
                                className="text-xs text-sky-600 hover:text-sky-700 font-semibold hover:underline cursor-pointer"
                            >
                                ডিফল্ট ফিচার রিস্টোর করুন
                            </button>
                        </div>

                        {/* List of features */}
                        <div className="space-y-2">
                            {features.map((feat, idx) => (
                                <div key={idx} className="flex items-center gap-2">
                                    <CheckCircle2 className="w-4 h-4 text-emerald-500 shrink-0" />
                                    <input
                                        type="text"
                                        value={feat}
                                        onChange={(e) => handleFeatureChange(idx, e.target.value)}
                                        className="flex-1 px-3 py-2 bg-white border border-slate-200 rounded-lg text-xs font-medium text-slate-700 focus:outline-hidden focus:ring-2 focus:ring-emerald-500"
                                    />
                                    <button
                                        type="button"
                                        onClick={() => handleRemoveFeature(idx)}
                                        className="p-1.5 text-slate-400 hover:text-rose-600 rounded-lg hover:bg-rose-50 transition cursor-pointer"
                                        title="Delete feature"
                                    >
                                        <Trash2 className="w-3.5 h-3.5" />
                                    </button>
                                </div>
                            ))}

                            {/* Add new feature input */}
                            <div className="flex items-center gap-2 pt-2">
                                <input
                                    type="text"
                                    value={newFeatureText}
                                    onChange={(e) => setNewFeatureText(e.target.value)}
                                    onKeyDown={(e) => {
                                        if (e.key === 'Enter') {
                                            e.preventDefault();
                                            handleAddFeature();
                                        }
                                    }}
                                    placeholder="নতুন ফিচার লিখুন (যেমন: লাইভ সাপোর্ট ও ডিসকাশন গ্রুপ)..."
                                    className="flex-1 px-3 py-2 bg-white border border-slate-300 rounded-lg text-xs placeholder-slate-400 focus:outline-hidden focus:ring-2 focus:ring-emerald-500"
                                />
                                <button
                                    type="button"
                                    onClick={handleAddFeature}
                                    className="px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold rounded-lg shadow-xs transition flex items-center gap-1 shrink-0 cursor-pointer"
                                >
                                    <Plus className="w-3.5 h-3.5" />
                                    <span>যোগ করুন</span>
                                </button>
                            </div>
                        </div>
                    </div>

                    {/* Course FAQs */}
                    <div className="p-5 rounded-2xl bg-slate-50 border border-slate-200 space-y-4">
                        <div className="flex items-center justify-between gap-3 flex-wrap">
                            <div className="flex items-center gap-2">
                                <HelpCircle className="w-5 h-5 text-sky-600" />
                                <div>
                                    <h3 className="text-sm font-bold text-slate-800">
                                        কোর্স FAQ
                                    </h3>
                                    <p className="text-[11px] text-slate-500">
                                        যত খুশি প্রশ্ন ও উত্তর যোগ করুন — কোর্স পেজে মেন্টর সমূহ এবং ক্লাসের তালিকার মাঝে এগুলো দেখাবে।
                                    </p>
                                </div>
                            </div>
                            <button
                                type="button"
                                onClick={handleAddFaq}
                                className="px-3.5 py-2 bg-sky-600 hover:bg-sky-700 text-white text-xs font-bold rounded-lg shadow-xs transition flex items-center gap-1.5 shrink-0 cursor-pointer"
                            >
                                <Plus className="w-3.5 h-3.5" />
                                <span>নতুন FAQ যোগ করুন</span>
                            </button>
                        </div>

                        {faqs.length === 0 ? (
                            <p className="text-xs text-slate-400 py-2">
                                এখনো কোনো FAQ যোগ করা হয়নি। প্রয়োজন অনুযায়ী উপরে "নতুন FAQ যোগ করুন" বাটনে ক্লিক করে লিখতে পারেন।
                            </p>
                        ) : (
                            <div className="space-y-3">
                                {faqs.map((faq, idx) => (
                                    <div key={idx} className="p-4 bg-white border border-slate-200 rounded-xl space-y-2.5">
                                        <div className="flex items-center justify-between gap-2">
                                            <span className="text-[11px] font-bold text-slate-500">
                                                প্রশ্ন #{idx + 1}
                                            </span>
                                            <button
                                                type="button"
                                                onClick={() => handleRemoveFaq(idx)}
                                                className="p-1.5 text-slate-400 hover:text-rose-600 rounded-lg hover:bg-rose-50 transition cursor-pointer"
                                                title="মুছে ফেলুন"
                                            >
                                                <Trash2 className="w-3.5 h-3.5" />
                                            </button>
                                        </div>
                                        <input
                                            type="text"
                                            value={faq.question}
                                            onChange={(e) => handleFaqChange(idx, 'question', e.target.value)}
                                            placeholder="প্রশ্ন লিখুন..."
                                            className="w-full px-3 py-2 bg-slate-50 border border-slate-200 rounded-lg text-xs font-semibold text-slate-800 focus:outline-hidden focus:ring-2 focus:ring-sky-500"
                                        />
                                        <textarea
                                            rows={3}
                                            value={faq.answer}
                                            onChange={(e) => handleFaqChange(idx, 'answer', e.target.value)}
                                            placeholder="উত্তর লিখুন..."
                                            className="w-full px-3 py-2 bg-slate-50 border border-slate-200 rounded-lg text-xs text-slate-700 focus:outline-hidden focus:ring-2 focus:ring-sky-500 resize-y"
                                        />
                                    </div>
                                ))}
                            </div>
                        )}
                    </div>

                    {/* Multi-Teacher / Admin Assignment */}
                    <div className="space-y-2">
                        <label className="block text-xs font-bold text-slate-700">
                            Assign Instructors (Select teachers or admins)
                        </label>
                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-3 max-h-48 overflow-y-auto p-3 bg-slate-50 rounded-2xl border border-slate-200">
                            {allTeachers.map((teacher) => {
                                const isSelected = selectedTeacherIds.includes(teacher.id);
                                return (
                                    <div
                                        key={teacher.id}
                                        onClick={() => toggleTeacher(teacher.id)}
                                        className={`p-3 rounded-xl border flex items-center justify-between cursor-pointer transition-all ${isSelected
                                            ? 'bg-sky-50 border-sky-400 text-sky-900 font-bold'
                                            : 'bg-white border-slate-200 text-slate-700 hover:border-slate-300'
                                            }`}
                                    >
                                        <div className="text-xs truncate mr-2">
                                            <div className="flex items-center gap-1.5">
                                                <span className="truncate">{teacher.name}</span>
                                                {teacher.role === 'admin' && (
                                                    <span className="px-1.5 py-0.5 rounded bg-indigo-100 text-indigo-700 text-[9px] font-bold uppercase shrink-0">
                                                        Admin
                                                    </span>
                                                )}
                                            </div>
                                            <div className="text-[10px] text-slate-400 font-mono">{teacher.phone}</div>
                                        </div>
                                        {isSelected && <CheckCircle2 className="w-4 h-4 text-sky-600 shrink-0" />}
                                    </div>
                                );
                            })}
                        </div>
                    </div>

                    {/* Categories */}
                    <div className="space-y-2">
                        <div className="flex items-center justify-between">
                            <label className="block text-xs font-bold text-slate-700">
                                Select Course Categories (Select one or more categories)
                            </label>
                            <Link
                                to="/admin/courses/categories"
                                target="_blank"
                                className="text-xs font-semibold text-sky-600 hover:text-sky-700 hover:underline"
                            >
                                + Create New Category
                            </Link>
                        </div>
                        {allCategories.length === 0 ? (
                            <div className="p-4 bg-slate-50 border border-slate-200 rounded-xl text-xs text-slate-500">
                                No categories found. Please create categories from the{' '}
                                <Link to="/admin/courses/categories" className="text-sky-600 font-bold underline">
                                    Course Categories
                                </Link>{' '}
                                page.
                            </div>
                        ) : (
                            <div ref={categoryDropdownRef} className="relative">
                                <button
                                    type="button"
                                    onClick={() => setCategoryDropdownOpen((prev) => !prev)}
                                    className="w-full min-h-[48px] px-4 py-2.5 bg-slate-50 border border-slate-200 hover:border-slate-300 focus:outline-hidden focus:ring-2 focus:ring-sky-500 rounded-xl text-sm flex items-center justify-between gap-2 text-left cursor-pointer transition-colors"
                                >
                                    <div className="flex flex-wrap items-center gap-1.5 flex-1 min-w-0">
                                        {selectedCategoryIds.length === 0 ? (
                                            <span className="text-slate-400 font-medium">
                                                ক্যাটাগরি সিলেক্ট করুন...
                                            </span>
                                        ) : (
                                            allCategories
                                                .filter((cat) => selectedCategoryIds.includes(cat.id))
                                                .map((cat) => (
                                                    <span
                                                        key={cat.id}
                                                        className="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg bg-sky-100 text-sky-800 border border-sky-200 text-xs font-bold"
                                                    >
                                                        <span>{cat.name}</span>
                                                        <span
                                                            role="button"
                                                            tabIndex={0}
                                                            onClick={(e) => {
                                                                e.stopPropagation();
                                                                toggleCategory(cat.id);
                                                            }}
                                                            onKeyDown={(e) => {
                                                                if (e.key === 'Enter' || e.key === ' ') {
                                                                    e.preventDefault();
                                                                    e.stopPropagation();
                                                                    toggleCategory(cat.id);
                                                                }
                                                            }}
                                                            className="hover:text-rose-600 cursor-pointer"
                                                            aria-label={`Remove ${cat.name}`}
                                                        >
                                                            <X className="w-3 h-3" />
                                                        </span>
                                                    </span>
                                                ))
                                        )}
                                    </div>
                                    <ChevronDown
                                        className={`w-4 h-4 text-slate-500 shrink-0 transition-transform duration-150 ${
                                            categoryDropdownOpen ? 'rotate-180' : ''
                                        }`}
                                    />
                                </button>

                                {categoryDropdownOpen && (
                                    <div className="absolute z-30 mt-2 w-full bg-white border border-slate-200 rounded-xl shadow-xl max-h-64 overflow-y-auto divide-y divide-slate-100">
                                        {allCategories.map((cat) => {
                                            const isSelected = selectedCategoryIds.includes(cat.id);
                                            return (
                                                <label
                                                    key={cat.id}
                                                    className={`flex items-center gap-3 px-4 py-2.5 cursor-pointer text-xs sm:text-sm font-semibold transition-colors ${
                                                        isSelected
                                                            ? 'bg-sky-50/80 text-sky-900'
                                                            : 'text-slate-700 hover:bg-slate-50'
                                                    }`}
                                                >
                                                    <input
                                                        type="checkbox"
                                                        checked={isSelected}
                                                        onChange={() => toggleCategory(cat.id)}
                                                        className="w-4 h-4 rounded border-slate-300 text-sky-600 focus:ring-sky-500 cursor-pointer"
                                                    />
                                                    <span className="flex-1 truncate">{cat.name}</span>
                                                </label>
                                            );
                                        })}
                                    </div>
                                )}
                            </div>
                        )}
                        <p className="text-[11px] text-slate-400">
                            Courses on the homepage will be filtered by selected categories.
                        </p>
                    </div>

                    {/* Status */}
                    <div>
                        <label className="block text-xs font-bold text-slate-700 mb-1.5">
                            Publication Status
                        </label>
                        <select
                            value={status}
                            onChange={(e) => setStatus(e.target.value as any)}
                            className="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl text-sm font-semibold text-slate-800 focus:outline-hidden focus:ring-2 focus:ring-sky-500"
                        >
                            <option value="draft">Draft (Hidden from website)</option>
                            <option value="published">Published (Visible to public on website)</option>
                            <option value="archived">Archived</option>
                        </select>
                    </div>

                    <div className="pt-4 flex items-center justify-end gap-3">
                        <Link
                            to="/admin/courses"
                            className="px-6 py-3 rounded-xl border border-slate-200 text-slate-700 font-bold text-sm hover:bg-slate-50 transition-colors"
                        >
                            Cancel
                        </Link>
                        <button
                            type="submit"
                            disabled={saving}
                            className="px-8 py-3 rounded-xl bg-sky-600 hover:bg-sky-700 text-white font-bold text-sm shadow-lg shadow-sky-600/30 flex items-center gap-2 transition-all disabled:opacity-50"
                        >
                            <Save className="w-4 h-4" />
                            <span>{saving ? 'Saving...' : 'Save Course'}</span>
                        </button>
                    </div>
                </form>
            </div>

            {/* Media Picker Modal */}
            <MediaPickerModal
                isOpen={isMediaModalOpen}
                onClose={() => setIsMediaModalOpen(false)}
                onSelect={(url) => setThumbnail(url)}
                filterType="image"
                title="Select Thumbnail for Course"
            />
        </div>
    );
};