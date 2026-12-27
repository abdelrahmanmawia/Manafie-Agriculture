import { useEffect, useRef, useState } from 'react';
import { router } from '@inertiajs/react';
import { estInstallee } from '@/utils/pwa';

// The installed app (home screen) has no browser bar, so no reload button and no browser
// pull-to-refresh: pulling the page down from its top reloads its figures (an Inertia reload,
// what was typed stays). Only in the installed app — the browser has its own — and not inside a
// window or a box scrolled away from its top. The menu has "Actualiser" too (MobileDrawer).

const SEUIL = 70;
const MAX = 110;

const fenetreOuverte = () => [...document.querySelectorAll('[role="dialog"], [role="alertdialog"]')].some((d) => {
    const r = d.getBoundingClientRect();
    return r.width > 0 && r.height > 0 && r.right > 0 && r.left < window.innerWidth;
});

// The finger starts in a box that has scrolled down (a list, the Grid): that box scrolls, not this.
const dansBoiteDefilee = (el) => {
    for (let n = el; n && n !== document.body; n = n.parentElement) {
        if (n.scrollTop > 0) return true;
    }
    return false;
};

export default function TirerPourActualiser() {
    const [distance, setDistance] = useState(0);
    const [chargement, setChargement] = useState(false);
    const geste = useRef(null);
    const tire = useRef(0);
    const tirer = (d) => { tire.current = d; setDistance(d); };

    useEffect(() => {
        if (!estInstallee()) return undefined;

        const debut = (e) => {
            geste.current = null;
            if (chargement || e.touches.length !== 1 || window.scrollY > 0 || fenetreOuverte() || dansBoiteDefilee(e.target)) return;
            geste.current = { x: e.touches[0].clientX, y: e.touches[0].clientY, sens: null };
        };
        const bouge = (e) => {
            const g = geste.current;
            if (!g) return;
            const dx = e.touches[0].clientX - g.x;
            const dy = e.touches[0].clientY - g.y;
            if (g.sens === null && (Math.abs(dx) > 8 || Math.abs(dy) > 8)) {
                g.sens = dy > 0 && Math.abs(dy) > Math.abs(dx) ? 'bas' : 'autre';
            }
            if (g.sens !== 'bas' || window.scrollY > 0) {
                if (g.sens === 'autre') geste.current = null;
                tirer(0);
                return;
            }
            tirer(Math.min(dy * 0.5, MAX));
        };
        const fin = () => {
            const g = geste.current;
            geste.current = null;
            const pret = g?.sens === 'bas' && tire.current >= SEUIL;
            tirer(0);
            if (pret) {
                setChargement(true);
                router.reload({ preserveScroll: true, onFinish: () => setChargement(false) });
            }
        };

        window.addEventListener('touchstart', debut, { passive: true });
        window.addEventListener('touchmove', bouge, { passive: true });
        window.addEventListener('touchend', fin, { passive: true });
        window.addEventListener('touchcancel', fin, { passive: true });
        return () => {
            window.removeEventListener('touchstart', debut);
            window.removeEventListener('touchmove', bouge);
            window.removeEventListener('touchend', fin);
            window.removeEventListener('touchcancel', fin);
        };
    }, [chargement]);

    if (!chargement && distance <= 4) return null;
    const pret = distance >= SEUIL;
    const y = chargement ? SEUIL : distance;

    return (
        <div aria-live="polite" className="fixed inset-x-0 top-0 z-40 flex justify-center pointer-events-none" style={{ transform: `translateY(${y}px)` }}>
            <div className={`-mt-5 flex items-center gap-2 rounded-full bg-white shadow-lg border px-3 py-2 text-xs font-bold ${pret || chargement ? 'border-primary-300 text-primary-700' : 'border-gray-200 text-gray-500'}`}>
                {chargement ? (
                    <span className="w-4 h-4 rounded-full border-2 border-primary-200 border-t-primary-600 animate-spin" aria-hidden="true" />
                ) : (
                    <svg className="w-4 h-4 transition-transform" style={{ transform: `rotate(${pret ? 180 : 0}deg)` }} fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2.5" d="M19 14l-7 7m0 0l-7-7m7 7V3" />
                    </svg>
                )}
                <span>{chargement ? 'Actualisation…' : pret ? 'Relâchez pour actualiser' : 'Tirez pour actualiser'}</span>
            </div>
        </div>
    );
}
