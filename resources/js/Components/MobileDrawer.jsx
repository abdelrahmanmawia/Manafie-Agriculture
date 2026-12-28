import { useEffect } from 'react';
import { Link, router } from '@inertiajs/react';
import Logo from '@/Components/Logo';
import { SidebarNav } from '@/Components/AppSidebar';
import { ouvrirFenetre } from '@/utils/retourFenetre';

// The sidebar on phones and tablets (below lg): slides in from the left over the page, with who
// is connected and on which farm at the top, the same collapsible tree as the desktop sidebar
// (only the current page's section open), then the account's links. Closes on the backdrop, the
// ✕, Escape, or any visit; the page behind doesn't scroll while it's open.
export default function MobileDrawer({ open, onClose, user, farmName, divisionName, needsFarmSelection, topItems, sections, footerItem, canChangeFarm }) {
    useEffect(() => {
        if (!open) return undefined;
        const onKey = (e) => e.key === 'Escape' && onClose();
        const off = router.on('start', onClose);
        const previous = document.body.style.overflow;
        document.body.style.overflow = 'hidden';
        window.addEventListener('keydown', onKey);
        const fermee = ouvrirFenetre(() => { onClose(); return true; });
        return () => {
            fermee();
            off();
            window.removeEventListener('keydown', onKey);
            document.body.style.overflow = previous;
        };
    }, [open]);

    const initials = (user.name || '?').split(/\s+/).filter(Boolean).slice(0, 2).map((w) => w[0]).join('').toUpperCase();

    return (
        <div className={`lg:hidden fixed inset-0 z-50 ${open ? '' : 'pointer-events-none'}`} aria-hidden={!open}>
            <div
                className={`absolute inset-0 bg-gray-900/40 transition-opacity duration-200 ${open ? 'opacity-100' : 'opacity-0'}`}
                onClick={onClose}
            />
            <aside
                role="dialog"
                aria-modal="true"
                aria-label="Menu"
                className={`absolute inset-y-0 left-0 w-[86%] max-w-xs bg-primary-50 shadow-2xl flex flex-col transition-transform duration-200 ease-out ${open ? 'translate-x-0' : '-translate-x-full'}`}
            >
                <div className="flex items-center justify-between h-16 px-4 border-b border-primary-100 shrink-0">
                    <Link href="/" className="flex items-center gap-2.5">
                        <Logo icon className="h-8 w-auto" />
                        <span className="font-black text-sm uppercase tracking-tight text-gray-800">Manafie Agriculture</span>
                    </Link>
                    <button type="button" onClick={onClose} className="p-2 -mr-2 rounded-xl text-gray-400 hover:text-gray-700 hover:bg-white" aria-label="Fermer le menu">
                        <svg className="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24" strokeWidth="2"><path strokeLinecap="round" strokeLinejoin="round" d="M6 18L18 6M6 6l12 12" /></svg>
                    </button>
                </div>

                <div className="flex-1 overflow-y-auto overscroll-contain px-3 py-4">
                    <div className="flex items-center gap-3 bg-white rounded-2xl border border-primary-100 p-3 mb-4">
                        <span className="shrink-0 w-10 h-10 rounded-full bg-primary-600 text-white text-sm font-black flex items-center justify-center">{initials}</span>
                        <div className="min-w-0">
                            <div className="text-sm font-black text-gray-800 truncate">{user.name}</div>
                            <div className="text-[11px] font-bold text-primary-600 uppercase tracking-wide truncate">{farmName}</div>
                            {divisionName && <div className="text-[11px] font-semibold text-gray-400 truncate">{divisionName}</div>}
                        </div>
                    </div>

                    {needsFarmSelection && (
                        <div className="mb-4 text-xs font-bold text-amber-700 bg-amber-50 border border-amber-200 rounded-xl px-3 py-2">
                            Sélectionnez une ferme pour continuer
                        </div>
                    )}

                    {/* Mounted with the drawer's first opening of this page, so the current section is the one open. */}
                    <SidebarNav topItems={topItems} sections={sections} footerItem={footerItem} large />
                </div>

                <div className="shrink-0 border-t border-primary-100 bg-white/60 px-3 py-2 grid grid-cols-2 gap-1 text-sm font-bold">
                    {/* The installed app has no reload button of its own. */}
                    <button type="button" onClick={() => { onClose(); router.reload({ preserveScroll: true }); }}
                        className="col-span-2 flex items-center justify-center gap-2 px-3 py-3 rounded-xl text-primary-700 hover:bg-white">
                        <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15" /></svg>
                        Actualiser la page
                    </button>
                    <Link href={route('profile.edit')} className="px-3 py-3 rounded-xl text-gray-600 hover:bg-white text-center">Mon profil</Link>
                    <Link href={route('logout')} method="post" as="button" className="px-3 py-3 rounded-xl text-red-600 hover:bg-red-50">Déconnexion</Link>
                    {canChangeFarm && (
                        <Link href={route('farms.deactivate')} method="post" as="button" className="col-span-2 px-3 py-2.5 rounded-xl text-gray-500 hover:bg-white text-xs">Changer de ferme</Link>
                    )}
                </div>
            </aside>
        </div>
    );
}
