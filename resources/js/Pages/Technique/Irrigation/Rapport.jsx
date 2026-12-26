import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, router } from '@inertiajs/react';
import { formatNumber } from '@/Helpers/formatNumber';

import { dateFr } from '@/utils/date';
const n = (v, dec = 2) => (v === null || v === undefined ? '—' : formatNumber(v, dec));

function Tuile({ label, value, hint }) {
    return (
        <div className="bg-white rounded-2xl border border-gray-100 shadow-sm p-4">
            <div className="text-[11px] font-bold uppercase tracking-wide text-gray-500">{label}</div>
            <div className="text-xl sm:text-2xl font-black text-gray-900 mt-1">{value}</div>
            {hint && <div className="text-xs font-semibold text-gray-500 mt-1">{hint}</div>}
        </div>
    );
}

const COLONNES = [['jours', 'Jours', 0], ['heures', 'Heures', 2], ['m3', 'm³', 2], ['m3_ha', 'm³ / ha', 1], ['mm', 'mm', 1]];

function Ligne({ label, sous, l, gras = false }) {
    return (
        <tr className={gras ? 'bg-sky-50 font-bold' : ''}>
            <td className={`sticky left-0 z-10 sm:static px-2 sm:px-4 py-2 text-gray-900 whitespace-nowrap ${gras ? 'bg-sky-50' : 'bg-white'}`}>{label}{sous && <span className="text-xs text-gray-500"> · {sous}</span>}</td>
            <td className="px-2 sm:px-4 py-2 text-right tabular-nums text-gray-600">{n(l.surface_ha)}</td>
            {COLONNES.map(([k, , dec]) => <td key={k} className="px-2 sm:px-4 py-2 text-right tabular-nums">{n(l[k], dec)}</td>)}
        </tr>
    );
}

export default function Rapport({ auth, rapport, filters, blocs }) {
    const go = (changes) => router.get(route('technique.irrigation.rapport'), { ...filters, ...changes }, { preserveScroll: true, replace: true });
    const { total, meteo } = rapport;

    return (
        <AuthenticatedLayout
            user={auth.user}
            header={
                <div className="flex flex-wrap justify-between items-center gap-3">
                    <h2 className="font-bold text-2xl text-gray-900 tracking-tight leading-tight">Rapport irrigation</h2>
                    <div className="flex flex-wrap gap-2">
                        <Link href={route('technique.irrigation.index')} className="px-2 sm:px-4 py-2 rounded-xl border border-gray-200 bg-white text-sm font-bold text-gray-700 hover:bg-gray-50">Feuilles du jour</Link>
                        <a href={route('technique.irrigation.export', Object.fromEntries(Object.entries(filters).filter(([, v]) => v)))} className="bg-primary-600 hover:bg-primary-700 text-white px-5 py-2 rounded-xl font-black text-sm uppercase tracking-widest shadow-md">Exporter en Excel</a>
                    </div>
                </div>
            }
        >
            <Head title="Rapport irrigation" />

            <div className="py-6 sm:py-8">
                <div className="max-w-6xl mx-auto px-3 sm:px-6 lg:px-8 space-y-5">
                    <div className="bg-white rounded-2xl border border-gray-100 shadow-sm p-4 flex flex-wrap items-end gap-3 barre-filtres">
                        <div>
                            <label htmlFor="r_from" className="block text-xs font-bold text-gray-500 uppercase mb-1">Du</label>
                            <input id="r_from" type="date" className="rounded-lg border-gray-300 text-sm" value={filters.from} onChange={(e) => e.target.value && go({ from: e.target.value })} />
                        </div>
                        <div>
                            <label htmlFor="r_to" className="block text-xs font-bold text-gray-500 uppercase mb-1">Au</label>
                            <input id="r_to" type="date" className="rounded-lg border-gray-300 text-sm" value={filters.to} onChange={(e) => e.target.value && go({ to: e.target.value })} />
                        </div>
                        <div>
                            <label htmlFor="r_bloc" className="block text-xs font-bold text-gray-500 uppercase mb-1">Bloc</label>
                            <select id="r_bloc" className="rounded-lg border-gray-300 text-sm" value={filters.bloc_id || ''} onChange={(e) => go({ bloc_id: e.target.value || undefined })}>
                                <option value="">Tous</option>
                                {blocs.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
                            </select>
                        </div>
                        <span className="text-xs text-gray-500 pb-2">{rapport.feuilles} feuille(s) du {dateFr(filters.from)} au {dateFr(filters.to)}</span>
                    </div>

                    <div className="grid grid-cols-2 lg:grid-cols-5 gap-3">
                        <Tuile label="Eau apportée" value={`${n(total.m3, 0)} m³`} hint={`${n(total.heures)} h d'arrosage`} />
                        <Tuile label="Par hectare" value={total.m3_ha !== null ? `${n(total.m3_ha, 0)} m³` : '—'} hint={total.mm !== null ? `soit ${n(total.mm, 1)} mm` : 'Surface inconnue'} />
                        <Tuile label="Pluie" value={`${n(meteo.pluie_mm, 1)} mm`} hint={`${meteo.jours_pluie} jour(s) de pluie`} />
                        <Tuile label="T min moyenne" value={meteo.t_min !== null ? `${n(meteo.t_min, 1)} °C` : '—'} hint={`${meteo.releves} jour(s) relevé(s)`} />
                        <Tuile label="T max moyenne" value={meteo.t_max !== null ? `${n(meteo.t_max, 1)} °C` : '—'} />
                    </div>

                    {rapport.non_reparti_m3 > 0 && (
                        <div className="rounded-xl bg-amber-50 border border-amber-200 px-4 py-3 text-sm text-amber-900">
                            Le compteur a compté {n(rapport.compteur_m3)} m³ sur la période, dont <b>{n(rapport.non_reparti_m3)} m³</b> sur aucun secteur : des feuilles sans secteurs à compléter.
                        </div>
                    )}

                    <div className="bg-white rounded-2xl border border-gray-100 shadow-sm overflow-hidden">
                        <h3 className="px-4 py-3 text-sm font-black text-gray-700 uppercase tracking-wide border-b border-gray-100">Par secteur</h3>
                        <div className="overflow-x-auto">
                            <table className="min-w-full text-xs sm:text-sm">
                                <thead>
                                    <tr className="text-left text-xs font-semibold text-gray-500 uppercase bg-gray-50">
                                        <th className="sticky left-0 z-10 sm:static bg-gray-50 px-2 sm:px-4 py-2">Secteur</th>
                                        <th className="px-2 sm:px-4 py-2 text-right"><span className="sm:hidden">ha</span><span className="hidden sm:inline">Surface (ha)</span></th>
                                        {COLONNES.map(([k, label]) => <th key={k} className="px-2 sm:px-4 py-2 text-right whitespace-nowrap">{label}</th>)}
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-gray-100">
                                    {rapport.blocs.map((b) => (
                                        [
                                            ...rapport.secteurs.filter((s) => s.bloc_id === b.bloc_id).map((s) => <Ligne key={s.sector_id} label={`${s.bloc} — ${s.secteur}`} l={s} />),
                                            <Ligne key={`b${b.bloc_id}`} label={`Total ${b.bloc}`} l={b} gras />,
                                        ]
                                    ))}
                                    {rapport.blocs.length > 1 && <Ligne label="Total" l={total} gras />}
                                </tbody>
                            </table>
                        </div>
                        <p className="px-2 sm:px-4 py-2 text-xs text-gray-500 border-t border-gray-100">mm = m³ par hectare ÷ 10 (1 mm d'eau = 10 m³ sur un hectare).</p>
                    </div>

                    <div className="bg-white rounded-2xl border border-gray-100 shadow-sm overflow-hidden">
                        <h3 className="px-4 py-3 text-sm font-black text-gray-700 uppercase tracking-wide border-b border-gray-100">Par mois, avec la météo</h3>
                        {rapport.mois.length === 0 ? (
                            <p className="p-6 text-center text-sm text-gray-500">Aucune feuille sur la période.</p>
                        ) : (
                            <div className="overflow-x-auto">
                                <table className="min-w-full text-xs sm:text-sm">
                                    <thead>
                                        <tr className="text-left text-xs font-semibold text-gray-500 uppercase bg-gray-50">
                                            <th className="sticky left-0 z-10 sm:static bg-gray-50 px-2 sm:px-4 py-2">Mois</th>
                                            <th className="px-2 sm:px-4 py-2 text-right">Feuilles</th>
                                            <th className="px-2 sm:px-4 py-2 text-right">Heures</th>
                                            <th className="px-2 sm:px-4 py-2 text-right">m³</th>
                                            <th className="px-2 sm:px-4 py-2 text-right">Pluie (mm)</th>
                                            <th className="px-2 sm:px-4 py-2 text-right">Jours de pluie</th>
                                            <th className="px-2 sm:px-4 py-2 text-right">T min</th>
                                            <th className="px-2 sm:px-4 py-2 text-right">T max</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-gray-100">
                                        {rapport.mois.map((m) => (
                                            <tr key={m.mois}>
                                                <td className="sticky left-0 z-10 sm:static bg-white px-2 sm:px-4 py-2 font-semibold text-gray-900 whitespace-nowrap">{m.label}</td>
                                                <td className="px-2 sm:px-4 py-2 text-right tabular-nums">{m.feuilles}</td>
                                                <td className="px-2 sm:px-4 py-2 text-right tabular-nums">{n(m.heures)}</td>
                                                <td className="px-2 sm:px-4 py-2 text-right tabular-nums">{n(m.m3)}</td>
                                                <td className="px-2 sm:px-4 py-2 text-right tabular-nums">{n(m.pluie_mm, 1)}</td>
                                                <td className="px-2 sm:px-4 py-2 text-right tabular-nums">{m.jours_pluie}</td>
                                                <td className="px-2 sm:px-4 py-2 text-right tabular-nums">{n(m.t_min, 1)}</td>
                                                <td className="px-2 sm:px-4 py-2 text-right tabular-nums">{n(m.t_max, 1)}</td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        )}
                    </div>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
