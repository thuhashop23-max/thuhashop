import React from 'react';
import { Search, X } from 'lucide-react';

export const COURSE_YEAR_OPTIONS = [
    { value: '', label: 'সব' },
    { value: '2026', label: '2026' },
    { value: '2027', label: '2027' },
] as const;

interface CourseSearchCardProps {
    searchValue: string;
    onSearchChange: (value: string) => void;
    activeYear: string;
    onYearChange: (year: string) => void;
    onSubmit?: (e: React.FormEvent<HTMLFormElement>) => void;
    autoFocus?: boolean;
    placeholder?: string;
    className?: string;
    children?: React.ReactNode;
}

/**
 * Shared dark-themed course search card with live text input and year/batch pill filters.
 */
export const CourseSearchCard: React.FC<CourseSearchCardProps> = ({
    searchValue,
    onSearchChange,
    activeYear,
    onYearChange,
    onSubmit,
    autoFocus = false,
    placeholder = 'কোর্স খুঁজুন...',
    className = '',
    children,
}) => {
    const handleFormSubmit = (e: React.FormEvent<HTMLFormElement>) => {
        if (onSubmit) {
            onSubmit(e);
        } else {
            e.preventDefault();
        }
    };

    return (
        <div
            className={`bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl p-4 sm:p-5 shadow-xs ${className}`}
        >
            <form onSubmit={handleFormSubmit} className="space-y-3.5">
                <div className="flex items-center gap-3 bg-slate-50 dark:bg-slate-800 border border-slate-200 dark:border-slate-700 focus-within:border-sky-500 focus-within:ring-2 focus-within:ring-sky-500/20 rounded-xl px-4 py-3 transition-all">
                    <Search className="w-5 h-5 text-slate-400 dark:text-slate-500 shrink-0" />
                    <input
                        type="text"
                        name="q"
                        autoFocus={autoFocus}
                        value={searchValue}
                        onChange={(e) => onSearchChange(e.target.value)}
                        placeholder={placeholder}
                        className="w-full bg-transparent text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 text-sm sm:text-base focus:outline-hidden"
                    />
                    {searchValue && (
                        <button
                            type="button"
                            onClick={() => onSearchChange('')}
                            className="p-1 text-slate-400 hover:text-slate-600 dark:hover:text-slate-200 rounded-lg transition-colors cursor-pointer shrink-0"
                            aria-label="Clear search"
                        >
                            <X className="w-4 h-4" />
                        </button>
                    )}
                </div>

                <div className="flex flex-wrap items-center justify-center gap-2.5 sm:gap-3">
                    {COURSE_YEAR_OPTIONS.map((opt) => {
                        const isActive = activeYear === opt.value;
                        return (
                            <button
                                key={opt.label}
                                type="button"
                                onClick={() => onYearChange(opt.value)}
                                className={`px-6 py-1.5 sm:px-7 sm:py-2 rounded-full text-xs sm:text-sm font-bold transition-all cursor-pointer ${
                                    isActive
                                        ? 'bg-[#e81140] hover:bg-[#cf0e38] text-white border border-[#e81140] shadow-xs'
                                        : 'bg-slate-100 dark:bg-slate-800 hover:bg-slate-200/80 dark:hover:bg-slate-700 text-slate-600 dark:text-slate-300 hover:text-[#e81140] dark:hover:text-white border border-slate-200/80 dark:border-slate-700'
                                }`}
                            >
                                {opt.label}
                            </button>
                        );
                    })}
                </div>
            </form>

            {children}
        </div>
    );
};
