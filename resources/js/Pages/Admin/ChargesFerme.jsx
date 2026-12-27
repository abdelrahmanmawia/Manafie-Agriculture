import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import ReportPeriodPicker from '@/Components/ReportPeriodPicker';
import { formatNumber } from '@/Helpers/formatNumber';
import { peutConsulter } from '@/utils/acces';

import { formatMAD as dh } from '@/utils/number';
const COULEURS = { main_oeuvre: 'bg-blue-500', intrants: 'bg-emerald-500', factures: 'bg-amber-500', investissements: 'bg-violet-500' };
const TEINTES = { main_oeuvre: 'border-blue-200 bg-blue-50 text-blue-900', intrants: 'border-emerald-200 bg-emerald-50 text-emerald-900', factures: 'border-amber-200 bg-amber-50 text-amber-900', investissements: 'border-violet-200 bg-violet-50 text-violet-900' };
const MAIN_OEUVRE = ['mo_directe', 'interim', 'salaires_fixes', 'transport'];
const SORTIES = ['engrais', 'phyto', 'autres_intrants'];

// Where a charge's figure comes from, to check it there (only for an account that can open it).
function source(cle, { bloc, from, to, annee }) {
    if (MAIN_OEUVRE.includes(cle)) return { domaine: 'pointage', href: route('analytics.index', bloc ? { bloc_id: bloc } : {}) };
    if (cle === 'mo_externe') return { domaine: 'pointage', href: route('achats.main-oeuvre.index', { annee }) };
    if (SORTIES.includes(cle)) return { domaine: 'stock', href: route('stock.manual-entries.index', { from, to, ...(bloc ? { bloc_id: bloc } : {}) }) };
    if (cle === 'carburant') return { domaine: 'stock', href: route('stock.fuel-transactions.index', { from, to }) };
    if (cle === 'achats' || cle === 'investissement') return { domaine: 'achats', href: route('achats.factures.index', { type: cle, annee }) };
    const type = cle === 'autre' ? 'autre' : cle;
    return { domaine: 'achats', href: route('achats.factures.index', { type, annee }) };
}

function Carte({ label, value, hint, tone = 'text-gray-900' }) {
    return (
        <div className="bg-white rounded-2xl border border-gray-100 shadow-sm p-4">
            <div className="text-[11px] font-bold uppercase tracking-wide text-gray-500">{label}</div>
            <div className={`text-xl sm:text-2xl font-black mt-1 ${tone}`}>{value}</div>
            {hint && <div className="text-xs font-semibold text-gray-500 mt-1">{hint}</div>}
        </div>
    );
}

// A bar split by group of charges.
function Barre({ groupes, total, hauteur = 'h-3' }) {
    return (
        <div className={`flex w-full ${hauteur} rounded overflow-hidden bg-gray-100`}>
            {Object.entries(groupes).map(([g, v]) => (v > 0 && total > 0 ? <div key={g} className={COULEURS[g]} style={{ width: `${(v / total) * 100}%` }} title={`${dh(v)}`} /> : null))}
        </div>
    );
}

export default function ChargesFerme({ auth, donnees, period, blocs, groupes, cles }) {
    const d = donnees;
    const o = d.options;
    const [ouvert, setOuvert] = useState(null);
    const peut = (domaine) => peutConsulter(auth.user, domaine);
    const annee = d.periode.to.slice(0, 4);

    const options = { bloc_id: o.bloc_id || '', exclure: o.exclure.join(','), communs: o.communs ? 1 : 0, cle: o.cle };
    const periodeParams = Object.fromEntries(Object.entries(period).filter(([k]) => k !== 'label'));
    const visiter = (changes) => router.get(route('analytics.charges'),
        Object.fromEntries(Object.entries({ ...periodeParams, ...options, ...changes }).filter(([, v]) => v !== '' && v !== null && v !== undefined)),
        { preserveState: true, preserveScroll: true, replace: true });
    const exclure = (liste) => visiter({ exclure: liste.join(',') });
    const basculer = (cle) => exclure(o.exclure.includes(cle) ? o.exclure.filter(c => c !== cle) : [...o.exclure, cle]);
    const preset = (garder) => exclure(d.composants.map(c => c.cle).filter(c => garder && !garder.includes(d.composants.find(x => x.cle === c).groupe)));
    const exportHref = route('analytics.charges.export', Object.fromEntries(Object.entries({ ...periodeParams, ...options }).filter(([, v]) => v !== '')));
    const blocChoisi = blocs.find(b => b.id === o.bloc_id);
    const contexte = { bloc: o.bloc_id, from: d.periode.from, to: d.periode.to, annee };

    return (
        <AuthenticatedLayout user={auth.user} header={
            <div className="flex flex-wrap justify-between items-center gap-3">
                <div>
                    <h2 className="font-bold text-2xl text-gray-900 tracking-tight leading-tight">Charges de la ferme</h2>
                    <p className="text-sm text-gray-500 mt-1">Tout ce que la ferme a dépensé, et ce que chaque Bloc a coûté</p>
                </div>
                <a href={exportHref} className="px-4 py-2 rounded-xl border border-gray-300 bg-white text-sm font-bold text-gray-700 hover:bg-gray-50">Exporter en Excel</a>
            </div>
        }>
            <Head title="Charges de la ferme" />

            <div className="py-6 sm:py-8">
                <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
                    <ReportPeriodPicker routeName="analytics.charges" period={period} extra={options} />

                    {/* What's counted, where, and how the common charges are spread. */}
                    <div className="bg-white rounded-2xl border border-gray-100 shadow-sm p-4 space-y-4">
                        <div className="flex flex-wrap items-center gap-2">
                            <select aria-label="Bloc" className="rounded-lg border-gray-300 text-sm font-semibold" value={o.bloc_id || ''} onChange={e => visiter({ bloc_id: e.target.value })}>
                                <option value="">Toute la ferme</option>
                                {blocs.map(b => <option key={b.id} value={b.id}>{b.name} — {formatNumber(b.surface)} ha</option>)}
                            </select>
                            <label className="inline-flex items-center gap-2 text-sm font-semibold text-gray-700 cursor-pointer">
                                <input type="checkbox" className="rounded border-gray-300 text-primary-600" checked={o.communs} onChange={e => visiter({ communs: e.target.checked ? 1 : 0 })} />
                                Répartir les charges communes
                            </label>
                            {o.communs && (
                                <select aria-label="Clé de répartition" className="rounded-lg border-gray-300 text-sm" value={o.cle} onChange={e => visiter({ cle: e.target.value })}>
                                    {Object.entries(cles).map(([v, l]) => <option key={v} value={v}>selon {l}</option>)}
                                </select>
                            )}
                        </div>
                        <div className="flex flex-wrap items-center gap-2 text-xs">
                            <span className="font-bold text-gray-500 uppercase tracking-wide">Afficher :</span>
                            {/* Everything the farm runs on: investments stay out unless added. */}
                            <button type="button" onClick={() => exclure(['investissement'])} className="px-2.5 py-1 rounded-full border border-gray-300 font-bold text-gray-700 hover:bg-gray-50">Tout</button>
                            {Object.entries(groupes).map(([g, l]) => (
                                <button key={g} type="button" onClick={() => preset([g])} className="px-2.5 py-1 rounded-full border border-gray-300 font-bold text-gray-700 hover:bg-gray-50">{l} seule</button>
                            ))}
                        </div>
                        <div className="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-4 gap-3">
                            {Object.entries(groupes).map(([g, l]) => (
                                <div key={g}>
                                    <div className="text-[11px] font-black uppercase tracking-wide text-gray-500 mb-1.5 flex items-center gap-1.5"><span className={`h-2 w-2 rounded-full ${COULEURS[g]}`} />{l}</div>
                                    <div className="flex flex-wrap gap-1.5">
                                        {d.composants.filter(c => c.groupe === g).map(c => (
                                            <button key={c.cle} type="button" onClick={() => basculer(c.cle)} title={c.exclu ? 'Ajouter au calcul' : 'Retirer du calcul'}
                                                className={`px-2.5 py-1 rounded-lg border text-xs font-semibold ${c.exclu ? 'border-gray-200 bg-white text-gray-400 line-through' : TEINTES[g]}`}>
                                                {c.exclu ? '+ ' : '✓ '}{c.label}
                                            </button>
                                        ))}
                                    </div>
                                </div>
                            ))}
                        </div>
                    </div>

                    {d.fiabilite?.length > 0 && (
                        <div className="rounded-2xl border border-gray-200 bg-white p-4">
                            <div className="text-sm font-black text-gray-800 mb-2">À savoir sur ces chiffres</div>
                            <ul className="space-y-1.5">
                                {d.fiabilite.map((p, i) => (
                                    <li key={i} className={`text-sm flex flex-wrap items-center gap-x-2 ${p.niveau === 'alerte' ? 'text-amber-800 font-semibold' : 'text-gray-600'}`}>
                                        <span className={`h-2 w-2 rounded-full shrink-0 ${p.niveau === 'alerte' ? 'bg-amber-500' : 'bg-gray-400'}`} />
                                        <span className="flex-1 min-w-0">{p.texte}</span>
                                        {peut(p.lien.domaine) && <Link href={route(p.lien.route, p.lien.params)} className="text-xs font-bold text-primary-700 hover:underline">Voir →</Link>}
                                    </li>
                                ))}
                            </ul>
                        </div>
                    )}

                    <div className="grid grid-cols-2 lg:grid-cols-4 gap-3 sm:gap-4">
                        <Carte label={blocChoisi ? `Total ${blocChoisi.name}` : 'Total de la ferme'} value={dh(d.total)}
                            hint={d.precedente ? `${d.precedente.ecart !== null ? `${d.precedente.ecart > 0 ? '+' : ''}${formatNumber(d.precedente.ecart, 1)} % ` : ''}vs ${dh(d.precedente.total)} la période précédente` : null} />
                        <Carte label="Par hectare" value={d.par_ha !== null ? dh(d.par_ha) : '—'} hint={`${formatNumber(d.surface)} ha`} />
                        <Carte label="Par arbre" value={d.par_arbre !== null ? dh(d.par_arbre) : '—'} hint={d.arbres ? `${formatNumber(d.arbres, 0)} arbres` : 'arbres non saisis'} />
                        <Carte label="Par kg récolté" value={d.recolte.cout_kg !== null ? dh(d.recolte.cout_kg) : '—'}
                            hint={d.recolte.kg > 0 ? `${formatNumber(d.recolte.kg, 0)} kg · marge ${dh(d.recolte.marge)}` : 'aucune récolte sur la période'}
                            tone={d.recolte.marge !== null && d.recolte.marge < 0 ? 'text-red-700' : 'text-gray-900'} />
                    </div>

                    {d.anomalies?.length > 0 && (
                        <div className="rounded-2xl border border-red-200 bg-red-50 p-4 space-y-1">
                            <div className="text-sm font-black text-red-900">Blocs plus chers que la moyenne de la ferme (par ha)</div>
                            {d.anomalies.map(a => (
                                <button key={a.bloc_id} type="button" onClick={() => visiter({ bloc_id: a.bloc_id })} className="block text-left text-sm text-red-900 hover:underline">
                                    <strong>{a.bloc}</strong> : +{formatNumber(a.ecart, 1)} % — surtout {a.cause}
                                </button>
                            ))}
                        </div>
                    )}

                    {/* Each charge: how much, its share, what it is; opened, its biggest items and where it comes from. */}
                    {Object.entries(groupes).map(([g, l]) => {
                        const siennes = d.composants.filter(c => c.groupe === g && !c.exclu && c.montant !== 0);
                        if (siennes.length === 0) return null;
                        const somme = siennes.reduce((s, c) => s + c.montant, 0);
                        return (
                            <div key={g} className="space-y-2">
                                <h3 className="text-sm font-black text-gray-800 uppercase tracking-tight flex items-center gap-2">
                                    <span className={`h-2.5 w-2.5 rounded-full ${COULEURS[g]}`} />{l}
                                    <span className="font-semibold normal-case text-gray-500">{dh(somme)} · {d.total > 0 ? formatNumber(somme / d.total * 100, 1) : 0} %</span>
                                </h3>
                                <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
                                    {siennes.map(c => {
                                        const src = source(c.cle, contexte);
                                        const estOuvert = ouvert === c.cle;
                                        return (
                                            <div key={c.cle} className="bg-white rounded-2xl border border-gray-100 shadow-sm p-4">
                                                <button type="button" onClick={() => setOuvert(estOuvert ? null : c.cle)} className="w-full text-left">
                                                    <div className="flex justify-between items-start gap-2">
                                                        <span className="font-bold text-gray-800">{c.label}</span>
                                                        <span className="text-xs font-bold text-gray-500">{formatNumber(c.part, 1)} %</span>
                                                    </div>
                                                    <div className="text-xl font-black text-gray-900 mt-1">{dh(c.montant)}</div>
                                                    {c.commun > 0 && <div className="text-[11px] font-semibold text-gray-500">dont {dh(c.commun)} de charges communes</div>}
                                                    <div className="h-1.5 rounded bg-gray-100 mt-2"><div className={`h-1.5 rounded ${COULEURS[g]}`} style={{ width: `${Math.min(100, c.part)}%` }} /></div>
                                                    <p className="text-xs text-gray-500 mt-2">{c.description}</p>
                                                    <div className="text-xs font-bold text-primary-700 mt-2">{estOuvert ? 'Masquer le détail ▲' : `Détail (${c.lignes}) ▼`}</div>
                                                </button>
                                                {estOuvert && (
                                                    <div className="mt-3 border-t border-gray-100 pt-2">
                                                        <ul className="space-y-1">
                                                            {c.details.map(x => (
                                                                <li key={x.detail} className="flex justify-between gap-3 text-sm">
                                                                    <span className="text-gray-700 truncate">{x.detail} <span className="text-gray-400">({x.nombre})</span></span>
                                                                    <span className="font-semibold text-gray-900 whitespace-nowrap">{dh(x.montant)}</span>
                                                                </li>
                                                            ))}
                                                        </ul>
                                                        {peut(src.domaine) && (
                                                            <Link href={src.href} className="inline-block mt-2 text-xs font-bold text-primary-700 hover:underline">Voir la source →</Link>
                                                        )}
                                                    </div>
                                                )}
                                            </div>
                                        );
                                    })}
                                </div>
                            </div>
                        );
                    })}

                    {d.blocs && (
                        <div className="bg-white rounded-2xl border border-gray-100 shadow-sm overflow-hidden">
                            <div className="px-5 py-4 border-b border-gray-100 flex flex-wrap justify-between items-center gap-2">
                                <h3 className="font-black text-gray-800 uppercase tracking-tight text-sm">Par Bloc</h3>
                                <span className="text-xs text-gray-500">{o.communs ? `Charges communes réparties selon ${cles[o.cle]}` : 'Charges communes non réparties'} · un Bloc ouvre son détail</span>
                            </div>
                            <ul className="sm:hidden divide-y divide-gray-100">
                                {d.blocs.map(b => (
                                    <li key={b.id}>
                                        <button type="button" onClick={() => visiter({ bloc_id: b.id })} className="w-full text-left px-4 py-3 space-y-1.5">
                                            <div className="flex justify-between"><span className="font-black text-gray-900">{b.name}</span><span className="font-black text-gray-900">{dh(b.total)}</span></div>
                                            <Barre groupes={b.groupes} total={b.total} />
                                            <div className="text-xs text-gray-500">{b.par_ha !== null ? `${dh(b.par_ha)} / ha` : ''}{b.par_arbre !== null ? ` · ${formatNumber(b.par_arbre)} DH / arbre` : ''}{b.cout_kg !== null ? ` · ${formatNumber(b.cout_kg)} DH / kg` : ''}</div>
                                        </button>
                                    </li>
                                ))}
                            </ul>
                            <div className="hidden sm:block overflow-x-auto">
                                <table className="w-full text-sm">
                                    <thead>
                                        <tr className="text-left text-gray-500 uppercase text-xs tracking-wider bg-gray-50">
                                            <th className="px-4 py-3">Bloc</th>
                                            {Object.values(groupes).map(l => <th key={l} className="px-4 py-3 text-right">{l}</th>)}
                                            <th className="px-4 py-3 text-right">dont communs</th>
                                            <th className="px-4 py-3 text-right">Total</th>
                                            <th className="px-4 py-3 text-right">/ ha</th>
                                            <th className="px-4 py-3 text-right">/ arbre</th>
                                            <th className="px-4 py-3 text-right">/ kg</th>
                                            <th className="px-4 py-3 text-right">Marge</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-gray-100">
                                        {d.blocs.map(b => (
                                            <tr key={b.id} onClick={() => visiter({ bloc_id: b.id })} className={`cursor-pointer hover:bg-gray-50 ${d.anomalies?.some(a => a.bloc_id === b.id) ? 'bg-red-50/50' : ''}`}>
                                                <td className="px-4 py-3">
                                                    <div className="font-black text-gray-900">{b.name}</div>
                                                    <div className="text-xs text-gray-500">{formatNumber(b.surface)} ha{b.arbres ? ` · ${formatNumber(b.arbres, 0)} arbres` : ''}</div>
                                                    <div className="w-28 mt-1"><Barre groupes={b.groupes} total={b.total} hauteur="h-1.5" /></div>
                                                </td>
                                                {Object.keys(groupes).map(g => <td key={g} className="px-4 py-3 text-right whitespace-nowrap">{dh(b.groupes[g])}</td>)}
                                                <td className="px-4 py-3 text-right whitespace-nowrap text-gray-500">{dh(b.communs)}</td>
                                                <td className="px-4 py-3 text-right whitespace-nowrap font-black text-gray-900">{dh(b.total)}</td>
                                                <td className="px-4 py-3 text-right whitespace-nowrap">{b.par_ha !== null ? formatNumber(b.par_ha) : '—'}</td>
                                                <td className="px-4 py-3 text-right whitespace-nowrap">{b.par_arbre !== null ? formatNumber(b.par_arbre) : '—'}</td>
                                                <td className="px-4 py-3 text-right whitespace-nowrap">{b.cout_kg !== null ? formatNumber(b.cout_kg) : '—'}</td>
                                                <td className={`px-4 py-3 text-right whitespace-nowrap ${b.marge !== null && b.marge < 0 ? 'text-red-700 font-bold' : ''}`}>{b.marge !== null ? formatNumber(b.marge) : '—'}</td>
                                            </tr>
                                        ))}
                                        {d.non_reparti > 0 && (
                                            <tr className="bg-gray-50">
                                                <td className="px-4 py-3 font-semibold text-gray-700" colSpan={Object.keys(groupes).length + 1}>Charges communes non réparties</td>
                                                <td className="px-4 py-3 text-right whitespace-nowrap font-black">{dh(d.non_reparti)}</td>
                                                <td colSpan={5} />
                                            </tr>
                                        )}
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    )}

                    {d.cultures?.length > 0 && (
                        <div className="bg-white rounded-2xl border border-gray-100 shadow-sm overflow-hidden">
                            <div className="px-5 py-4 border-b border-gray-100 flex flex-wrap justify-between items-center gap-2">
                                <h3 className="font-black text-gray-800 uppercase tracking-tight text-sm">Par culture{blocChoisi ? ` — ${blocChoisi.name}` : ''}</h3>
                                <span className="text-xs text-gray-500">Une opération d'une culture lui revient ; le reste se partage selon la surface plantée</span>
                            </div>
                            <table className="w-full text-sm table-cartes">
                                <thead>
                                    <tr className="text-left text-gray-500 uppercase text-xs tracking-wider bg-gray-50">
                                        <th className="px-4 py-3">Culture</th>
                                        <th className="px-4 py-3 text-right">Total</th>
                                        <th className="px-4 py-3 text-right">/ ha</th>
                                        <th className="px-4 py-3 text-right">/ plant</th>
                                        <th className="px-4 py-3 text-right">Récolte</th>
                                        <th className="px-4 py-3 text-right">/ kg</th>
                                        <th className="px-4 py-3 text-right">Ventes</th>
                                        <th className="px-4 py-3 text-right">Marge</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-gray-100">
                                    {d.cultures.map(c => (
                                        <tr key={c.id ?? 'sans'} className={c.id === null ? 'bg-gray-50' : ''}>
                                            <td className="px-4 py-3">
                                                <div className={`font-black ${c.id === null ? 'text-gray-500' : 'text-gray-900'}`}>{c.name}</div>
                                                <div className="text-xs text-gray-500">
                                                    {c.surface > 0 ? `${formatNumber(c.surface)} ha` : ''}{c.plants > 0 ? `${c.surface > 0 ? ' · ' : ''}${formatNumber(c.plants, 0)} ${c.comptage === 'pieds' ? 'pieds' : 'arbres'}` : ''}
                                                    {c.id === null ? 'Blocs où rien n\'est planté' : (c.surface > 0 || c.plants > 0 ? '' : 'Non saisie dans les plantations : ses opérations seulement')}
                                                </div>
                                                {c.total > 0 && <div className="w-28 mt-1"><Barre groupes={c.groupes} total={c.total} hauteur="h-1.5" /></div>}
                                            </td>
                                            <td className="px-4 py-3 text-right whitespace-nowrap font-black text-gray-900" title={c.principal ? `Surtout : ${c.principal}` : undefined}>{dh(c.total)}</td>
                                            <td className="px-4 py-3 text-right whitespace-nowrap">{c.par_ha !== null ? formatNumber(c.par_ha) : '—'}</td>
                                            <td className="px-4 py-3 text-right whitespace-nowrap">{c.par_plant !== null ? formatNumber(c.par_plant) : '—'}</td>
                                            <td className="px-4 py-3 text-right whitespace-nowrap">
                                                {c.kg > 0 ? `${formatNumber(c.kg, 0)} kg` : '—'}
                                                {c.kg_non_vendu > 0 && <div className="text-[10px] text-amber-700">dont {formatNumber(c.kg_non_vendu, 0)} kg non vendus</div>}
                                            </td>
                                            <td className="px-4 py-3 text-right whitespace-nowrap">{c.cout_kg !== null ? formatNumber(c.cout_kg) : '—'}</td>
                                            <td className="px-4 py-3 text-right whitespace-nowrap">{c.revenu > 0 ? dh(c.revenu) : '—'}</td>
                                            <td className={`px-4 py-3 text-right whitespace-nowrap ${c.marge !== null && c.marge < 0 ? 'text-red-700 font-bold' : ''}`}>{c.marge !== null ? formatNumber(c.marge) : '—'}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}

                    {blocChoisi && (
                        <button type="button" onClick={() => visiter({ bloc_id: '' })} className="text-sm font-bold text-primary-700 hover:underline">← Toute la ferme</button>
                    )}

                    {d.mois.length > 1 && (
                        <div className="bg-white rounded-2xl border border-gray-100 shadow-sm p-5">
                            <h3 className="font-black text-gray-800 uppercase tracking-tight text-sm mb-4">Mois par mois</h3>
                            <div className="space-y-2">
                                {d.mois.map(m => {
                                    const max = Math.max(...d.mois.map(x => x.total), 1);
                                    return (
                                        <div key={m.mois} className="grid grid-cols-[5.5rem_1fr_7rem] items-center gap-3 text-sm">
                                            <span className="font-semibold text-gray-600">{m.label}</span>
                                            <div style={{ width: `${(m.total / max) * 100}%` }}><Barre groupes={m.groupes} total={m.total} hauteur="h-4" /></div>
                                            <span className="text-right font-bold text-gray-900 whitespace-nowrap">{dh(m.total)}</span>
                                        </div>
                                    );
                                })}
                            </div>
                            <div className="flex flex-wrap gap-4 mt-3 text-xs text-gray-500">
                                {Object.entries(groupes).map(([g, l]) => <span key={g} className="inline-flex items-center gap-1.5"><span className={`h-2 w-2 rounded-full ${COULEURS[g]}`} />{l}</span>)}
                            </div>
                        </div>
                    )}
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
