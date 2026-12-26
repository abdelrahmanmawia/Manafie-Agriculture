import { Link } from '@inertiajs/react';
import { Fragment } from 'react';

// Links of a Laravel paginator (paginate()->withQueryString(), so the filters stay on every
// page), with "1–50 sur 354" beside them.
export default function Pagination({ paginator }) {
    if (!paginator || !paginator.total) return null;

    // The scroll is kept (the filters stay in view), but from the bottom of a list a new page
    // opens at its first line, not in its middle.
    const versLeHaut = () => {
        const liste = document.querySelector('[data-pagination]')?.parentElement;
        if (!liste) return;
        // Below the sticky top bar, not under it.
        const barre = [...document.querySelectorAll('nav, header')].find(e => ['sticky', 'fixed'].includes(getComputedStyle(e).position));
        const marge = (barre ? barre.getBoundingClientRect().bottom : 0) + 8;
        const haut = liste.getBoundingClientRect().top;
        if (haut < marge) window.scrollTo({ top: window.scrollY + haut - marge });
    };

    return (
        <div data-pagination className="flex flex-wrap items-center justify-between gap-3 px-6 py-4 border-t border-gray-100">
            <span className="text-xs text-gray-500">
                {paginator.from}–{paginator.to} sur {paginator.total}
            </span>
            {paginator.last_page > 1 && (
                <div className="flex flex-wrap gap-1">
                    {paginator.links.map((link, key) => {
                        // On a phone only « Précédent », the current page and « Suivant ».
                        const milieu = key > 0 && key < paginator.links.length - 1 && !link.active ? 'max-sm:hidden' : '';
                        return link.url === null ? (
                            <span
                                key={key}
                                className={`px-3 py-1.5 text-xs text-gray-400 border border-gray-200 rounded-lg bg-gray-50 ${milieu}`}
                                dangerouslySetInnerHTML={{ __html: link.label }}
                            />
                        ) : (
                            <Fragment key={key}>
                            <Link
                                href={link.url}
                                preserveScroll
                                onSuccess={versLeHaut}
                                className={`px-3 py-1.5 text-xs border rounded-lg transition-colors ${milieu} ${
                                    link.active
                                        ? 'bg-primary-600 border-primary-600 text-white font-bold'
                                        : 'bg-white border-gray-200 text-gray-700 hover:bg-gray-50'
                                }`}
                                dangerouslySetInnerHTML={{ __html: link.label }}
                            />
                            {link.active && <span className="sm:hidden self-center px-1 text-xs text-gray-500">/ {paginator.last_page}</span>}
                            </Fragment>
                        );
                    })}
                </div>
            )}
        </div>
    );
}
