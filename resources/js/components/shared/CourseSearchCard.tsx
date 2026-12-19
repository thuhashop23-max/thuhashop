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
            className={`bg-[#161e2e] border border-white/10 rounded-2xl p-4 sm:p-5 shadow-[0_14px_38px_-12px_rgba(2,6,23,0.6)] ${className}`}
        >
            <form onSubmit={handleFormSubmit} className="space-y-4">
                <div className="flex items-center gap-3 bg-[#182135] border border-white/15 focus-within:border-white/35 focus-within:ring-2 focus-within:ring-white/10 rounded-xl px-4 py-3 transition-all">
                    <Search className="w-5 h-5 text-slate-400 shrink-0" />
                    <input
                        type="text"
                        name="q"
                        autoFocus={autoFocus}
                        value={searchValue}
                        onChange={(e) => onSearchChange(e.target.value)}
                        placeholder={placeholder}
                        className="w-full bg-transparent text-white placeholder:text-slate-400 text-sm sm:text-base focus:outline-hidden"
                    />
                    {searchValue && (
                        <button
                            type="button"
                            onClick={() => onSearchChange('')}
                            className="p-1 text-slate-400 hover:text-white rounded-lg transition-colors cursor-pointer shrink-0"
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
                                className={`px-6 py-1.5 sm:px-7 sm:py-2 rounded-full text-xs sm:text-sm font-semibold transition-all cursor-pointer ${
                                    isActive
                                        ? 'bg-[#d90429] hover:bg-[#c20324] text-white border border-[#d90429] shadow-[0_6px_18px_-4px_rgba(217,4,41,0.55)]'
                                        : 'bg-[#1b2438]/75 hover:bg-[#232f49] text-slate-300 hover:text-white border border-white/15'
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
