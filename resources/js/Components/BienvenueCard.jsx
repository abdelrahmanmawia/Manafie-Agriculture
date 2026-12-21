import { useState } from 'react';
import { Link, router, usePage } from '@inertiajs/react';
import EtapeLien from '@/Components/EtapeLien';

// First steps of a new account (GuideService::bienvenue(), shared as `bienvenue` until closed):
// who it is, what it can open, the first steps of its main domain, and the link to the guide.
export default function BienvenueCard() {
    const { bienvenue, auth } = usePage().props;
    // On a phone the steps fold under a button, so the card doesn't push the page off the screen.
    const [etapesOuvertes, setEtapesOuvertes] = useState(false);
    if (!bienvenue || route().current('aide')) return null;

    const fermer = () => router.post(route('aide.vu'), {}, { preserveScroll: true, preserveState: true });
    // On a phone the whole card shows on the home page only; elsewhere it is one line, so the
    // page itself starts on the first screen.
    const accueil = route().current('dashboard');

    return (
        <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 pt-3 sm:pt-6">
            {!accueil && (
                <div className="sm:hidden flex items-center gap-2 bg-white border border-primary-200 rounded-xl pl-3 pr-1 py-1">
                    <span className="text-[10px] font-black uppercase tracking-widest text-primary-600 shrink-0">Bienvenue</span>
                    <Link href={route('aide')} className="flex-1 min-w-0 truncate text-sm font-bold text-gray-700 py-1.5">Voir le guide de votre compte →</Link>
                    <button type="button" onClick={fermer} className="p-2 text-gray-300 hover:text-gray-500 shrink-0" aria-label="Ne plus afficher">
                        <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" strokeWidth="2"><path strokeLinecap="round" strokeLinejoin="round" d="M6 18L18 6M6 6l12 12" /></svg>
                    </button>
                </div>
            )}
            <div className={`bg-white border-2 border-primary-200 rounded-2xl shadow-sm p-4 sm:p-5 relative ${accueil ? '' : 'hidden sm:block'}`}>
                <button type="button" onClick={fermer} className="absolute top-3 right-3 text-gray-300 hover:text-gray-500" aria-label="Fermer">
                    <svg className="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" strokeWidth="2"><path strokeLinecap="round" strokeLinejoin="round" d="M6 18L18 6M6 6l12 12" /></svg>
                </button>
                <div className="text-[10px] font-black uppercase tracking-widest text-primary-600">Bienvenue</div>
                <div className="text-base sm:text-lg font-black text-gray-800 mt-0.5 pr-6">Bonjour {auth.user.name} — votre compte : {bienvenue.role}</div>
                {bienvenue.niveaux.length > 0 ? (
                    <p className="text-sm text-gray-600 mt-1">
                        Vous avez accès à : {bienvenue.niveaux.map((n) => `${n.label} (${n.niveau})`).join(', ')}.
                    </p>
                ) : (
                    <p className="text-sm text-amber-700 mt-1">Votre compte n'a encore accès à aucun domaine : demandez un accès à l'administrateur.</p>
                )}
                {bienvenue.etapes.length > 0 && (
                    <button type="button" onClick={() => setEtapesOuvertes((o) => !o)} className="sm:hidden mt-3 text-sm font-bold text-primary-700" aria-expanded={etapesOuvertes}>
                        {etapesOuvertes ? 'Masquer les premières étapes' : `Voir les ${bienvenue.etapes.length} premières étapes`}
                    </button>
                )}
                {bienvenue.etapes.length > 0 && (
                    <div className={`mt-4 ${etapesOuvertes ? '' : 'hidden sm:block'}`}>
                        <div className="text-[10px] font-black uppercase tracking-widest text-gray-400 mb-2">Pour commencer · {bienvenue.section}</div>
                        <ol className="space-y-2">
                            {bienvenue.etapes.map((e, i) => (
                                <li key={i} className="flex gap-3 text-sm text-gray-700">
                                    <span className="shrink-0 w-6 h-6 rounded-full bg-primary-50 text-primary-700 text-xs font-black flex items-center justify-center">{i + 1}</span>
                                    <span className="pt-0.5">{e.texte} <EtapeLien lien={e.lien} className="ml-1" /></span>
                                </li>
                            ))}
                        </ol>
                    </div>
                )}
                <div className="flex flex-wrap items-center gap-3 mt-4 sm:mt-5">
                    <Link href={route('aide')} className="px-4 py-2 rounded-xl bg-primary-600 text-white text-sm font-bold hover:bg-primary-700">Voir le guide complet</Link>
                    <button type="button" onClick={fermer} className="px-4 py-2 rounded-xl text-sm font-bold text-gray-500 hover:bg-gray-100">Ne plus afficher</button>
                </div>
                <p className="text-xs text-gray-400 mt-3">Le guide reste dans le menu, en bas : « Aide ».</p>
            </div>
        </div>
    );
}
