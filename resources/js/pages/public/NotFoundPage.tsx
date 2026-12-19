import React from 'react';
import { Link } from 'react-router-dom';
import { Home } from 'lucide-react';

export const NotFoundPage: React.FC = () => {
    return (
        <div className="min-h-[65vh] flex flex-col items-center justify-center text-center px-4 py-16 bg-white dark:bg-slate-950">
            <p className="text-7xl sm:text-8xl font-black tracking-tight text-[#e81140] leading-none">
                404
            </p>
            <h1 className="mt-4 text-xl sm:text-2xl font-extrabold text-slate-900 dark:text-white">
                পেজটি পাওয়া যায়নি
            </h1>
            <p className="mt-2 text-sm text-slate-500 dark:text-slate-400 max-w-md">
                আপনি যে পেজটি খুঁজছেন সেটি আমাদের ওয়েবসাইটে নেই অথবা সরিয়ে নেওয়া হয়েছে।
            </p>
            <Link
                to="/"
                className="mt-6 inline-flex items-center gap-2 px-6 py-3 rounded-xl bg-[#e81140] hover:bg-[#c70d36] text-white font-bold text-sm shadow-sm transition-colors"
            >
                <Home className="w-4 h-4" />
                <span>হোম পেজে ফিরে যান</span>
            </Link>
        </div>
    );
};
