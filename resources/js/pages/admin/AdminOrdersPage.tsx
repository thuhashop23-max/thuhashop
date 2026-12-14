import React, { useState, useEffect, useCallback, useRef } from 'react';
import { useSearchParams } from 'react-router-dom';
import { apiClient, formatBDT } from '../../api/client';
import { Order } from '../../types';
import {
    Search,
    Eye,
    ChevronLeft,
    ChevronRight,
    ChevronsLeft,
    ChevronsRight,
    ArrowUpDown,
    Calendar,
    RefreshCw,
} from 'lucide-react';
import { Modal } from '../../components/ui/Modal';

interface PaginationMeta {
    currentPage: number;
    lastPage: number;
    perPage: number;
    total: number;
    from: number;
    to: number;
}

export const AdminOrdersPage: React.FC = () => {
    const [searchParams, setSearchParams] = useSearchParams();
    const tableTopRef = useRef<HTMLDivElement>(null);

    const initialPage = Math.max(1, parseInt(searchParams.get('page') || '1', 10) || 1);
    const initialPerPage = [15, 25, 50, 100].includes(parseInt(searchParams.get('per_page') || '15', 10))
        ? parseInt(searchParams.get('per_page') || '15', 10)
        : 15;
    const initialSort = searchParams.get('sort') === 'oldest' ? 'oldest' : 'latest';

    const [orders, setOrders] = useState<Order[]>([]);
    const [loading, setLoading] = useState(true);
    const [search, setSearch] = useState(searchParams.get('search') || '');
    const [debouncedSearch, setDebouncedSearch] = useState(searchParams.get('search') || '');
    const [statusFilter, setStatusFilter] = useState(searchParams.get('payment_status') || '');
    const [sortOrder, setSortOrder] = useState<'latest' | 'oldest'>(initialSort);
    const [page, setPage] = useState<number>(initialPage);
    const [perPage, setPerPage] = useState<number>(initialPerPage);
    const [jumpPageInput, setJumpPageInput] = useState<string>('');
    const [pagination, setPagination] = useState<PaginationMeta>({
        currentPage: initialPage,
        lastPage: 1,
        perPage: initialPerPage,
        total: 0,
        from: 0,
        to: 0,
    });

    // View Modal
    const [viewOrder, setViewOrder] = useState<Order | null>(null);
    const [processingId, setProcessingId] = useState<number | null>(null);

    // Debounce search input
    useEffect(() => {
        const timer = setTimeout(() => {
            setDebouncedSearch(search);
        }, 300);
        return () => clearTimeout(timer);
    }, [search]);

    // Sync query params to URL
    useEffect(() => {
        const nextParams = new URLSearchParams();
        if (debouncedSearch.trim()) nextParams.set('search', debouncedSearch.trim());
        if (statusFilter) nextParams.set('payment_status', statusFilter);
        if (sortOrder !== 'latest') nextParams.set('sort', sortOrder);
        if (perPage !== 15) nextParams.set('per_page', String(perPage));
        if (page > 1) nextParams.set('page', String(page));
        setSearchParams(nextParams, { replace: true });
    }, [debouncedSearch, statusFilter, sortOrder, perPage, page, setSearchParams]);

    const fetchOrders = useCallback(async () => {
        setLoading(true);
        try {
            const params = new URLSearchParams();
            params.set('page', String(page));
            params.set('per_page', String(perPage));
            params.set('sort', sortOrder);
            if (debouncedSearch.trim()) params.set('search', debouncedSearch.trim());
            if (statusFilter) params.set('payment_status', statusFilter);

            const { data } = await apiClient.get(`/admin/orders?${params.toString()}`);
            setOrders(data.data || []);

            const lastPage = Math.max(1, Number(data.last_page) || 1);
            const currentPage = Math.max(1, Number(data.current_page) || 1);
            setPagination({
                currentPage,
                lastPage,
                perPage: Number(data.per_page) || perPage,
                total: Number(data.total) || 0,
                from: Number(data.from) || 0,
                to: Number(data.to) || 0,
            });

            // If user landed on a page beyond lastPage (e.g. after filter change), bounce back safely
            if (page > lastPage && lastPage >= 1) {
                setPage(lastPage);
            }
        } catch {
            // handle error
        } finally {
            setLoading(false);
        }
    }, [page, perPage, sortOrder, debouncedSearch, statusFilter]);

    useEffect(() => {
        fetchOrders();
    }, [fetchOrders]);

    const goToPage = (targetPage: number) => {
        const clamped = Math.max(1, Math.min(pagination.lastPage, targetPage));
        if (clamped !== page) {
            setPage(clamped);
            tableTopRef.current?.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
    };

    const handleSearchChange = (val: string) => {
        setSearch(val);
        setPage(1);
    };

    const handleStatusChange = (val: string) => {
        setStatusFilter(val);
        setPage(1);
    };

    const handleSortChange = (val: 'latest' | 'oldest') => {
        setSortOrder(val);
        setPage(1);
    };

    const handlePerPageChange = (val: number) => {
        setPerPage(val);
        setPage(1);
    };

    const handleJumpSubmit = (e: React.FormEvent) => {
        e.preventDefault();
        const num = parseInt(jumpPageInput, 10);
        if (!isNaN(num) && num >= 1 && num <= pagination.lastPage) {
            goToPage(num);
            setJumpPageInput('');
        }
    };

    const handleConfirmPayment = async (orderId: number) => {
        if (!window.confirm('Are you sure you want to confirm payment for this order and activate the student enrollment?')) return;

        setProcessingId(orderId);
        try {
            const { data } = await apiClient.post(`/admin/orders/${orderId}/confirm-payment`);
            setOrders(prev => prev.map(o => o.id === orderId ? data.order : o));
            if (viewOrder && viewOrder.id === orderId) {
                setViewOrder(data.order);
            }
            alert(data.message);
        } catch (err: any) {
            alert(err.response?.data?.message || 'Failed to approve payment.');
        } finally {
            setProcessingId(null);
        }
    };

    const handleRejectPayment = async (orderId: number) => {
        const reason = window.prompt('Enter reason for rejecting payment (optional):');
        if (reason === null) return;

        setProcessingId(orderId);
        try {
            const { data } = await apiClient.post(`/admin/orders/${orderId}/reject-payment`, { reason });
            setOrders(prev => prev.map(o => o.id === orderId ? data.order : o));
            if (viewOrder && viewOrder.id === orderId) {
                setViewOrder(data.order);
            }
            alert(data.message);
        } catch (err: any) {
            alert(err.response?.data?.message || 'Failed to reject payment.');
        } finally {
            setProcessingId(null);
        }
    };

    // Build compact page number buttons with ellipses
    const getVisiblePages = (): (number | 'ellipsis-left' | 'ellipsis-right')[] => {
        const total = pagination.lastPage;
        const current = pagination.currentPage;

        if (total <= 7) {
            return Array.from({ length: total }, (_, i) => i + 1);
        }

        const pages: (number | 'ellipsis-left' | 'ellipsis-right')[] = [1];

        if (current > 3) {
            pages.push('ellipsis-left');
        }

        const start = Math.max(2, current - 1);
        const end = Math.min(total - 1, current + 1);
        for (let i = start; i <= end; i++) {
            pages.push(i);
        }

        if (current < total - 2) {
            pages.push('ellipsis-right');
        }

        pages.push(total);
        return pages;
    };

    const formatOrderDate = (dateStr?: string) => {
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

    return (
        <div className="space-y-6 max-w-7xl" ref={tableTopRef}>
            <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                <div>
                    <h2 className="text-2xl font-black text-slate-900 dark:text-white tracking-tight">Orders & Payments Management</h2>
                    <p className="text-xs text-slate-500 dark:text-slate-400 mt-0.5">
                        Verify manual mobile payments (bKash/Nagad) and browse all orders from the very beginning
                    </p>
                </div>

                <div className="flex items-center gap-2 self-start sm:self-auto">
                    <span className="px-3 py-1.5 rounded-xl bg-sky-50 dark:bg-sky-950/60 border border-sky-200 dark:border-sky-800 text-sky-700 dark:text-sky-300 text-xs font-bold">
                        Total Orders: {pagination.total.toLocaleString()}
                    </span>
                    <button
                        type="button"
                        onClick={fetchOrders}
                        disabled={loading}
                        className="p-2 rounded-xl bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700 text-slate-600 dark:text-slate-300 hover:bg-slate-50 dark:hover:bg-slate-800 transition-colors cursor-pointer disabled:opacity-50"
                        title="Refresh Orders"
                    >
                        <RefreshCw className={`w-4 h-4 ${loading ? 'animate-spin' : ''}`} />
                    </button>
                </div>
            </div>

            {/* Filter Bar */}
            <div className="bg-white dark:bg-slate-900 p-4 rounded-2xl border border-slate-200/80 dark:border-slate-800 shadow-2xs flex flex-col lg:flex-row items-stretch lg:items-center justify-between gap-3">
                <div className="relative w-full lg:max-w-md">
                    <input
                        type="text"
                        value={search}
                        onChange={(e) => handleSearchChange(e.target.value)}
                        placeholder="Order number, student name, phone, course or TrxID..."
                        className="w-full pl-10 pr-4 py-2.5 bg-slate-50 dark:bg-slate-800/70 border border-slate-200 dark:border-slate-700 rounded-xl text-xs sm:text-sm text-slate-900 dark:text-white focus:outline-hidden focus:ring-2 focus:ring-sky-500"
                    />
                    <Search className="w-4 h-4 text-slate-400 absolute left-3.5 top-3" />
                </div>

                <div className="flex flex-wrap items-center gap-2.5">
                    <select
                        value={statusFilter}
                        onChange={(e) => handleStatusChange(e.target.value)}
                        className="bg-slate-50 dark:bg-slate-800/70 border border-slate-200 dark:border-slate-700 rounded-xl px-3.5 py-2.5 text-xs sm:text-sm font-semibold text-slate-700 dark:text-slate-200"
                    >
                        <option value="">All Payment Statuses</option>
                        <option value="pending">Pending Verification</option>
                        <option value="paid">Paid & Active</option>
                        <option value="failed">Rejected / Failed</option>
                    </select>

                    <div className="flex items-center gap-1.5 bg-slate-50 dark:bg-slate-800/70 border border-slate-200 dark:border-slate-700 rounded-xl px-3 py-2">
                        <ArrowUpDown className="w-3.5 h-3.5 text-slate-400" />
                        <select
                            value={sortOrder}
                            onChange={(e) => handleSortChange(e.target.value as 'latest' | 'oldest')}
                            className="bg-transparent text-xs sm:text-sm font-semibold text-slate-700 dark:text-slate-200 focus:outline-hidden cursor-pointer"
                            aria-label="Sort orders"
                        >
                            <option value="latest">Newest First</option>
                            <option value="oldest">Oldest First (From Start)</option>
                        </select>
                    </div>

                    <select
                        value={perPage}
                        onChange={(e) => handlePerPageChange(Number(e.target.value))}
                        className="bg-slate-50 dark:bg-slate-800/70 border border-slate-200 dark:border-slate-700 rounded-xl px-3.5 py-2.5 text-xs sm:text-sm font-semibold text-slate-700 dark:text-slate-200"
                        aria-label="Orders per page"
                    >
                        <option value={15}>15 / page</option>
                        <option value={25}>25 / page</option>
                        <option value={50}>50 / page</option>
                        <option value={100}>100 / page</option>
                    </select>
                </div>
            </div>

            {/* Orders Table */}
            <div className="bg-white dark:bg-slate-900 rounded-3xl border border-slate-200/80 dark:border-slate-800 shadow-xs overflow-hidden">
                <div className="overflow-x-auto">
                    <table className="w-full text-left text-xs">
                        <thead className="bg-slate-50 dark:bg-slate-800/60 text-slate-500 dark:text-slate-400 font-bold uppercase tracking-wider border-b border-slate-100 dark:border-slate-800">
                            <tr>
                                <th className="py-4 px-5">#</th>
                                <th className="py-4 px-4">Order & Date</th>
                                <th className="py-4 px-4">Student</th>
                                <th className="py-4 px-4">Course</th>
                                <th className="py-4 px-4">Amount</th>
                                <th className="py-4 px-4">Method & TrxID</th>
                                <th className="py-4 px-4">Status</th>
                                <th className="py-4 px-6 text-right">Actions</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100 dark:divide-slate-800 text-slate-700 dark:text-slate-300 font-medium">
                            {loading ? (
                                <tr>
                                    <td colSpan={8} className="py-12 text-center text-slate-400">
                                        Loading orders...
                                    </td>
                                </tr>
                            ) : orders.length === 0 ? (
                                <tr>
                                    <td colSpan={8} className="py-12 text-center text-slate-400">
                                        No orders found.
                                    </td>
                                </tr>
                            ) : (
                                orders.map((order, idx) => {
                                    const payment = order.latest_payment;
                                    const serialNumber = (pagination.from || 1) + idx;
                                    return (
                                        <tr key={order.id} className="hover:bg-slate-50/60 dark:hover:bg-slate-800/40 transition-colors">
                                            <td className="py-4 px-5 text-slate-400 font-mono font-semibold">
                                                {serialNumber}
                                            </td>

                                            <td className="py-4 px-4">
                                                <div className="font-mono font-bold text-slate-900 dark:text-white">
                                                    {order.order_number}
                                                </div>
                                                <div className="text-[11px] text-slate-400 flex items-center gap-1 mt-0.5">
                                                    <Calendar className="w-3 h-3" />
                                                    <span>{formatOrderDate(order.created_at)}</span>
                                                </div>
                                            </td>

                                            <td className="py-4 px-4">
                                                <div className="font-bold text-slate-900 dark:text-white">{order.user?.name}</div>
                                                <div className="text-[11px] text-slate-400 font-mono">{order.user?.phone}</div>
                                            </td>

                                            <td className="py-4 px-4 max-w-[180px] truncate" title={order.course?.title}>
                                                {order.course?.title}
                                            </td>

                                            <td className="py-4 px-4">
                                                <span className="font-bold text-slate-900 dark:text-white">{formatBDT(order.final_amount)}</span>
                                            </td>

                                            <td className="py-4 px-4">
                                                <div className="font-semibold text-slate-800 dark:text-slate-200 uppercase text-[11px]">
                                                    {order.payment_method.replace('manual_', '')}
                                                </div>
                                                <div className="font-mono text-[10px] text-sky-600 dark:text-sky-400 font-bold">
                                                    {payment?.transaction_ref || 'N/A'}
                                                </div>
                                            </td>

                                            <td className="py-4 px-4">
                                                {order.payment_status === 'paid' ? (
                                                    <span className="px-2.5 py-0.5 rounded-full text-[10px] font-black uppercase bg-emerald-100 text-emerald-800">
                                                        Paid
                                                    </span>
                                                ) : order.payment_status === 'pending' ? (
                                                    <span className="px-2.5 py-0.5 rounded-full text-[10px] font-black uppercase bg-amber-100 text-amber-800">
                                                        Pending
                                                    </span>
                                                ) : (
                                                    <span className="px-2.5 py-0.5 rounded-full text-[10px] font-black uppercase bg-rose-100 text-rose-800">
                                                        Failed
                                                    </span>
                                                )}
                                            </td>

                                            <td className="py-4 px-6 text-right">
                                                <div className="inline-flex items-center gap-1.5">
                                                    <button
                                                        onClick={() => setViewOrder(order)}
                                                        className="p-1.5 hover:bg-slate-100 dark:hover:bg-slate-800 text-slate-600 dark:text-slate-300 rounded-lg cursor-pointer"
                                                        title="View Details"
                                                    >
                                                        <Eye className="w-4 h-4" />
                                                    </button>

                                                    {order.payment_status === 'pending' && (
                                                        <>
                                                            <button
                                                                onClick={() => handleConfirmPayment(order.id)}
                                                                disabled={processingId === order.id}
                                                                className="px-2.5 py-1 bg-emerald-600 hover:bg-emerald-700 text-white font-bold rounded-lg text-xs shadow-xs disabled:opacity-50 cursor-pointer"
                                                                title="Approve payment & activate enrollment"
                                                            >
                                                                Approve
                                                            </button>
                                                            <button
                                                                onClick={() => handleRejectPayment(order.id)}
                                                                disabled={processingId === order.id}
                                                                className="px-2.5 py-1 bg-rose-100 hover:bg-rose-200 text-rose-700 font-bold rounded-lg text-xs disabled:opacity-50 cursor-pointer"
                                                                title="Reject payment"
                                                            >
                                                                Reject
                                                            </button>
                                                        </>
                                                    )}
                                                </div>
                                            </td>
                                        </tr>
                                    );
                                })
                            )}
                        </tbody>
                    </table>
                </div>

                {/* Pagination Footer */}
                {pagination.total > 0 && (
                    <div className="px-5 py-4 border-t border-slate-100 dark:border-slate-800 bg-slate-50/70 dark:bg-slate-900/80 flex flex-col md:flex-row items-center justify-between gap-4">
                        <div className="text-xs font-semibold text-slate-500 dark:text-slate-400">
                            Showing <span className="text-slate-900 dark:text-white font-bold">{pagination.from}</span>–
                            <span className="text-slate-900 dark:text-white font-bold">{pagination.to}</span> of{' '}
                            <span className="text-slate-900 dark:text-white font-bold">{pagination.total.toLocaleString()}</span> orders
                            {' '}• Page <span className="text-sky-600 dark:text-sky-400 font-bold">{pagination.currentPage}</span> of{' '}
                            <span className="font-bold text-slate-800 dark:text-slate-200">{pagination.lastPage}</span>
                        </div>

                        <div className="flex flex-wrap items-center justify-center gap-1.5">
                            <button
                                type="button"
                                onClick={() => goToPage(1)}
                                disabled={loading || pagination.currentPage <= 1}
                                className="p-2 rounded-xl border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-600 dark:text-slate-300 hover:bg-slate-100 dark:hover:bg-slate-700 disabled:opacity-40 disabled:cursor-not-allowed cursor-pointer transition-colors"
                                title="First Page"
                            >
                                <ChevronsLeft className="w-4 h-4" />
                            </button>

                            <button
                                type="button"
                                onClick={() => goToPage(pagination.currentPage - 1)}
                                disabled={loading || pagination.currentPage <= 1}
                                className="inline-flex items-center gap-1 px-3 py-2 rounded-xl border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 text-xs font-bold hover:bg-slate-100 dark:hover:bg-slate-700 disabled:opacity-40 disabled:cursor-not-allowed cursor-pointer transition-colors"
                            >
                                <ChevronLeft className="w-4 h-4" />
                                <span>Prev</span>
                            </button>

                            {getVisiblePages().map((item) => {
                                if (item === 'ellipsis-left' || item === 'ellipsis-right') {
                                    return (
                                        <span key={item} className="px-2 text-xs font-bold text-slate-400 select-none">
                                            …
                                        </span>
                                    );
                                }
                                const isCurrent = item === pagination.currentPage;
                                return (
                                    <button
                                        key={item}
                                        type="button"
                                        onClick={() => goToPage(item)}
                                        disabled={loading}
                                        className={`min-w-[34px] h-[34px] px-2.5 rounded-xl text-xs font-bold transition-colors cursor-pointer ${
                                            isCurrent
                                                ? 'bg-sky-600 text-white shadow-sm shadow-sky-600/30 border border-sky-600'
                                                : 'bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 text-slate-700 dark:text-slate-300 hover:bg-slate-100 dark:hover:bg-slate-700'
                                        }`}
                                    >
                                        {item}
                                    </button>
                                );
                            })}

                            <button
                                type="button"
                                onClick={() => goToPage(pagination.currentPage + 1)}
                                disabled={loading || pagination.currentPage >= pagination.lastPage}
                                className="inline-flex items-center gap-1 px-3 py-2 rounded-xl border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 text-xs font-bold hover:bg-slate-100 dark:hover:bg-slate-700 disabled:opacity-40 disabled:cursor-not-allowed cursor-pointer transition-colors"
                            >
                                <span>Next</span>
                                <ChevronRight className="w-4 h-4" />
                            </button>

                            <button
                                type="button"
                                onClick={() => goToPage(pagination.lastPage)}
                                disabled={loading || pagination.currentPage >= pagination.lastPage}
                                className="p-2 rounded-xl border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-600 dark:text-slate-300 hover:bg-slate-100 dark:hover:bg-slate-700 disabled:opacity-40 disabled:cursor-not-allowed cursor-pointer transition-colors"
                                title="Last Page"
                            >
                                <ChevronsRight className="w-4 h-4" />
                            </button>

                            {pagination.lastPage > 3 && (
                                <form onSubmit={handleJumpSubmit} className="flex items-center gap-1 ml-2">
                                    <input
                                        type="number"
                                        min={1}
                                        max={pagination.lastPage}
                                        value={jumpPageInput}
                                        onChange={(e) => setJumpPageInput(e.target.value)}
                                        placeholder="Page"
                                        className="w-16 px-2.5 py-1.5 rounded-xl border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-xs text-slate-800 dark:text-white focus:outline-hidden focus:ring-2 focus:ring-sky-500"
                                    />
                                    <button
                                        type="submit"
                                        className="px-2.5 py-1.5 rounded-xl bg-slate-800 dark:bg-slate-700 hover:bg-slate-900 text-white text-xs font-bold cursor-pointer"
                                    >
                                        Go
                                    </button>
                                </form>
                            )}
                        </div>
                    </div>
                )}
            </div>

            {/* View Order Modal */}
            <Modal
                isOpen={Boolean(viewOrder)}
                onClose={() => setViewOrder(null)}
                title="Order Details"
                maxWidth="md"
            >
                {viewOrder && (
                    <div className="space-y-4 text-xs text-slate-700">
                        <div className="p-4 bg-slate-50 rounded-2xl border border-slate-200 space-y-2">
                            <div className="flex justify-between font-mono font-bold text-slate-900 border-b border-slate-200 pb-2">
                                <span>Order Number:</span>
                                <span>{viewOrder.order_number}</span>
                            </div>
                            <div className="flex justify-between">
                                <span className="text-slate-500">Order Date:</span>
                                <span className="font-semibold text-slate-800">{formatOrderDate(viewOrder.created_at)}</span>
                            </div>
                            <div className="flex justify-between">
                                <span className="text-slate-500">Student:</span>
                                <span className="font-bold text-slate-800">{viewOrder.user?.name}</span>
                            </div>
                            <div className="flex justify-between">
                                <span className="text-slate-500">Phone Number:</span>
                                <span className="font-mono">{viewOrder.user?.phone}</span>
                            </div>
                            <div className="flex justify-between">
                                <span className="text-slate-500">Course Name:</span>
                                <span className="font-bold text-slate-800">{viewOrder.course?.title}</span>
                            </div>
                        </div>

                        {/* Payment Breakdown */}
                        <div className="p-4 bg-slate-50 rounded-2xl border border-slate-200 space-y-2">
                            <div className="flex justify-between">
                                <span className="text-slate-500">Regular Price:</span>
                                <span>{formatBDT(viewOrder.original_price)}</span>
                            </div>
                            <div className="flex justify-between text-emerald-600">
                                <span>Discount:</span>
                                <span>- {formatBDT(viewOrder.discount_amount)}</span>
                            </div>
                            <div className="flex justify-between font-bold text-slate-900 text-sm border-t border-slate-200 pt-2">
                                <span>Final Payable:</span>
                                <span className="text-sky-600">{formatBDT(viewOrder.final_amount)}</span>
                            </div>
                        </div>

                        {/* Trx Info */}
                        <div className="p-4 bg-sky-50/50 rounded-2xl border border-sky-200 space-y-2">
                            <h4 className="font-bold text-sky-950 uppercase text-[11px]">Payment Transaction Details</h4>
                            <div className="flex justify-between">
                                <span className="text-slate-500">Method:</span>
                                <span className="font-bold uppercase">{viewOrder.payment_method.replace('manual_', '')}</span>
                            </div>
                            <div className="flex justify-between">
                                <span className="text-slate-500">Sender Phone:</span>
                                <span className="font-mono font-bold text-slate-800">{viewOrder.latest_payment?.sender_phone || 'N/A'}</span>
                            </div>
                            <div className="flex justify-between">
                                <span className="text-slate-500">Transaction ID:</span>
                                <span className="font-mono font-bold text-sky-700 text-sm">{viewOrder.latest_payment?.transaction_ref || 'N/A'}</span>
                            </div>
                        </div>

                        {viewOrder.payment_status === 'pending' && (
                            <div className="flex gap-3 pt-2">
                                <button
                                    onClick={() => handleConfirmPayment(viewOrder.id)}
                                    className="flex-1 py-3 bg-emerald-600 hover:bg-emerald-700 text-white font-bold rounded-xl shadow-md transition-colors cursor-pointer"
                                >
                                    Approve Payment & Enroll
                                </button>
                                <button
                                    onClick={() => handleRejectPayment(viewOrder.id)}
                                    className="py-3 px-6 bg-rose-100 hover:bg-rose-200 text-rose-700 font-bold rounded-xl transition-colors cursor-pointer"
                                >
                                    Reject
                                </button>
                            </div>
                        )}
                    </div>
                )}
            </Modal>
        </div>
    );
};
