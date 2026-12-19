import React, { useState, useEffect } from 'react';
import { useParams, useLocation, Link } from 'react-router-dom';
import { apiClient } from '../../api/client';
import { CustomPage } from '../../types';
import { PageBlockRenderer } from '../../components/builder/PageBlockRenderer';
import { NotFoundPage } from './NotFoundPage';

interface CustomPageViewProps {
    slugOverride?: string;
}

export const CustomPageView: React.FC<CustomPageViewProps> = ({ slugOverride }) => {
    const params = useParams<{ slug?: string }>();
    const location = useLocation();

    // Determine slug
    let slug = slugOverride || params.slug;
    if (!slug) {
        // e.g. /privacy-policy -> privacy-policy
        slug = location.pathname.replace(/^\//, '').replace(/\/$/, '');
    }

    const [page, setPage] = useState<CustomPage | null>(null);
    const [loading, setLoading] = useState(true);
    const [notFound, setNotFound] = useState(false);

    useEffect(() => {
        const fetchPage = async () => {
            setLoading(true);
            setNotFound(false);
            try {
                const res = await apiClient.get(`/pages/${slug}`);
                setPage(res.data.page);
                if (res.data.page?.meta_title) {
                    document.title = res.data.page.meta_title;
                }
            } catch (err: any) {
                setNotFound(true);
            } finally {
                setLoading(false);
            }
        };

        if (slug) {
            fetchPage();
        }
    }, [slug]);

    if (loading) {
        return (
            <div className="min-h-[60vh] flex items-center justify-center">
                <div className="w-8 h-8 border-3 border-sky-600 border-t-transparent rounded-full animate-spin" />
            </div>
        );
    }

    if (notFound || !page) {
        return <NotFoundPage />;
    }

    return (
        <div className="min-h-screen">
            {/* Scoped Page CSS */}
            {page.custom_css && <style>{page.custom_css}</style>}

            {/* Render Page Blocks */}
            <div className="space-y-0">
                {Array.isArray(page.blocks) && page.blocks.map((block) => (
                    <PageBlockRenderer key={block.id} block={block} isBuilder={false} />
                ))}
            </div>
        </div>
    );
};
