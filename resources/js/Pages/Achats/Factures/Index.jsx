import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import Modal from '@/Components/Modal';
import SecondaryButton from '@/Components/SecondaryButton';
import DangerButton from '@/Components/DangerButton';
import FactureForm from '@/Components/Achats/FactureForm';
import Onglets from '@/Components/Achats/Onglets';
import FactureFichier from '@/Components/Achats/FactureFichier';
import { formatNumber } from '@/Helpers/formatNumber';
import { peutSaisir } from '@/utils/acces';

import { dateFr } from '@/utils/date';
import { formatMAD as dh } from '@/utils/number';
import SearchSelect from '@/Components/SearchSelect';
import { UNIT_TYPE_LABELS } from '@/utils/stockLabels';
const STATUT_CLASSES = { non_recue: 'bg-gray-200 text-gray-700', a_payer: 'bg-amber-100 text-amber-800', payee: 'bg-green-100 text-green-800' };
// What a bill tied to the pointage does there.
const POINTAGE = { ajoutee: ['→ coût pointage', 'bg-blue-50 text-blue-700'], controlee: ['contrôlée', 'bg-violet-50 text-violet-700'] };

function Carte({ label, value, hint, tone = 'text-gray-900' }) {
    return (
        <div className="bg-white rounded-2xl border border-gray-100 shadow-sm p-4">
            <div className="text-[11px] font-bold uppercase tracking-wide text-gray-500">{label}</div>
            <div className={`text-xl sm:text-2xl font-black mt-1 ${tone}`}>{value}</div>
            {hint && <div className="text-xs font-semibold text-gray-500 mt-1">{hint}</div>}
        </div>
    );
}

// Every bill missing in the year, whatever its kind, in one list: the monthly ones, the labour
// companies' under contract, the interim's and the transporter's — each with its "Saisir".
function ASaisir({ mensuelles, mainOeuvre, controlees, periodes, canManage, onSaisir }) {
    const lignes = [
        ...mensuelles.map(m => ({
            cle: `m-${m.supplier_id}-${m.type}`, quoi: <><strong>{m.fournisseur}</strong> — {m.type_label}</>, quand: m.mois.map(x => x.label).join(', '),
            initial: () => {
                const [a, mo] = m.mois[0].mois.split('-').map(Number);
                return { supplier_id: String(m.supplier_id), type: m.type, periode_debut: `${m.mois[0].mois}-01`, periode_fin: new Date(Date.UTC(a, mo, 0)).toISOString().slice(0, 10) };
            },
        })),
        ...mainOeuvre.map(m => ({
            cle: `o-${m.supplier_id}-${m.periode}`, quoi: <><strong>{m.prestataire}</strong> — Main-d'œuvre</>, quand: m.label,
            initial: () => { const p = periodes.find(x => x.key === m.periode); return { supplier_id: String(m.supplier_id), type: 'main_oeuvre', periode_debut: p?.start_date, periode_fin: p?.end_date }; },
        })),
        ...controlees.flatMap(m => m.types.map(t => ({
            cle: `c-${m.periode}-${t.type}`, quoi: <><strong>{t.type_label}</strong> <span className="font-normal">(calcul du pointage : {dh(t.calcule)})</span></>, quand: m.label,
            initial: () => { const p = periodes.find(x => x.key === m.periode); return { type: t.type, periode_debut: p?.start_date, periode_fin: p?.end_date }; },
        }))),
    ];
    if (lignes.length === 0) return null;

    return (
        <div className="rounded-2xl border border-amber-200 bg-amber-50 p-4">
            <div className="text-sm font-black text-amber-900 mb-2">À saisir : {lignes.length} facture{lignes.length > 1 ? 's' : ''} manquante{lignes.length > 1 ? 's' : ''}</div>
            <ul className="divide-y divide-amber-200/70">
                {lignes.map(l => (
                    <li key={l.cle} className="py-2 flex items-center justify-between gap-3 text-sm text-amber-900">
                        <span className="min-w-0 flex-1">{l.quoi}<span className="block text-xs text-amber-800">{l.quand}</span></span>
                        {canManage && <button type="button" onClick={() => onSaisir(l.initial())} className="shrink-0 px-3 py-1 rounded-lg bg-white border border-amber-300 text-xs font-bold text-amber-900 hover:bg-amber-100">Saisir</button>}
                    </li>
                ))}
            </ul>
        </div>
    );
}

// The magasinier's réceptions no bill line prices yet (at the reference price until then), by
// supplier and month: "Saisir la facture" opens a purchase bill with their products and quantities.
function AValoriser({ receptions, derniersTypes, typesLignes, canManage, onSaisir }) {
    const [ouvert, setOuvert] = useState(false);
    if (receptions.length === 0) return null;
    const parFournisseur = Object.values(receptions.reduce((acc, r) => {
        const mois = r.supplier_id === null ? '' : r.date.slice(0, 7);
        const cle = `${r.supplier_id ?? 'aucun'}-${mois}`;
        (acc[cle] ??= { cle, supplier_id: r.supplier_id, fournisseur: r.fournisseur, mois, receptions: [] }).receptions.push(r);
        return acc;
    }, {})).sort((a, b) => (a.supplier_id === null) - (b.supplier_id === null) || String(a.fournisseur).localeCompare(String(b.fournisseur)) || a.mois.localeCompare(b.mois));
    const nomMois = (m) => new Date(`${m}-01T00:00:00`).toLocaleDateString('fr-FR', { month: 'long', year: 'numeric' });
    const saisir = (g) => {
        const lignes = Object.values(g.receptions.reduce((acc, r) => {
            (acc[r.product_id] ??= { product_id: r.product_id, quantite: 0, prix_unitaire: '' }).quantite += r.quantite;
            return acc;
        }, {})).map(l => ({ ...l, quantite: Math.round(l.quantite * 100) / 100 }));
        const type = typesLignes.includes(derniersTypes[g.supplier_id]) ? derniersTypes[g.supplier_id] : 'achats';
        onSaisir({ supplier_id: String(g.supplier_id), type, lignes });
    };
    const unite = (r) => UNIT_TYPE_LABELS[r.unit_type] || r.unit_type || '';

    return (
        <div className="rounded-2xl border border-sky-200 bg-sky-50 p-4">
            <button type="button" onClick={() => setOuvert(o => !o)} className="w-full flex items-center justify-between gap-3 text-left">
                <span className="text-sm font-black text-sky-900">
                    Réceptions à valoriser : {receptions.length}
                    <span className="block text-xs font-normal text-sky-800">Reçues au magasin sans facture saisie : comptées au prix de référence en attendant la facture.</span>
                </span>
                <span className="text-xs font-bold text-sky-900 shrink-0">{ouvert ? 'Masquer' : 'Voir'}</span>
            </button>
            {ouvert && (
                <ul className="mt-2 divide-y divide-sky-200/70">
                    {parFournisseur.map(g => (
                        <li key={g.cle} className="py-2 flex items-start justify-between gap-3 text-sm text-sky-900">
                            <span className="min-w-0 flex-1">
                                <strong>{g.fournisseur ?? 'Sans fournisseur'}</strong>{g.mois && <span className="capitalize"> — {nomMois(g.mois)}</span>}
                                {g.supplier_id === null && <span className="block text-xs text-sky-800">Aucune facture ne peut les valoriser : la réception n'indique pas de fournisseur.</span>}
                                {g.receptions.map(r => (
                                    <span key={r.id} className="block text-xs text-sky-800">
                                        {dateFr(r.date)} · {r.produit} · {formatNumber(r.quantite)} {unite(r)}{r.numero_bl ? ` · BL ${r.numero_bl}` : ''}
                                    </span>
                                ))}
                            </span>
                            {canManage && g.supplier_id !== null && (
                                <button type="button" onClick={() => saisir(g)} className="shrink-0 px-3 py-1 rounded-lg bg-white border border-sky-300 text-xs font-bold text-sky-900 hover:bg-sky-100">Saisir la facture</button>
                            )}
                        </li>
                    ))}
                </ul>
            )}
        </div>
    );
}

const Statut = ({ l, statuts }) => (
    <span className={`inline-block text-[10px] font-black uppercase px-2 py-1 rounded whitespace-nowrap ${STATUT_CLASSES[l.statut]}`}>
        {statuts[l.statut]}{l.statut === 'payee' && l.date_paiement ? ` ${dateFr(l.date_paiement)}` : ''}
    </span>
);

// Month by month, as bars: what each month's bills came to.
function Mois({ mois }) {
    const max = Math.max(...mois.map(m => m.ttc), 0);
    return (
        <div className="grid grid-cols-12 gap-1 items-end h-36">
            {mois.map(m => (
                <div key={m.mois} className="flex flex-col items-center justify-end h-full" title={`${m.label} : ${dh(m.ttc)}`}>
                    {m.ttc > 0 && <div className="text-[9px] sm:text-[10px] font-bold text-gray-600 mb-0.5 whitespace-nowrap">{m.ttc >= 1000 ? `${formatNumber(m.ttc / 1000, 0)}k` : formatNumber(m.ttc, 0)}</div>}
                    <div className="w-full rounded-t bg-primary-500" style={{ height: max > 0 ? `${Math.max(m.ttc > 0 ? 3 : 0, (m.ttc / max) * 85)}%` : 0 }} />
                    <div className="text-[10px] font-semibold text-gray-500 mt-1"><span className="sm:hidden">{m.label[0]}</span><span className="hidden sm:inline">{m.label}</span></div>
                </div>
            ))}
        </div>
    );
}

/** What the bill covers, one article a line (FactureService::articles()); past six, the rest counted. */
function Articles({ l, className }) {
    const articles = l.articles || [];
    if (articles.length === 0) return null;
    if (articles.length === 1) return <div className={`${className} line-clamp-2`} title={articles[0]}>{articles[0]}</div>;
    const montres = articles.length > 6 ? articles.slice(0, 5) : articles;
    return (
        <ul className={`${className} mt-0.5 space-y-0.5`} title={articles.join('\n')}>
            {montres.map((a, i) => <li key={i} className="flex gap-1.5"><span className="text-gray-400">•</span><span className="min-w-0">{a}</span></li>)}
            {montres.length < articles.length && <li className="text-gray-400 pl-3">+ {articles.length - montres.length} autres</li>}
        </ul>
    );
}

export default function Factures({ auth, suivi, filtres, aSaisir, aValoriser = [], fournisseurs, derniersTypes, types, typesPointage, statuts, periodes, typesLignes = [], produits = [] }) {
    const canManage = peutSaisir(auth.user, 'achats');
    const [recherche, setRecherche] = useState(filtres.q || '');
    const [form, setForm] = useState(null); // { ligne } or { initial }
    const [supprimer, setSupprimer] = useState(null);
    const [busy, setBusy] = useState(false);
    // On a phone the type / supplier / status filters fold behind one button (they took half the screen).
    const [filtresOuverts, setFiltresOuverts] = useState(false);
    const nbFiltres = ['type', 'supplier_id', 'statut'].filter(k => filtres[k]).length;

    const actifs = Object.fromEntries(Object.entries({ annee: suivi.annee, ...filtres }).filter(([, v]) => v));
    const filtrer = (changes) => router.get(route('achats.factures.index'), Object.fromEntries(Object.entries({ ...actifs, ...changes }).filter(([, v]) => v)), { preserveScroll: true, preserveState: true });
    const { totaux, precedente } = suivi;

    const basculer = (l) => router.patch(route('achats.factures.statut', l.id), { statut: l.statut === 'payee' ? 'a_payer' : 'payee' }, { preserveScroll: true });
    const formProps = { fournisseurs, derniersTypes, types, typesPointage, statuts, periodes, typesLignes, produits };
    const confirmerSuppression = () => {
        setBusy(true);
        router.delete(route('achats.factures.destroy', supprimer.id), { preserveScroll: true, onFinish: () => { setBusy(false); setSupprimer(null); } });
    };

    return (
        <AuthenticatedLayout user={auth.user} header={
            <div className="flex flex-wrap justify-between items-center gap-3">
                <div>
                    <h2 className="font-bold text-2xl text-gray-900 tracking-tight leading-tight">Factures</h2>
                    <p className="text-sm text-gray-500 mt-1">Électricité, eau, téléphone, entretien… : chaque facture et son montant</p>
                </div>
                <div className="flex flex-wrap gap-2">
                    <a href={route('achats.factures.export', actifs)} className="px-4 py-2 rounded-xl border border-gray-300 bg-white text-sm font-bold text-gray-700 hover:bg-gray-50">Exporter en Excel</a>
                    {canManage && <button data-raccourci="n" type="button" onClick={() => setForm({})} className="px-4 py-2 rounded-xl bg-primary-600 hover:bg-primary-700 text-white text-sm font-bold shadow">+ Nouvelle facture</button>}
                </div>
            </div>
        }>
            <Head title="Factures" />

            <div className="py-6 sm:py-8">
                <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
                    <Onglets user={auth.user} actif="factures" />
                    <form data-sans-garde className="flex gap-2" onSubmit={(e) => { e.preventDefault(); filtrer({ q: recherche.trim() }); }}>
                        <input type="search" aria-label="Rechercher" className="flex-1 min-w-0 rounded-lg border-gray-300 text-sm" placeholder="N° de facture, désignation ou fournisseur…"
                            value={recherche} onChange={e => { setRecherche(e.target.value); if (e.target.value === '' && filtres.q) filtrer({ q: '' }); }} />
                        <button type="submit" className="px-4 py-2 rounded-lg bg-gray-800 text-white text-sm font-bold">Rechercher</button>
                    </form>
                    <div className="flex flex-wrap gap-2">
                        <select aria-label="Année" className="rounded-lg border-gray-300 text-sm" value={suivi.annee} onChange={e => filtrer({ annee: e.target.value })}>
                            {suivi.annees.map(a => <option key={a} value={a}>{a}</option>)}
                        </select>
                        <button type="button" onClick={() => setFiltresOuverts(o => !o)} aria-expanded={filtresOuverts}
                            className={`sm:hidden px-3 py-2 rounded-lg text-sm font-bold border ${nbFiltres > 0 ? 'bg-primary-50 border-primary-300 text-primary-800' : 'bg-white border-gray-300 text-gray-700'}`}>
                            Filtres{nbFiltres > 0 ? ` (${nbFiltres})` : ''} {filtresOuverts ? '▴' : '▾'}
                        </button>
                        <div className={`${filtresOuverts ? 'flex' : 'hidden'} w-full flex-col gap-2 sm:contents`}>
                        <select aria-label="Type" className="w-full sm:w-auto rounded-lg border-gray-300 text-sm" value={filtres.type || ''} onChange={e => filtrer({ type: e.target.value })}>
                            <option value="">Tous les types</option>
                            {Object.entries(types).map(([v, l]) => <option key={v} value={v}>{l}</option>)}
                        </select>
                        <SearchSelect
                            aria-label="Fournisseur"
                            className="w-full rounded-lg border-gray-300 text-sm"
                            value={filtres.supplier_id || ''}
                            onChange={(v) => filtrer({ supplier_id: v })}
                            placeholder="Tous les fournisseurs"
                            emptyLabel="Tous les fournisseurs"
                            wrapperClassName="w-full sm:w-56"
                            options={fournisseurs.map((f) => ({ value: f.id, label: f.name }))}
                        />
                        <select aria-label="Statut" className="w-full sm:w-auto rounded-lg border-gray-300 text-sm" value={filtres.statut || ''} onChange={e => filtrer({ statut: e.target.value })}>
                            <option value="">Payées et à payer</option>
                            <option value="impayees">Non payées</option>
                            {Object.entries(statuts).map(([v, l]) => <option key={v} value={v}>{l}</option>)}
                        </select>
                        <button type="button" onClick={() => filtrer({ statut: filtres.statut === 'impayees' ? '' : 'impayees' })}
                            className={`px-3 py-2 rounded-lg text-sm font-bold border ${filtres.statut === 'impayees' ? 'bg-amber-600 border-amber-600 text-white' : 'bg-white border-amber-300 text-amber-800 hover:bg-amber-50'}`}>
                            Non payées seulement
                        </button>
                        </div>
                    </div>

                    <div className="grid grid-cols-2 lg:grid-cols-4 gap-3 sm:gap-4">
                        <Carte label={`Total ${suivi.annee} (TTC)`} value={dh(totaux.ttc)} hint={`${totaux.nombre} facture(s)`} />
                        <button type="button" className="text-left" onClick={() => filtrer({ statut: 'impayees' })} title="Voir les factures non payées">
                            <Carte label="À payer" value={dh(totaux.a_payer)} hint={`${totaux.nombre_a_payer} facture(s) — voir`} tone={totaux.a_payer > 0 ? 'text-amber-700' : 'text-gray-900'} />
                        </button>
                        <Carte label={`${precedente.annee}, mêmes dates`} value={dh(precedente.ttc)}
                            hint={precedente.ecart !== null ? `${precedente.ecart > 0 ? '+' : ''}${formatNumber(precedente.ecart, 1)} % cette année` : `jusqu'au ${dateFr(precedente.jusqu_au)}`} />
                        <Carte label="Dont TVA" value={dh(totaux.tva)} hint={totaux.ht > 0 ? `HT ${dh(totaux.ht)}` : 'si saisie'} />
                    </div>

                    <ASaisir mensuelles={suivi.manquantes} mainOeuvre={aSaisir.main_oeuvre} controlees={aSaisir.controlees} periodes={periodes}
                        canManage={canManage} onSaisir={(initial) => setForm({ initial })} />
                    <AValoriser receptions={aValoriser} derniersTypes={derniersTypes} typesLignes={typesLignes} canManage={canManage} onSaisir={(initial) => setForm({ initial })} />

                    <div className="grid grid-cols-1 lg:grid-cols-3 gap-4">
                        <div className="lg:col-span-2 bg-white rounded-2xl border border-gray-100 shadow-sm p-5">
                            <h3 className="font-black text-gray-800 uppercase tracking-tight text-sm mb-4">Mois par mois ({suivi.annee})</h3>
                            <Mois mois={suivi.mois} />
                        </div>
                        <div className="bg-white rounded-2xl border border-gray-100 shadow-sm p-5">
                            <h3 className="font-black text-gray-800 uppercase tracking-tight text-sm mb-3">Par type</h3>
                            {suivi.par_type.length === 0 ? <p className="text-sm text-gray-500 italic">Aucune facture.</p> : (
                                <ul className="space-y-2">
                                    {suivi.par_type.map(t => (
                                        <li key={t.type}>
                                            <div className="flex justify-between text-sm"><span className="font-semibold text-gray-800">{t.label}</span><span className="font-bold text-gray-900">{dh(t.ttc)}</span></div>
                                            <div className="h-1.5 rounded bg-gray-100 mt-1"><div className="h-1.5 rounded bg-primary-500" style={{ width: `${totaux.ttc > 0 ? (t.ttc / totaux.ttc) * 100 : 0}%` }} /></div>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </div>
                    </div>

                    <div className="bg-white rounded-2xl border border-gray-100 shadow-sm overflow-hidden">
                        <div className="px-5 py-4 border-b border-gray-100 flex justify-between items-center">
                            <h3 className="font-black text-gray-800 uppercase tracking-tight text-sm">Factures {suivi.annee}</h3>
                            <span className="text-xs text-gray-500">{totaux.nombre} facture(s)</span>
                        </div>
                        {/* On a phone, each bill a card; the table from sm up. */}
                        <ul className="sm:hidden divide-y divide-gray-100">
                            {suivi.lignes.map(l => (
                                <li key={l.id} className="px-4 py-3 space-y-2">
                                    <div className="flex justify-between gap-3">
                                        <div className="min-w-0">
                                            <Link href={route('achats.fournisseurs.show', l.supplier_id)} className="font-bold text-gray-900 hover:underline">{l.fournisseur}</Link>
                                            <div className="text-xs text-gray-500">
                                                {l.type_label}{l.numero ? ` · n° ${l.numero}` : ''}
                                                {l.pointage && <span className={`ml-1 text-[10px] font-bold px-1.5 py-0.5 rounded ${POINTAGE[l.pointage][1]}`}>{POINTAGE[l.pointage][0]}</span>}
                                            </div>
                                            <Articles l={l} className="text-xs text-gray-700" />
                                            <div className="text-xs text-gray-500">{l.periode || (l.date_facture ? dateFr(l.date_facture) : '')}</div>
                                        </div>
                                        <div className="text-right shrink-0">
                                            <div className="font-black text-gray-900 whitespace-nowrap">{dh(l.montant_ttc)}</div>
                                            <Statut l={l} statuts={statuts} />
                                        </div>
                                    </div>
                                    {(canManage || l.document_name) && (
                                        <div className="flex flex-wrap gap-2">
                                            {canManage && (l.statut !== 'payee'
                                                ? <button type="button" onClick={() => basculer(l)} className="px-3 py-1.5 rounded-lg bg-green-600 text-white text-xs font-bold">✓ Marquer payée</button>
                                                : <button type="button" onClick={() => basculer(l)} className="px-3 py-1.5 rounded-lg border border-gray-300 text-xs font-semibold text-gray-600">Remettre à payer</button>)}
                                            {l.document_name && <FactureFichier facture={l} titre={`${l.fournisseur}${l.numero ? ` — n° ${l.numero}` : ''}`} sousTitre={`${l.type_label} · ${dh(l.montant_ttc)}`}
                                                className="px-3 py-1.5 rounded-lg border border-primary-200 bg-primary-50 text-xs font-bold text-primary-700" />}
                                            {canManage && <button type="button" onClick={() => setForm({ ligne: l })} className="px-3 py-1.5 rounded-lg border border-gray-300 text-xs font-bold text-gray-700">Modifier</button>}
                                            {canManage && <button type="button" onClick={() => setSupprimer(l)} className="px-3 py-1.5 rounded-lg border border-red-200 text-xs font-bold text-red-600">Supprimer</button>}
                                        </div>
                                    )}
                                </li>
                            ))}
                            {suivi.lignes.length === 0 && <li className="px-4 py-10 text-center text-gray-500 italic">Aucune facture pour {suivi.annee}.</li>}
                        </ul>
                        <div className="hidden sm:block overflow-x-auto liste-longue">
                            <table className="w-full text-sm">
                                <thead>
                                    <tr className="text-left text-gray-500 uppercase text-xs tracking-wider bg-gray-50">
                                        <th className="px-4 py-3">Date</th>
                                        <th className="px-4 py-3">Fournisseur</th>
                                        <th className="px-4 py-3">Type</th>
                                        <th className="px-4 py-3">N°</th>
                                        <th className="px-4 py-3">Période</th>
                                        <th className="px-4 py-3 text-right">TTC</th>
                                        <th className="px-4 py-3 text-center">Statut</th>
                                        <th className="px-4 py-3">Fichier</th>
                                        {canManage && <th className="px-4 py-3" />}
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-gray-100">
                                    {suivi.lignes.map(l => (
                                        <tr key={l.id} className="hover:bg-gray-50">
                                            <td className="px-4 py-3 whitespace-nowrap text-gray-600">{l.date_facture ? dateFr(l.date_facture) : '—'}</td>
                                            <td className="px-4 py-3 max-w-xs">
                                                <Link href={route('achats.fournisseurs.show', l.supplier_id)} className="font-semibold text-gray-800 hover:underline">{l.fournisseur}</Link>
                                                <Articles l={l} className="text-xs text-gray-500" />
                                            </td>
                                            <td className="px-4 py-3 text-gray-700">
                                                {l.type_label}
                                                {l.pointage && <div><span className={`text-[10px] font-bold px-1.5 py-0.5 rounded whitespace-nowrap ${POINTAGE[l.pointage][1]}`}>{POINTAGE[l.pointage][0]}</span></div>}
                                            </td>
                                            <td className="px-4 py-3 text-gray-600">{l.numero || '—'}</td>
                                            <td className="px-4 py-3 text-gray-600 whitespace-nowrap">{l.periode || '—'}</td>
                                            <td className="px-4 py-3 text-right font-bold text-gray-900 whitespace-nowrap">{dh(l.montant_ttc)}</td>
                                            <td className="px-4 py-3 text-center"><Statut l={l} statuts={statuts} /></td>
                                            <td className="px-4 py-3">
                                                <FactureFichier facture={l} titre={`${l.fournisseur}${l.numero ? ` — n° ${l.numero}` : ''}`} sousTitre={`${l.type_label} · ${dh(l.montant_ttc)}`} />
                                            </td>
                                            {canManage && (
                                                <td className="px-4 py-3 whitespace-nowrap text-right">
                                                    {l.statut !== 'payee'
                                                        ? <button type="button" className="px-2 py-1 rounded-lg bg-green-600 hover:bg-green-700 text-white text-xs font-bold mr-3" onClick={() => basculer(l)}>✓ Marquer payée</button>
                                                        : <button type="button" className="text-xs font-semibold text-gray-500 hover:text-gray-800 mr-3" onClick={() => basculer(l)}>Remettre à payer</button>}
                                                    <button type="button" className="text-xs font-bold text-gray-600 hover:text-gray-900 mr-3" onClick={() => setForm({ ligne: l })}>Modifier</button>
                                                    <button type="button" className="text-xs font-bold text-red-600 hover:text-red-800" onClick={() => setSupprimer(l)}>Supprimer</button>
                                                </td>
                                            )}
                                        </tr>
                                    ))}
                                    {suivi.lignes.length === 0 && (
                                        <tr><td colSpan={canManage ? 9 : 8} className="px-4 py-10 text-center text-gray-500 italic">Aucune facture pour {suivi.annee}.</td></tr>
                                    )}
                                </tbody>
                            </table>
                        </div>
                    </div>

                    {suivi.par_fournisseur.length > 0 && (
                        <div className="bg-white rounded-2xl border border-gray-100 shadow-sm overflow-hidden">
                            <div className="px-5 py-4 border-b border-gray-100"><h3 className="font-black text-gray-800 uppercase tracking-tight text-sm">Par fournisseur</h3></div>
                            <div className="overflow-x-auto">
                                <table className="table-cartes w-full text-sm">
                                    <thead>
                                        <tr className="text-left text-gray-500 uppercase text-xs tracking-wider bg-gray-50">
                                            <th className="px-4 py-3">Fournisseur</th>
                                            <th className="px-4 py-3 text-right">Factures</th>
                                            <th className="px-4 py-3 text-right">TTC</th>
                                            <th className="px-4 py-3 text-right">Dont à payer</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-gray-100">
                                        {suivi.par_fournisseur.map(f => (
                                            <tr key={f.supplier_id}>
                                                <td className="px-4 py-3 font-semibold text-gray-800"><Link href={route('achats.fournisseurs.show', f.supplier_id)} className="hover:underline">{f.fournisseur}</Link></td>
                                                <td className="px-4 py-3 text-right text-gray-600">{f.nombre}</td>
                                                <td className="px-4 py-3 text-right font-bold text-gray-900 whitespace-nowrap">{dh(f.ttc)}</td>
                                                <td className="px-4 py-3 text-right whitespace-nowrap text-amber-700 font-semibold">{f.a_payer > 0 ? dh(f.a_payer) : '—'}</td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    )}
                </div>
            </div>

            <FactureForm show={form !== null} onClose={() => setForm(null)} ligne={form?.ligne ?? null} initial={form?.initial ?? null} {...formProps} />

            <Modal show={supprimer !== null} onClose={() => setSupprimer(null)} maxWidth="md">
                <div className="p-6 space-y-4">
                    <h3 className="text-lg font-bold text-gray-900">Supprimer cette facture ?</h3>
                    {supprimer && <p className="text-sm text-gray-600">{supprimer.fournisseur} — {supprimer.type_label}{supprimer.numero ? ` n° ${supprimer.numero}` : ''}, {dh(supprimer.montant_ttc)}{supprimer.periode ? ` (${supprimer.periode})` : ''}. Son fichier est supprimé aussi.</p>}
                    <div className="flex justify-end gap-3">
                        <SecondaryButton type="button" onClick={() => setSupprimer(null)}>Annuler</SecondaryButton>
                        <DangerButton type="button" disabled={busy} onClick={confirmerSuppression}>Supprimer</DangerButton>
                    </div>
                </div>
            </Modal>
        </AuthenticatedLayout>
    );
}
