import React from 'react';
import { RefreshCw, Home } from 'lucide-react';

interface State {
    hasError: boolean;
    isChunkError: boolean;
}

const RELOAD_FLAG_KEY = 'edgenie_chunk_reload_at';

export function isDynamicImportError(error: unknown): boolean {
    const msg = error instanceof Error ? `${error.name} ${error.message}` : String(error || '');
    return /ChunkLoadError|Failed to fetch dynamically imported module|Importing a module script failed|error loading dynamically imported module|Loading chunk \d+ failed/i.test(msg);
}

export function reloadOnceForStaleChunk(): boolean {
    try {
        const last = Number(window.sessionStorage.getItem(RELOAD_FLAG_KEY) || '0');
        const now = Date.now();
        // Prevent infinite reload loops if server is actually down (15s cooldown)
        if (now - last > 15000) {
            window.sessionStorage.setItem(RELOAD_FLAG_KEY, String(now));
            window.location.reload();
            return true;
        }
    } catch {
        window.location.reload();
        return true;
    }
    return false;
}

export class AppErrorBoundary extends React.Component<{ children: React.ReactNode }, State> {
    constructor(props: { children: React.ReactNode }) {
        super(props);
        this.state = { hasError: false, isChunkError: false };
    }

    static getDerivedStateFromError(error: Error): State {
        return {
            hasError: true,
            isChunkError: isDynamicImportError(error),
        };
    }

    componentDidCatch(error: Error): void {
        if (isDynamicImportError(error)) {
            reloadOnceForStaleChunk();
        }
    }

    render() {
        if (!this.state.hasError) {
            return this.props.children;
        }

        return (
            <div className="min-h-screen flex flex-col items-center justify-center text-center px-4 py-16 bg-white dark:bg-slate-950 text-slate-900 dark:text-slate-100">
                <p className="text-4xl font-black text-[#e81140]">উপস!</p>
                <h1 className="mt-3 text-xl font-extrabold">
                    পেজটি লোড হতে সমস্যা হয়েছে
                </h1>
                <p className="mt-2 text-sm text-slate-500 dark:text-slate-400 max-w-md">
                    {this.state.isChunkError
                        ? 'ওয়েবসাইটটি নতুনভাবে আপডেট হয়েছে। অনুগ্রহ করে পেজটি রিলোড করুন।'
                        : 'সাময়িক একটি ত্রুটির কারণে পেজটি দেখানো যাচ্ছে না। অনুগ্রহ করে আবার চেষ্টা করুন।'}
                </p>
                <div className="mt-6 flex flex-wrap items-center justify-center gap-3">
                    <button
                        type="button"
                        onClick={() => window.location.reload()}
                        className="inline-flex items-center gap-2 px-5 py-2.5 rounded-xl bg-[#e81140] hover:bg-[#c70d36] text-white font-bold text-sm transition-colors cursor-pointer"
                    >
                        <RefreshCw className="w-4 h-4" />
                        <span>রিলোড করুন</span>
                    </button>
                    <a
                        href="/"
                        className="inline-flex items-center gap-2 px-5 py-2.5 rounded-xl bg-slate-100 dark:bg-slate-800 hover:bg-slate-200 dark:hover:bg-slate-700 text-slate-800 dark:text-slate-100 font-bold text-sm transition-colors"
                    >
                        <Home className="w-4 h-4" />
                        <span>হোম পেজে যান</span>
                    </a>
                </div>
            </div>
        );
    }
}
