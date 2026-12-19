import React, { useEffect, useState } from 'react';
import { apiClient, getImageUrl } from '../../api/client';
import { SuccessShowcaseItem } from '../../types';
import { MediaPickerModal } from '../../components/shared/MediaPickerModal';
import { Modal } from '../../components/ui/Modal';
import {
    Plus,
    Trash2,
    Edit3,
    Loader2,
    Video,
    MessageSquareQuote,
    Award,
    Image as ImageIcon,
    Eye,
    EyeOff,
    Play
} from 'lucide-react';

type ShowcaseCategory = 'testimonial' | 'review' | 'result';

const CATEGORY_OPTIONS: { key: ShowcaseCategory; label: string; icon: any }[] = [
    { key: 'testimonial', label: 'টেস্টিমোনিয়াল', icon: Video },
    { key: 'review', label: 'রিভিউ', icon: MessageSquareQuote },
    { key: 'result', label: 'রেজাল্ট', icon: Award },
];

export const AdminSuccessShowcasePage: React.FC = () => {
    const [items, setItems] = useState<SuccessShowcaseItem[]>([]);
    const [loading, setLoading] = useState(true);
    const [filterCategory, setFilterCategory] = useState<'all' | ShowcaseCategory>('all');

    const [modalOpen, setModalOpen] = useState(false);
    const [editingItem, setEditingItem] = useState<SuccessShowcaseItem | null>(null);
    const [saving, setSaving] = useState(false);
    const [mediaPickerOpen, setMediaPickerOpen] = useState(false);

    const [form, setForm] = useState({
        category: 'testimonial' as ShowcaseCategory,
        title: '',
        subtitle: '',
        badge: '',
        image_url: '',
        video_url: '',
        quote: '',
        sort_order: 0,
        is_active: true,
    });

    const fetchItems = async () => {
        try {
            setLoading(true);
            const { data } = await apiClient.get('/admin/success-showcase');
            setItems(Array.isArray(data?.items) ? data.items : []);
        } catch (err) {
            console.error('Failed to load success showcase items', err);
        } finally {
            setLoading(false);
        }
    };

    useEffect(() => {
        fetchItems();
    }, []);

    const openCreateModal = (defaultCat?: ShowcaseCategory) => {
        setEditingItem(null);
        setForm({
            category: defaultCat || (filterCategory === 'all' ? 'testimonial' : filterCategory),
            title: '',
            subtitle: '',
            badge: '',
            image_url: '',
            video_url: '',
            quote: '',
            sort_order: items.length + 1,
            is_active: true,
        });
        setModalOpen(true);
    };

    const openEditModal = (item: SuccessShowcaseItem) => {
        setEditingItem(item);
        setForm({
            category: item.category,
            title: item.title || '',
            subtitle: item.subtitle || '',
            badge: item.badge || '',
            image_url: item.image_url || '',
            video_url: item.video_url || '',
            quote: item.quote || '',
            sort_order: item.sort_order ?? 0,
            is_active: Boolean(item.is_active),
        });
        setModalOpen(true);
    };

    const handleSave = async (e: React.FormEvent) => {
        e.preventDefault();
        setSaving(true);
        try {
            const payload = {
                ...form,
                subtitle: form.subtitle.trim() || null,
                badge: form.badge.trim() || null,
                image_url: form.image_url.trim() || null,
                video_url: form.video_url.trim() || null,
                quote: form.quote.trim() || null,
                sort_order: Number(form.sort_order) || 0,
            };

            if (editingItem) {
                const { data } = await apiClient.put(`/admin/success-showcase/${editingItem.id}`, payload);
                setItems((prev) => prev.map((it) => (it.id === editingItem.id ? data.item : it)));
            } else {
                const { data } = await apiClient.post('/admin/success-showcase', payload);
                setItems((prev) => [...prev, data.item]);
            }
            setModalOpen(false);
        } catch (err: any) {
            alert(err.response?.data?.message || 'সংরক্ষণ করতে সমস্যা হয়েছে।');
        } finally {
            setSaving(false);
        }
    };

    const handleToggleActive = async (item: SuccessShowcaseItem) => {
        try {
            const { data } = await apiClient.put(`/admin/success-showcase/${item.id}`, {
                ...item,
                is_active: !item.is_active,
            });
            setItems((prev) => prev.map((it) => (it.id === item.id ? data.item : it)));
        } catch (err: any) {
            alert(err.response?.data?.message || 'স্ট্যাটাস পরিবর্তন করা যায়নি।');
        }
    };

    const handleDelete = async (item: SuccessShowcaseItem) => {
        if (!window.confirm(`"${item.title}" মুছে ফেলতে চান?`)) return;
        try {
            await apiClient.delete(`/admin/success-showcase/${item.id}`);
            setItems((prev) => prev.filter((it) => it.id !== item.id));
        } catch (err: any) {
            alert(err.response?.data?.message || 'মুছতে সমস্যা হয়েছে।');
        }
    };

    const filteredItems = items.filter((it) => filterCategory === 'all' || it.category === filterCategory);

    const counts = {
        all: items.length,
        testimonial: items.filter((i) => i.category === 'testimonial').length,
        review: items.filter((i) => i.category === 'review').length,
        result: items.filter((i) => i.category === 'result').length,
    };

    return (
        <div className="space-y-6 max-w-6xl mx-auto">
            {/* Header */}
            <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                <div>
                    <h1 className="text-2xl font-black text-slate-900 dark:text-white tracking-tight">
                        সাফল্যের সংক্ষিপ্ত চিত্র ম্যানেজমেন্ট
                    </h1>
                    <p className="text-xs sm:text-sm text-slate-500 dark:text-slate-400 mt-1">
                        হোমপেজের টেস্টিমোনিয়াল, রিভিউ ও রেজাল্ট সেকশনে দেখানোর জন্য আইটেম যুক্ত ও পরিচালনা করুন।
                    </p>
                </div>

                <button
                    type="button"
                    onClick={() => openCreateModal()}
                    className="inline-flex items-center gap-2 px-4 py-2.5 rounded-xl bg-sky-600 hover:bg-sky-700 text-white text-xs sm:text-sm font-bold shadow-sm transition-colors cursor-pointer self-start sm:self-center"
                >
                    <Plus className="w-4 h-4" />
                    <span>নতুন যোগ করুন</span>
                </button>
            </div>

            {/* Category Tabs */}
            <div className="flex flex-wrap items-center gap-2 bg-white dark:bg-slate-900 p-2 rounded-2xl border border-slate-200 dark:border-slate-800 shadow-2xs">
                <button
                    type="button"
                    onClick={() => setFilterCategory('all')}
                    className={`px-4 py-2 rounded-xl text-xs font-bold transition-colors cursor-pointer ${
                        filterCategory === 'all'
                            ? 'bg-slate-900 text-white dark:bg-white dark:text-slate-900'
                            : 'text-slate-600 dark:text-slate-300 hover:bg-slate-100 dark:hover:bg-slate-800'
                    }`}
                >
                    সকল ({counts.all})
                </button>
                {CATEGORY_OPTIONS.map((opt) => {
                    const Icon = opt.icon;
                    const active = filterCategory === opt.key;
                    return (
                        <button
                            key={opt.key}
                            type="button"
                            onClick={() => setFilterCategory(opt.key)}
                            className={`inline-flex items-center gap-1.5 px-4 py-2 rounded-xl text-xs font-bold transition-colors cursor-pointer ${
                                active
                                    ? 'bg-[#e81140] text-white shadow-xs'
                                    : 'text-slate-600 dark:text-slate-300 hover:bg-slate-100 dark:hover:bg-slate-800'
                            }`}
                        >
                            <Icon className="w-3.5 h-3.5" />
                            <span>{opt.label} ({counts[opt.key]})</span>
                        </button>
                    );
                })}
            </div>

            {/* Grid */}
            {loading ? (
                <div className="py-20 flex flex-col items-center justify-center gap-3 text-slate-400">
                    <Loader2 className="w-7 h-7 animate-spin text-sky-600" />
                    <span className="text-xs font-semibold">লোড হচ্ছে...</span>
                </div>
            ) : filteredItems.length === 0 ? (
                <div className="bg-white dark:bg-slate-900 rounded-3xl border border-slate-200 dark:border-slate-800 p-14 text-center space-y-3">
                    <Award className="w-10 h-10 text-slate-300 mx-auto" />
                    <h3 className="text-base font-bold text-slate-800 dark:text-white">কোনো আইটেম পাওয়া যায়নি</h3>
                    <p className="text-xs text-slate-500 dark:text-slate-400">
                        হোমপেজের ক্যারোসেলে দেখানোর জন্য টেস্টিমোনিয়াল, রিভিউ বা রেজাল্ট যোগ করুন।
                    </p>
                    <button
                        type="button"
                        onClick={() => openCreateModal()}
                        className="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-sky-600 hover:bg-sky-700 text-white text-xs font-bold cursor-pointer"
                    >
                        <Plus className="w-3.5 h-3.5" />
                        <span>প্রথম আইটেম যোগ করুন</span>
                    </button>
                </div>
            ) : (
                <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-5">
                    {filteredItems.map((item) => {
                        const catMeta = CATEGORY_OPTIONS.find((c) => c.key === item.category);
                        return (
                            <div
                                key={item.id}
                                className={`bg-white dark:bg-slate-900 rounded-2xl border overflow-hidden shadow-2xs flex flex-col ${
                                    item.is_active
                                        ? 'border-slate-200 dark:border-slate-800'
                                        : 'border-amber-300/70 opacity-75'
                                }`}
                            >
                                <div className="relative h-44 bg-slate-900 overflow-hidden">
                                    {item.image_url ? (
                                        <img
                                            src={getImageUrl(item.image_url)}
                                            alt={item.title}
                                            className="w-full h-full object-cover object-center"
                                        />
                                    ) : (
                                        <div className="w-full h-full flex items-center justify-center bg-gradient-to-br from-slate-800 to-slate-900 text-slate-500">
                                            <ImageIcon className="w-10 h-10" />
                                        </div>
                                    )}
                                    <div className="absolute inset-0 bg-gradient-to-t from-black/75 via-transparent to-transparent" />
                                    <div className="absolute top-3 left-3 flex items-center gap-1.5">
                                        <span className="px-2.5 py-1 rounded-full bg-slate-950/80 text-white text-[10px] font-bold">
                                            {catMeta?.label || item.category}
                                        </span>
                                        <span className="px-2 py-1 rounded-full bg-white/90 text-slate-800 text-[10px] font-mono font-bold">
                                            #{item.sort_order}
                                        </span>
                                    </div>
                                    {item.video_url && (
                                        <span className="absolute top-3 right-3 w-7 h-7 rounded-full bg-white/90 text-slate-900 flex items-center justify-center shadow">
                                            <Play className="w-3.5 h-3.5 fill-slate-900 ml-0.5" />
                                        </span>
                                    )}
                                    <div className="absolute bottom-3 left-3 right-3 text-white">
                                        <h3 className="font-bold text-sm truncate">{item.title}</h3>
                                        {item.subtitle && (
                                            <p className="text-[11px] text-white/80 truncate">{item.subtitle}</p>
                                        )}
                                    </div>
                                </div>

                                <div className="p-4 flex-1 flex flex-col justify-between gap-3">
                                    {item.quote ? (
                                        <p className="text-xs text-slate-600 dark:text-slate-300 line-clamp-2">
                                            "{item.quote}"
                                        </p>
                                    ) : item.badge ? (
                                        <span className="inline-flex self-start px-2.5 py-0.5 rounded-full bg-rose-50 text-rose-700 border border-rose-200 text-[11px] font-bold">
                                            {item.badge}
                                        </span>
                                    ) : (
                                        <span className="text-[11px] text-slate-400">কোনো অতিরিক্ত নোট নেই</span>
                                    )}

                                    <div className="flex items-center justify-between pt-3 border-t border-slate-100 dark:border-slate-800">
                                        <button
                                            type="button"
                                            onClick={() => handleToggleActive(item)}
                                            className={`inline-flex items-center gap-1 px-2.5 py-1 rounded-lg text-[11px] font-bold cursor-pointer transition-colors ${
                                                item.is_active
                                                    ? 'bg-emerald-50 text-emerald-700 hover:bg-emerald-100'
                                                    : 'bg-slate-100 text-slate-500 hover:bg-slate-200'
                                            }`}
                                        >
                                            {item.is_active ? <Eye className="w-3.5 h-3.5" /> : <EyeOff className="w-3.5 h-3.5" />}
                                            <span>{item.is_active ? 'সক্রিয়' : 'লুকানো'}</span>
                                        </button>

                                        <div className="flex items-center gap-1.5">
                                            <button
                                                type="button"
                                                onClick={() => openEditModal(item)}
                                                className="p-2 rounded-lg text-slate-600 hover:text-sky-600 hover:bg-sky-50 transition-colors cursor-pointer"
                                                title="এডিট"
                                            >
                                                <Edit3 className="w-4 h-4" />
                                            </button>
                                            <button
                                                type="button"
                                                onClick={() => handleDelete(item)}
                                                className="p-2 rounded-lg text-slate-500 hover:text-rose-600 hover:bg-rose-50 transition-colors cursor-pointer"
                                                title="মুছুন"
                                            >
                                                <Trash2 className="w-4 h-4" />
                                            </button>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        );
                    })}
                </div>
            )}

            {/* Add / Edit Modal */}
            <Modal
                isOpen={modalOpen}
                onClose={() => setModalOpen(false)}
                title={editingItem ? 'আইটেম সম্পাদনা করুন' : 'নতুন আইটেম যোগ করুন'}
                maxWidth="lg"
            >
                <form onSubmit={handleSave} className="space-y-4">
                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div>
                            <label className="block text-xs font-bold text-slate-700 dark:text-slate-300 mb-1.5">
                                ধরন নির্বাচন করুন *
                            </label>
                            <select
                                value={form.category}
                                onChange={(e) => setForm((p) => ({ ...p, category: e.target.value as ShowcaseCategory }))}
                                className="w-full px-3.5 py-2.5 rounded-xl border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm font-semibold"
                            >
                                {CATEGORY_OPTIONS.map((opt) => (
                                    <option key={opt.key} value={opt.key}>
                                        {opt.label}
                                    </option>
                                ))}
                            </select>
                        </div>

                        <div>
                            <label className="block text-xs font-bold text-slate-700 dark:text-slate-300 mb-1.5">
                                সিরিয়াল নম্বর
                            </label>
                            <input
                                type="number"
                                min={0}
                                value={form.sort_order}
                                onChange={(e) => setForm((p) => ({ ...p, sort_order: Number(e.target.value) }))}
                                className="w-full px-3.5 py-2.5 rounded-xl border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm"
                            />
                        </div>
                    </div>

                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div>
                            <label className="block text-xs font-bold text-slate-700 dark:text-slate-300 mb-1.5">
                                শিক্ষার্থীর নাম / শিরোনাম *
                            </label>
                            <input
                                type="text"
                                required
                                value={form.title}
                                onChange={(e) => setForm((p) => ({ ...p, title: e.target.value }))}
                                placeholder="যেমন: রোহান"
                                className="w-full px-3.5 py-2.5 rounded-xl border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm"
                            />
                        </div>

                        <div>
                            <label className="block text-xs font-bold text-slate-700 dark:text-slate-300 mb-1.5">
                                ব্যাজ
                            </label>
                            <input
                                type="text"
                                value={form.badge}
                                onChange={(e) => setForm((p) => ({ ...p, badge: e.target.value }))}
                                placeholder="যেমন: Merit Position - 13"
                                className="w-full px-3.5 py-2.5 rounded-xl border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm"
                            />
                        </div>
                    </div>

                    <div>
                        <label className="block text-xs font-bold text-slate-700 dark:text-slate-300 mb-1.5">
                            পরিচিতি / কলেজ / সেশন
                        </label>
                        <input
                            type="text"
                            value={form.subtitle}
                            onChange={(e) => setForm((p) => ({ ...p, subtitle: e.target.value }))}
                            placeholder="যেমন: Dhaka Medical College • Session: 2025-26"
                            className="w-full px-3.5 py-2.5 rounded-xl border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm"
                        />
                    </div>

                    <div>
                        <label className="block text-xs font-bold text-slate-700 dark:text-slate-300 mb-1.5">
                            ছবি / থাম্বনেইল
                        </label>
                        <div className="flex items-center gap-2">
                            <input
                                type="text"
                                value={form.image_url}
                                onChange={(e) => setForm((p) => ({ ...p, image_url: e.target.value }))}
                                placeholder="ছবির লিংক দিন অথবা মিডিয়া লাইব্রেরি থেকে সিলেক্ট করুন"
                                className="flex-1 px-3.5 py-2.5 rounded-xl border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm"
                            />
                            <button
                                type="button"
                                onClick={() => setMediaPickerOpen(true)}
                                className="px-3.5 py-2.5 rounded-xl bg-slate-100 hover:bg-slate-200 dark:bg-slate-800 dark:hover:bg-slate-700 text-slate-700 dark:text-slate-200 text-xs font-bold shrink-0 cursor-pointer"
                            >
                                মিডিয়া লাইব্রেরি
                            </button>
                        </div>
                        {form.image_url && (
                            <img
                                src={getImageUrl(form.image_url)}
                                alt="Preview"
                                className="mt-2 h-24 w-40 object-cover rounded-xl border border-slate-200"
                            />
                        )}
                    </div>

                    <div>
                        <label className="block text-xs font-bold text-slate-700 dark:text-slate-300 mb-1.5">
                            ভিডিও লিংক
                        </label>
                        <input
                            type="text"
                            value={form.video_url}
                            onChange={(e) => setForm((p) => ({ ...p, video_url: e.target.value }))}
                            placeholder="YouTube অথবা MP4 ভিডিও লিংক (টেস্টিমোনিয়াল ভিডিওর জন্য)"
                            className="w-full px-3.5 py-2.5 rounded-xl border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm"
                        />
                    </div>

                    <div>
                        <label className="block text-xs font-bold text-slate-700 dark:text-slate-300 mb-1.5">
                            রিভিউ / বক্তব্য
                        </label>
                        <textarea
                            rows={3}
                            value={form.quote}
                            onChange={(e) => setForm((p) => ({ ...p, quote: e.target.value }))}
                            placeholder="শিক্ষার্থীর রিভিউ বা মন্তব্য লিখুন..."
                            className="w-full px-3.5 py-2.5 rounded-xl border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm resize-y"
                        />
                    </div>

                    <label className="inline-flex items-center gap-2 cursor-pointer">
                        <input
                            type="checkbox"
                            checked={form.is_active}
                            onChange={(e) => setForm((p) => ({ ...p, is_active: e.target.checked }))}
                            className="w-4 h-4 rounded text-sky-600"
                        />
                        <span className="text-xs font-bold text-slate-700 dark:text-slate-300">
                            হোমপেজে প্রদর্শিত হবে
                        </span>
                    </label>

                    <div className="pt-3 flex items-center justify-end gap-2 border-t border-slate-100 dark:border-slate-800">
                        <button
                            type="button"
                            onClick={() => setModalOpen(false)}
                            className="px-4 py-2 rounded-xl border border-slate-200 dark:border-slate-700 text-xs font-bold text-slate-600 dark:text-slate-300 cursor-pointer"
                        >
                            বাতিল
                        </button>
                        <button
                            type="submit"
                            disabled={saving}
                            className="px-5 py-2 rounded-xl bg-sky-600 hover:bg-sky-700 text-white text-xs font-bold flex items-center gap-1.5 cursor-pointer disabled:opacity-60"
                        >
                            {saving && <Loader2 className="w-3.5 h-3.5 animate-spin" />}
                            <span>সংরক্ষণ করুন</span>
                        </button>
                    </div>
                </form>
            </Modal>

            <MediaPickerModal
                isOpen={mediaPickerOpen}
                onClose={() => setMediaPickerOpen(false)}
                onSelect={(url) => {
                    setForm((p) => ({ ...p, image_url: url }));
                    setMediaPickerOpen(false);
                }}
                filterType="image"
                title="মিডিয়া লাইব্রেরি থেকে ছবি বেছে নিন"
            />
        </div>
    );
};
