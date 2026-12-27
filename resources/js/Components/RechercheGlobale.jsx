import { Fragment, useEffect, useMemo, useRef, useState } from 'react';
import { Dialog, Transition } from '@headlessui/react';
import { router } from '@inertiajs/react';
import { ouvrirFenetre } from '@/utils/retourFenetre';

// The search at the top of every page: workers, quinzaines, équipes, products, matériel,
// suppliers, bills, treatment orders (the server's RechercheService, each kind only for an account
// that can open it) and the app's own pages (matched here, from the sidebar the account has).
// Ctrl+K / ⌘K or "/" opens it from anywhere; arrows + Enter, or a tap.

const normaliser = (texte) => String(texte ?? '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();

const ICONES = {
    page: 'M4 6h16M4 12h16M4 18h7',
    employe: 'M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z',
    quinzaine: 'M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z',
    equipe: 'M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0z',
    produit: 'M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4',
    vehicule: 'M9 17a2 2 0 11-4 0 2 2 0 014 0zM19 17a2 2 0 11-4 0 2 2 0 014 0zM13 16V6a1 1 0 00-1-1H4a1 1 0 00-1 1v10a1 1 0 001 1h1m8-1a1 1 0 01-1 1H9m4-1V8a1 1 0 011-1h2.586a1 1 0 01.707.293l3.414 3.414a1 1 0 01.293.707V16a1 1 0 01-1 1h-1m-6-1a1 1 0 001 1h1M5 17a2 2 0 104 0m-4 0a2 2 0 114 0m6 0a2 2 0 104 0m-4 0a2 2 0 114 0',
    fournisseur: 'M3 3h2l.4 2M7 13h10l4-8H5.4M7 13L5.4 5M7 13l-2.293 2.293c-.63.63-.184 1.707.707 1.707H17m0 0a2 2 0 100 4 2 2 0 000-4zm-8 2a2 2 0 11-4 0 2 2 0 014 0z',
    facture: 'M9 14l6-6m-5.5.5h.01m4.99 5h.01M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16l3.5-2 3.5 2 3.5-2 3.5 2z',
    ordre: 'M19.428 15.428a2 2 0 00-1.022-.547l-2.387-.477a6 6 0 00-3.86.517l-.318.158a6 6 0 01-3.86.517L6.05 15.21a2 2 0 00-1.806.547M8 4h8l-1 1v5.172a2 2 0 00.586 1.414l5 5c1.26 1.26.367 3.414-1.415 3.414H4.828c-1.782 0-2.674-2.154-1.414-3.414l5-5A2 2 0 009 10.172V5L8 4z',
};

const Icone = ({ type, className = 'w-4 h-4' }) => (
    <svg className={className} fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d={ICONES[type] || ICONES.page} />
    </svg>
);

const Loupe = ({ className = 'w-5 h-5' }) => (
    <svg className={className} fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M21 21l-4.35-4.35M17 11A6 6 0 115 11a6 6 0 0112 0z" />
    </svg>
);

const estMac = typeof navigator !== 'undefined' && /Mac|iPhone|iPad/.test(navigator.platform || '');

/** The search's opener for the top bar: a field-like button from 640px, a magnifier below. */
export function BoutonRecherche({ onOuvrir }) {
    return (
        <>
            <button type="button" onClick={onOuvrir}
                className="hidden sm:flex items-center gap-2 w-56 lg:w-72 px-3 py-2 rounded-xl border-2 border-gray-100 bg-white text-sm text-gray-400 hover:border-primary-200 hover:text-gray-500 shadow-sm transition">
                <Loupe className="w-4 h-4" />
                <span className="flex-1 text-left">Rechercher…</span>
                <kbd className="text-[10px] font-bold text-gray-400 border border-gray-200 rounded px-1.5 py-0.5">{estMac ? '⌘' : 'Ctrl'} K</kbd>
            </button>
            <button type="button" onClick={onOuvrir} aria-label="Rechercher"
                className="sm:hidden p-2.5 rounded-xl text-gray-500 hover:text-primary-700 hover:bg-white">
                <Loupe className="w-6 h-6" />
            </button>
        </>
    );
}

/** `pages`: the sidebar's entries [{ label, section, url }]. */
export default function RechercheGlobale({ ouvert, setOuvert, pages = [] }) {
    const [texte, setTexte] = useState('');
    const [groupes, setGroupes] = useState([]);
    const [chargement, setChargement] = useState(false);
    const [erreur, setErreur] = useState(false);
    const [actif, setActif] = useState(0);
    const champ = useRef(null);
    const liste = useRef(null);

    // Ctrl+K / ⌘K anywhere; "/" when not typing in a field.
    useEffect(() => {
        const touche = (e) => {
            if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') {
                e.preventDefault();
                setOuvert(true);
                return;
            }
            const el = document.activeElement;
            const saisie = el && (el.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(el.tagName));
            if (e.key === '/' && !saisie && !e.ctrlKey && !e.metaKey && !e.altKey) {
                e.preventDefault();
                setOuvert(true);
            }
        };
        window.addEventListener('keydown', touche);
        return () => window.removeEventListener('keydown', touche);
    }, [setOuvert]);

    // Any visit closes it.
    useEffect(() => router.on('start', () => setOuvert(false)), [setOuvert]);

    // The phone's back button too.
    useEffect(() => {
        if (!ouvert) return undefined;
        return ouvrirFenetre(() => { setOuvert(false); return true; });
    }, [ouvert, setOuvert]);

    useEffect(() => {
        if (!ouvert) {
            setTexte('');
            setGroupes([]);
            setErreur(false);
        }
    }, [ouvert]);

    // The server's part, a moment after the typing stops.
    useEffect(() => {
        const q = texte.trim();
        if (q.length < 2) {
            setGroupes([]);
            setChargement(false);
            return undefined;
        }
        const annuler = new AbortController();
        setChargement(true);
        const minuteur = setTimeout(() => {
            fetch(route('recherche', { q }), { headers: { Accept: 'application/json' }, signal: annuler.signal, credentials: 'same-origin' })
                .then((r) => (r.ok ? r.json() : Promise.reject(r)))
                .then((d) => { setGroupes(d.groupes || []); setErreur(false); setChargement(false); })
                .catch((e) => { if (e?.name !== 'AbortError') { setErreur(true); setChargement(false); } });
        }, 200);
        return () => { clearTimeout(minuteur); annuler.abort(); };
    }, [texte]);

    const pagesTrouvees = useMemo(() => {
        const mots = normaliser(texte).split(/\s+/).filter(Boolean);
        if (!mots.length) return [];
        return pages
            .filter((p) => { const t = normaliser(`${p.label} ${p.section ?? ''}`); return mots.every((m) => t.includes(m)); })
            .slice(0, 5)
            .map((p) => ({ titre: p.label, detail: p.section, url: p.url }));
    }, [texte, pages]);

    const tous = useMemo(() => {
        const g = pagesTrouvees.length ? [{ type: 'page', titre: 'Pages', resultats: pagesTrouvees }, ...groupes] : groupes;
        let i = 0;
        return g.map((groupe) => ({ ...groupe, resultats: groupe.resultats.map((r) => ({ ...r, index: i++ })) }));
    }, [pagesTrouvees, groupes]);
    const nombre = tous.reduce((n, g) => n + g.resultats.length, 0);

    useEffect(() => setActif(0), [texte, nombre]);
    useEffect(() => {
        liste.current?.querySelector(`[data-index="${actif}"]`)?.scrollIntoView({ block: 'nearest' });
    }, [actif]);

    const ouvrir = (r) => {
        if (r.externe) {
            window.open(r.url, '_blank', 'noopener');
            setOuvert(false);
        } else {
            setOuvert(false);
            router.visit(r.url);
        }
    };

    const clavier = (e) => {
        if (e.key === 'ArrowDown') { e.preventDefault(); setActif((a) => (nombre ? (a + 1) % nombre : 0)); }
        else if (e.key === 'ArrowUp') { e.preventDefault(); setActif((a) => (nombre ? (a - 1 + nombre) % nombre : 0)); }
        else if (e.key === 'Enter') {
            const r = tous.flatMap((g) => g.resultats).find((x) => x.index === actif);
            if (r) { e.preventDefault(); ouvrir(r); }
        }
    };

    const q = texte.trim();

    return (
        <Transition show={ouvert} as={Fragment}>
            <Dialog as="div" className="relative z-[70]" onClose={() => setOuvert(false)} initialFocus={champ}>
                <Transition.Child as={Fragment} enter="ease-out duration-150" enterFrom="opacity-0" enterTo="opacity-100" leave="ease-in duration-100" leaveFrom="opacity-100" leaveTo="opacity-0">
                    <div className="fixed inset-0 bg-gray-900/40" />
                </Transition.Child>
                <div className="fixed inset-0 sm:p-6 sm:pt-[10vh]">
                    <Transition.Child as={Fragment} enter="ease-out duration-150" enterFrom="opacity-0 sm:scale-95" enterTo="opacity-100 sm:scale-100" leave="ease-in duration-100" leaveFrom="opacity-100 sm:scale-100" leaveTo="opacity-0 sm:scale-95">
                        <Dialog.Panel className="mx-auto flex flex-col h-full sm:h-auto sm:max-h-[75vh] w-full sm:max-w-xl bg-white sm:rounded-2xl shadow-2xl overflow-hidden">
                            <Dialog.Title className="sr-only">Rechercher</Dialog.Title>
                            <div className="flex items-center gap-2 px-3 sm:px-4 border-b border-gray-100 pt-[env(safe-area-inset-top)]">
                                <Loupe className="w-5 h-5 text-gray-400 shrink-0" />
                                <input
                                    ref={champ}
                                    type="search"
                                    value={texte}
                                    onChange={(e) => setTexte(e.target.value)}
                                    onKeyDown={clavier}
                                    placeholder="Ouvrier, CIN, produit, facture, quinzaine…"
                                    enterKeyHint="search"
                                    autoComplete="off"
                                    aria-label="Rechercher"
                                    aria-controls="recherche-resultats"
                                    className="flex-1 min-w-0 border-0 focus:ring-0 py-4 text-base text-gray-900 placeholder:text-gray-400"
                                />
                                {chargement && <span className="w-4 h-4 shrink-0 rounded-full border-2 border-gray-200 border-t-primary-600 animate-spin" aria-hidden="true" />}
                                <button type="button" onClick={() => setOuvert(false)} className="shrink-0 px-2 py-2 text-sm font-bold text-gray-500 hover:text-gray-800 sm:text-xs sm:border sm:border-gray-200 sm:rounded-lg sm:px-2 sm:py-1">
                                    <span className="sm:hidden">Fermer</span><span className="hidden sm:inline">Échap</span>
                                </button>
                            </div>

                            <div ref={liste} id="recherche-resultats" role="listbox" aria-label="Résultats" className="flex-1 overflow-y-auto overscroll-contain py-2">
                                {q.length < 2 && (
                                    <div className="px-4 py-6 text-sm text-gray-500 space-y-2">
                                        <p className="font-bold text-gray-700">Tapez au moins 2 lettres.</p>
                                        <p>Un ouvrier (nom, CIN, téléphone), une quinzaine (« décembre », « 15/12 »), une équipe, un produit, un véhicule, un fournisseur, une facture (numéro), un ordre (« OT-12 ») ou une page (« carburant »).</p>
                                    </div>
                                )}
                                {q.length >= 2 && erreur && (
                                    <p className="px-4 py-6 text-sm text-amber-700">La recherche n'a pas pu se faire. Vérifiez la connexion et réessayez.</p>
                                )}
                                {q.length >= 2 && !erreur && !chargement && nombre === 0 && (
                                    <p className="px-4 py-6 text-sm text-gray-500">Aucun résultat pour « {q} ».</p>
                                )}
                                {tous.map((groupe) => (
                                    <div key={groupe.type} className="py-1">
                                        <p className="px-4 pt-2 pb-1 text-[11px] font-extrabold uppercase tracking-wider text-gray-400">{groupe.titre}</p>
                                        {groupe.resultats.map((r) => (
                                            <button
                                                key={`${groupe.type}-${r.index}`}
                                                type="button"
                                                role="option"
                                                aria-selected={r.index === actif}
                                                data-index={r.index}
                                                onMouseMove={() => setActif(r.index)}
                                                onClick={() => ouvrir(r)}
                                                className={`w-full flex items-center gap-3 px-4 py-2.5 text-left ${r.index === actif ? 'bg-primary-50' : ''}`}
                                            >
                                                <span className={`shrink-0 w-8 h-8 rounded-lg flex items-center justify-center ${r.index === actif ? 'bg-primary-100 text-primary-700' : 'bg-gray-100 text-gray-500'}`}>
                                                    <Icone type={groupe.type} />
                                                </span>
                                                <span className="min-w-0 flex-1">
                                                    <span className="block text-sm font-semibold text-gray-900 truncate">{r.titre}</span>
                                                    {r.detail && <span className="block text-xs text-gray-500 truncate">{r.detail}</span>}
                                                </span>
                                                {r.badge && <span className="shrink-0 text-[10px] font-bold uppercase text-gray-500 bg-gray-100 rounded-full px-2 py-0.5">{r.badge}</span>}
                                                {r.externe && <span className="shrink-0 text-[10px] font-bold text-gray-400">PDF</span>}
                                            </button>
                                        ))}
                                    </div>
                                ))}
                            </div>
                            <div className="hidden sm:flex items-center gap-4 px-4 py-2 border-t border-gray-100 text-[11px] text-gray-400">
                                <span><kbd className="font-bold">↑ ↓</kbd> choisir</span>
                                <span><kbd className="font-bold">Entrée</kbd> ouvrir</span>
                                <span><kbd className="font-bold">Échap</kbd> fermer</span>
                            </div>
                        </Dialog.Panel>
                    </Transition.Child>
                </div>
            </Dialog>
        </Transition>
    );
}
