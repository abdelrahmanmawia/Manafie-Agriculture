import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link } from '@inertiajs/react';
import Pagination from '@/Components/Pagination';
import useListFilters from '@/utils/useListFilters';
import { dateFr } from '@/utils/date';

// What each kind of line looks like.
const TYPES = {
    connexion: { icone: '🔑', classe: 'bg-sky-50 text-sky-700 border-sky-200' },
    page: { icone: '👁', classe: 'bg-gray-50 text-gray-600 border-gray-200' },
    action: { icone: '✏️', classe: 'bg-amber-50 text-amber-800 border-amber-200' },
    telechargement: { icone: '⬇️', classe: 'bg-violet-50 text-violet-700 border-violet-200' },
};
const RESULTATS = {
    refuse: 'bg-amber-100 text-amber-800',
    interdit: 'bg-red-100 text-red-700',
    erreur: 'bg-red-100 text-red-700',
};
const JOURS = ['dimanche', 'lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi'];
const MOIS = ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];

function jourLong(iso) {
    const d = new Date(`${iso}T12:00:00`);
    return `${JOURS[d.getDay()]} ${d.getDate()} ${MOIS[d.getMonth()]} ${d.getFullYear()}`;
}

function Tuile({ label, valeur, rouge, onClick }) {
    const Balise = onClick ? 'button' : 'div';
    return (
        <Balise type={onClick ? 'button' : undefined} onClick={onClick}
            className={`text-left rounded-2xl border p-4 ${rouge && valeur > 0 ? 'border-red-200 bg-red-50' : 'border-gray-100 bg-white'} ${onClick ? 'hover:border-primary-300' : ''}`}>
            <div className={`text-2xl font-black tabular-nums ${rouge && valeur > 0 ? 'text-red-700' : 'text-gray-900'}`}>{valeur}</div>
            <div className="text-xs font-bold text-gray-500 mt-0.5">{label}</div>
        </Balise>
    );
}

function Initiale({ nom }) {
    return (
        <span className="inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-primary-100 text-primary-800 text-xs font-black">
            {(nom || '?').trim().charAt(0).toUpperCase()}
        </span>
    );
}

// Days, then the consecutive lines of one account, so a session reads as one block.
function grouper(lignes) {
    const jours = [];
    for (const l of lignes) {
        let jour = jours[jours.length - 1];
        if (!jour || jour.date !== l.date) {
            jour = { date: l.date, blocs: [] };
            jours.push(jour);
        }
        const cle = l.user_id ?? `x-${l.email ?? ''}`;
        let bloc = jour.blocs[jour.blocs.length - 1];
        if (!bloc || bloc.cle !== cle) {
            bloc = { cle, compte: l.compte, role: l.role, ferme: l.ferme, appareil: l.appareil, ip: l.ip, user_id: l.user_id, lignes: [] };
            jour.blocs.push(bloc);
        }
        bloc.lignes.push(l);
    }
    return jours;
}

export default function Journal({ auth, filtres, periode, resume, enLigne, comptes, lignes, options, regles }) {
    const { values, set, reset, active } = useListFilters('journal.index', { ...filtres, alertes: filtres.alertes ? '1' : '' });
    const jours = grouper(lignes.data);
    const aujourdhui = new Date().toISOString().slice(0, 10);
    const exportUrl = route('journal.export', { ...Object.fromEntries(Object.entries(values).filter(([, v]) => v !== '' && v !== null && v !== undefined)), du: values.du || periode[0], au: values.au || periode[1] });
    const voirCompte = (id) => set('user_id', String(id));

    return (
        <AuthenticatedLayout
            user={auth.user}
            header={
                <div className="flex flex-wrap justify-between items-center gap-4">
                    <div>
                        <h2 className="font-bold text-2xl text-gray-900 tracking-tight leading-tight">Journal d'activité</h2>
                        <p className="text-sm text-gray-500 mt-1">Qui s'est connecté, ce qu'il a ouvert, modifié et téléchargé.</p>
                    </div>
                    <a href={exportUrl} className="px-4 py-2.5 rounded-xl bg-white border border-gray-200 text-sm font-bold text-gray-700 hover:border-primary-400">
                        Exporter en Excel
                    </a>
                </div>
            }
        >
            <Head title="Journal d'activité" />

            <div className="py-6 sm:py-8">
                <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
                    {/* TODAY */}
                    <section>
                        <h3 className="text-xs font-black uppercase tracking-widest text-gray-400 mb-2">Aujourd'hui</h3>
                        <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-3">
                            <Tuile label="Comptes actifs" valeur={resume.connectes} />
                            <Tuile label="Pages ouvertes" valeur={resume.pages} onClick={() => set('type', 'page')} />
                            <Tuile label="Modifications" valeur={resume.actions} onClick={() => set('type', 'action')} />
                            <Tuile label="Téléchargements" valeur={resume.telechargements} onClick={() => set('type', 'telechargement')} />
                            <Tuile label="Échecs de connexion" valeur={resume.echecs} rouge onClick={() => set('type', 'connexion')} />
                            <Tuile label="Alertes" valeur={resume.alertes} rouge onClick={() => set('alertes', '1')} />
                        </div>
                    </section>

                    <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
                        {/* ONLINE */}
                        <section className="bg-white rounded-2xl border border-gray-100 shadow-sm">
                            <div className="px-5 py-4 border-b border-gray-100">
                                <h3 className="text-sm font-black text-gray-800 uppercase tracking-tighter">En ligne maintenant</h3>
                                <p className="text-xs text-gray-500">Actifs ces 15 dernières minutes.</p>
                            </div>
                            {enLigne.length === 0 ? (
                                <p className="px-5 py-6 text-sm text-gray-400 italic">Personne en ce moment.</p>
                            ) : (
                                <ul className="divide-y divide-gray-50">
                                    {enLigne.map((e) => (
                                        <li key={e.user_id}>
                                            <button type="button" onClick={() => voirCompte(e.user_id)} className="w-full text-left px-5 py-3 flex gap-3 hover:bg-gray-50">
                                                <span className="relative">
                                                    <Initiale nom={e.compte} />
                                                    <span className="absolute -right-0.5 -bottom-0.5 h-2.5 w-2.5 rounded-full bg-green-500 ring-2 ring-white" />
                                                </span>
                                                <span className="min-w-0">
                                                    <span className="block text-sm font-bold text-gray-900">{e.compte} <span className="font-normal text-gray-400">· {e.role}</span></span>
                                                    <span className="block text-xs text-gray-600 truncate">{e.heure} · {e.libelle}</span>
                                                    <span className="block text-[11px] text-gray-400">{e.appareil}{e.ferme ? ` · ${e.ferme}` : ''}</span>
                                                </span>
                                            </button>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </section>

                        {/* ACCOUNTS */}
                        <section className="lg:col-span-2 bg-white rounded-2xl border border-gray-100 shadow-sm">
                            <div className="px-5 py-4 border-b border-gray-100">
                                <h3 className="text-sm font-black text-gray-800 uppercase tracking-tighter">Comptes</h3>
                                <p className="text-xs text-gray-500">Dernière connexion et activité du jour. Cliquez un compte pour voir son historique.</p>
                            </div>
                            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3 p-4 max-h-[26rem] overflow-y-auto">
                                {comptes.map((c) => (
                                    <button key={c.id} type="button" onClick={() => voirCompte(c.id)}
                                        className={`text-left rounded-xl border p-3 hover:border-primary-300 ${String(values.user_id) === String(c.id) ? 'border-primary-400 bg-primary-50' : 'border-gray-100'}`}>
                                        <div className="flex items-center gap-2">
                                            <Initiale nom={c.compte} />
                                            <div className="min-w-0">
                                                <div className="text-sm font-bold text-gray-900 truncate">{c.compte}</div>
                                                <div className="text-[11px] text-gray-400">{c.role}{c.ferme ? ` · ${c.ferme}` : ''}</div>
                                            </div>
                                            {c.echecs > 0 && <span className="ml-auto rounded-full bg-red-100 text-red-700 text-[10px] font-black px-2 py-0.5">{c.echecs} échec{c.echecs > 1 ? 's' : ''}</span>}
                                        </div>
                                        <div className="mt-2 text-xs text-gray-600">
                                            {c.connexion
                                                ? <>Connexion : {c.connexion.date === aujourdhui ? "aujourd'hui" : dateFr(c.connexion.date)} {c.connexion.heure} · {c.connexion.appareil}</>
                                                : <span className="text-gray-400">Aucune connexion enregistrée</span>}
                                        </div>
                                        <div className="mt-1.5 flex flex-wrap gap-1.5 text-[11px]">
                                            <span className="rounded-full bg-gray-100 px-2 py-0.5">👁 {c.jour.page}</span>
                                            <span className="rounded-full bg-amber-50 text-amber-800 px-2 py-0.5">✏️ {c.jour.action}</span>
                                            <span className="rounded-full bg-violet-50 text-violet-700 px-2 py-0.5">⬇️ {c.jour.telechargement}</span>
                                        </div>
                                    </button>
                                ))}
                            </div>
                        </section>
                    </div>

                    {/* FILTERS */}
                    <form data-sans-garde onSubmit={(e) => e.preventDefault()} className="bg-white rounded-2xl border border-gray-100 shadow-sm p-4">
                        <div>
                            <label htmlFor="j_search" className="block text-xs font-bold text-gray-500 mb-1">Rechercher</label>
                            <input id="j_search" type="search" value={values.search || ''} onChange={(e) => set('search', e.target.value)}
                                placeholder="Page, ouvrier, période, IP, e-mail…" className="w-full rounded-lg border-gray-200 text-sm" />
                        </div>
                        <div className="barre-filtres mt-3 grid grid-cols-2 md:grid-cols-5 gap-3 items-end">
                            <div>
                                <label htmlFor="j_compte" className="block text-xs font-bold text-gray-500 mb-1">Compte</label>
                                <select id="j_compte" value={values.user_id || ''} onChange={(e) => set('user_id', e.target.value)} className="w-full rounded-lg border-gray-200 text-sm">
                                    <option value="">Tous</option>
                                    {options.comptes.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
                                </select>
                            </div>
                            <div>
                                <label htmlFor="j_ferme" className="block text-xs font-bold text-gray-500 mb-1">Ferme</label>
                                <select id="j_ferme" value={values.farm_id || ''} onChange={(e) => set('farm_id', e.target.value)} className="w-full rounded-lg border-gray-200 text-sm">
                                    <option value="">Toutes</option>
                                    {options.fermes.map((f) => <option key={f.id} value={f.id}>{f.name}</option>)}
                                </select>
                            </div>
                            <div>
                                <label htmlFor="j_type" className="block text-xs font-bold text-gray-500 mb-1">Type</label>
                                <select id="j_type" value={values.type || ''} onChange={(e) => set('type', e.target.value)} className="w-full rounded-lg border-gray-200 text-sm">
                                    <option value="">Tous</option>
                                    {Object.entries(options.types).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
                                </select>
                            </div>
                            <div>
                                <label htmlFor="j_du" className="block text-xs font-bold text-gray-500 mb-1">Du</label>
                                <input id="j_du" type="date" value={values.du || periode[0]} onChange={(e) => set('du', e.target.value)} className="w-full rounded-lg border-gray-200 text-sm" />
                            </div>
                            <div>
                                <label htmlFor="j_au" className="block text-xs font-bold text-gray-500 mb-1">Au</label>
                                <input id="j_au" type="date" value={values.au || periode[1]} onChange={(e) => set('au', e.target.value)} className="w-full rounded-lg border-gray-200 text-sm" />
                            </div>
                        </div>
                        <div className="mt-3 flex flex-wrap items-center gap-3">
                            <label className="inline-flex items-center gap-2 text-sm font-bold text-gray-700">
                                <input type="checkbox" className="rounded border-gray-300 text-red-600" checked={values.alertes === '1'} onChange={(e) => set('alertes', e.target.checked ? '1' : '')} />
                                Seulement les alertes et les refus
                            </label>
                            {active && <button type="button" onClick={reset} className="text-xs font-bold text-primary-700 underline">Effacer les filtres</button>}
                            <span className="ml-auto text-xs text-gray-400">
                                En rouge : accès interdit, {regles.echecs[0]} échecs de connexion en {regles.echecs[1]} min, nouvel appareil, téléchargement avant {regles.heures[0]} h ou après {regles.heures[1]} h.
                            </span>
                        </div>
                    </form>

                    {/* THE LOG */}
                    <section className="bg-white rounded-2xl border border-gray-100 shadow-sm overflow-hidden">
                        {jours.length === 0 ? (
                            <p className="px-6 py-10 text-sm text-gray-400 italic text-center">Rien sur cette période avec ces filtres.</p>
                        ) : jours.map((jour) => (
                            <div key={jour.date}>
                                <div className="sticky top-0 z-10 bg-gray-50 border-y border-gray-100 px-5 py-2 text-xs font-black uppercase tracking-widest text-gray-500 first-letter:uppercase">
                                    {jourLong(jour.date)}
                                </div>
                                {jour.blocs.map((bloc, i) => (
                                    <div key={`${jour.date}-${i}`} className="px-4 sm:px-5 py-3 border-b border-gray-50 last:border-0">
                                        <div className="flex flex-wrap items-center gap-2 mb-2">
                                            <Initiale nom={bloc.compte} />
                                            {bloc.user_id
                                                ? <button type="button" onClick={() => voirCompte(bloc.user_id)} className="text-sm font-bold text-gray-900 hover:underline">{bloc.compte}</button>
                                                : <span className="text-sm font-bold text-gray-900">{bloc.compte}</span>}
                                            <span className="text-xs text-gray-400">{[bloc.role, bloc.ferme, bloc.appareil, bloc.ip].filter(Boolean).join(' · ')}</span>
                                        </div>
                                        <ul className="sm:ml-10 space-y-1">
                                            {bloc.lignes.map((l) => {
                                                const t = TYPES[l.type] || TYPES.page;
                                                return (
                                                    <li key={l.id} className={`flex items-start gap-2 rounded-lg px-2 py-1 text-sm ${l.alerte ? 'bg-red-50 ring-1 ring-red-200' : ''}`}>
                                                        <span className="w-16 shrink-0 text-xs text-gray-400 tabular-nums pt-0.5">{l.heure}</span>
                                                        <span title={l.type_label} className={`shrink-0 rounded-md border px-1.5 text-xs ${t.classe}`}>{t.icone}</span>
                                                        <span className="min-w-0 flex-1 break-words">
                                                            {l.lien ? <Link href={l.lien} className="text-gray-800 hover:text-primary-700 hover:underline">{l.libelle}</Link> : <span className="text-gray-800">{l.libelle}</span>}
                                                            {l.email && !l.user_id && <span className="text-xs text-gray-500"> · {l.email}</span>}
                                                            {l.resultat !== 'ok' && <span className={`ml-1.5 rounded-full px-2 py-0.5 text-[10px] font-black uppercase ${RESULTATS[l.resultat] || ''}`}>{l.resultat_label}</span>}
                                                        </span>
                                                        {l.ip !== bloc.ip && <span className="hidden sm:inline text-[11px] text-gray-400">{l.ip}</span>}
                                                    </li>
                                                );
                                            })}
                                        </ul>
                                    </div>
                                ))}
                            </div>
                        ))}
                        <Pagination paginator={lignes} />
                    </section>

                    <p className="text-xs text-gray-400">
                        Le journal garde ce qui a été ouvert ou modifié, jamais ce qui a été tapé (ni mot de passe, ni RIB, ni CIN, ni recherche).
                        Pages ouvertes gardées {regles.garde[0]} mois, le reste {regles.garde[1]} mois. Personne ne peut modifier ou effacer une ligne.
                    </p>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
