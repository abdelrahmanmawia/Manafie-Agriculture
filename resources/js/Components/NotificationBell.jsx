import { useEffect, useRef, useState } from 'react';
import { Link, router, usePage } from '@inertiajs/react';
import axios from 'axios';

// The top bar's bell (NotificationService): its count comes with every page
// (`notificationsNonLues`), its last notifications are fetched when it opens. A notification
// opens its page and is marked read.
export function quand(iso) {
    const d = new Date(iso);
    const min = Math.round((Date.now() - d.getTime()) / 60000);
    if (min < 1) return "à l'instant";
    if (min < 60) return `il y a ${min} min`;
    if (min < 24 * 60) return `il y a ${Math.round(min / 60)} h`;
    return d.toLocaleDateString('fr-FR', { day: '2-digit', month: 'short' });
}

export async function ouvrirNotification(n) {
    if (!n.lue) {
        await axios.post(route('notifications.lue', n.id)).catch(() => {});
    }
    if (n.url) router.visit(n.url);
    else router.reload({ only: ['notificationsNonLues'] });
}

export default function NotificationBell() {
    const { notificationsNonLues = 0 } = usePage().props;
    const [ouvert, setOuvert] = useState(false);
    const [liste, setListe] = useState(null);
    const ref = useRef(null);

    useEffect(() => {
        if (!ouvert) return undefined;
        axios.get(route('notifications.recentes')).then(({ data }) => setListe(data.notifications)).catch(() => setListe([]));
        const fermer = (e) => ref.current && !ref.current.contains(e.target) && setOuvert(false);
        const echap = (e) => e.key === 'Escape' && setOuvert(false);
        document.addEventListener('mousedown', fermer);
        document.addEventListener('keydown', echap);
        const off = router.on('start', () => setOuvert(false));
        return () => {
            document.removeEventListener('mousedown', fermer);
            document.removeEventListener('keydown', echap);
            off();
        };
    }, [ouvert]);

    return (
        <div className="relative" ref={ref}>
            <button
                type="button"
                onClick={() => setOuvert((o) => !o)}
                className="relative p-2.5 rounded-xl text-gray-500 hover:text-primary-700 hover:bg-white focus:outline-none"
                aria-label={notificationsNonLues > 0 ? `Notifications (${notificationsNonLues} non lues)` : 'Notifications'}
                aria-expanded={ouvert}
            >
                <svg className="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24" strokeWidth="2">
                    <path strokeLinecap="round" strokeLinejoin="round" d="M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9" />
                </svg>
                {notificationsNonLues > 0 && (
                    <span className="absolute top-1 right-1 min-w-[1.15rem] h-[1.15rem] px-1 rounded-full bg-red-600 text-white text-[10px] font-black flex items-center justify-center leading-none">
                        {notificationsNonLues > 99 ? '99+' : notificationsNonLues}
                    </span>
                )}
            </button>

            {ouvert && (
                <div className="fixed sm:absolute left-2 right-2 sm:left-auto sm:right-0 top-16 sm:top-auto sm:mt-2 sm:w-96 bg-white rounded-2xl shadow-2xl border border-gray-100 z-50 overflow-hidden">
                    <div className="flex items-center justify-between px-4 py-3 border-b border-gray-100">
                        <span className="text-sm font-black text-gray-800">Notifications</span>
                        {notificationsNonLues > 0 && (
                            <Link href={route('notifications.tout-lu')} method="post" as="button" preserveScroll className="text-xs font-bold text-primary-700 hover:underline">
                                Tout marquer comme lu
                            </Link>
                        )}
                    </div>
                    <div className="max-h-[60vh] overflow-y-auto">
                        {liste === null && <div className="px-4 py-6 text-sm text-gray-400 text-center">Chargement…</div>}
                        {liste?.length === 0 && <div className="px-4 py-8 text-sm text-gray-400 text-center">Aucune notification pour l'instant.</div>}
                        {liste?.map((n) => (
                            <button
                                key={n.id}
                                type="button"
                                onClick={() => ouvrirNotification(n)}
                                className={`w-full text-left px-4 py-3 border-b border-gray-50 hover:bg-primary-50 flex gap-3 ${n.lue ? '' : 'bg-primary-50/50'}`}
                            >
                                <span className={`mt-1.5 shrink-0 w-2 h-2 rounded-full ${n.lue ? 'bg-transparent' : 'bg-primary-600'}`} />
                                <span className="min-w-0">
                                    <span className={`block text-sm ${n.lue ? 'font-semibold text-gray-600' : 'font-black text-gray-800'}`}>{n.titre}</span>
                                    <span className="block text-xs text-gray-500 mt-0.5 line-clamp-2">{n.texte}</span>
                                    <span className="block text-[11px] text-gray-400 mt-1">{quand(n.date)}</span>
                                </span>
                            </button>
                        ))}
                    </div>
                    <Link href={route('notifications.index')} className="block text-center text-sm font-bold text-primary-700 py-3 hover:bg-primary-50">
                        Toutes les notifications et réglages
                    </Link>
                </div>
            )}
        </div>
    );
}
