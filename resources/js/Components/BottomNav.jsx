import { useEffect, useState } from 'react';
import { Link } from '@inertiajs/react';

// The phone's bottom bar (below lg, like MobileDrawer): the few pages this account opens all
// day, chosen by the layout from its levels, then "Menu", which opens the drawer with the rest.
// It steps aside while the keyboard is open (a field has the focus), so it doesn't ride on top
// of it. Its height is kept in --barre-bas on <html> (0 when it isn't shown): a page's own bar
// at the bottom of the screen sits on top of it with `bottom: var(--barre-bas, 0px)`.
const HAUTEUR = 'calc(3.5rem + env(safe-area-inset-bottom))';

const saisieClavier = (el) => !!el && (
    el.isContentEditable
    || el.tagName === 'TEXTAREA'
    || el.tagName === 'SELECT'
    || (el.tagName === 'INPUT' && !['checkbox', 'radio', 'button', 'submit', 'reset', 'file', 'range', 'color'].includes(el.type))
);

const actif = (match) => [].concat(match).some((m) => route().current(m));

export default function BottomNav({ items, onMenu }) {
    const [petit, setPetit] = useState(() => typeof window !== 'undefined' && window.matchMedia('(max-width: 1023.98px)').matches);
    const [clavier, setClavier] = useState(false);

    useEffect(() => {
        const mq = window.matchMedia('(max-width: 1023.98px)');
        const onMq = () => setPetit(mq.matches);
        const onIn = (e) => setClavier(saisieClavier(e.target));
        // Leaving one field for the next fires focusout then focusin: look once the focus has landed.
        const onOut = () => setTimeout(() => setClavier(saisieClavier(document.activeElement)), 0);
        mq.addEventListener('change', onMq);
        document.addEventListener('focusin', onIn);
        document.addEventListener('focusout', onOut);
        return () => {
            mq.removeEventListener('change', onMq);
            document.removeEventListener('focusin', onIn);
            document.removeEventListener('focusout', onOut);
        };
    }, []);

    const visible = items.length > 0 && petit && !clavier;

    useEffect(() => {
        document.documentElement.style.setProperty('--barre-bas', visible ? HAUTEUR : '0px');
        return () => document.documentElement.style.setProperty('--barre-bas', '0px');
    }, [visible]);

    if (items.length === 0) return null;

    return (
        <nav
            aria-label="Navigation rapide"
            className={`lg:hidden fixed inset-x-0 bottom-0 z-30 bg-white/95 backdrop-blur border-t border-gray-200 shadow-[0_-2px_10px_rgba(0,0,0,0.05)] pb-[env(safe-area-inset-bottom)] transition-transform duration-150 ${visible ? '' : 'translate-y-full'}`}
        >
            <ul className="flex h-14">
                {items.map((item) => {
                    const courant = actif(item.match);
                    return (
                        <li key={item.href} className="flex-1 min-w-0">
                            <Link
                                href={route(item.href, item.params)}
                                aria-current={courant ? 'page' : undefined}
                                className={`relative h-full flex flex-col items-center justify-center gap-0.5 px-1 ${courant ? 'text-primary-700' : 'text-gray-500 active:text-primary-700'}`}
                            >
                                {courant && <span className="absolute top-0 inset-x-4 h-0.5 rounded-b bg-primary-600" />}
                                <Icone d={item.icon} />
                                <span className={`text-[10px] leading-tight truncate max-w-full ${courant ? 'font-black' : 'font-semibold'}`}>{item.label}</span>
                            </Link>
                        </li>
                    );
                })}
                <li className="flex-1 min-w-0">
                    <button type="button" onClick={onMenu} className="h-full w-full flex flex-col items-center justify-center gap-0.5 px-1 text-gray-500 active:text-primary-700" aria-label="Ouvrir le menu">
                        <Icone d="M4 6h16M4 12h16M4 18h16" />
                        <span className="text-[10px] leading-tight font-semibold">Menu</span>
                    </button>
                </li>
            </ul>
        </nav>
    );
}

function Icone({ d }) {
    return (
        <svg className="w-6 h-6 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
            {[].concat(d).map((p) => <path key={p} strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d={p} />)}
        </svg>
    );
}
