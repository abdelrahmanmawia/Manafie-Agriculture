import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, router } from '@inertiajs/react';
import ReportPeriodPicker from '@/Components/ReportPeriodPicker';
import { formatNumber } from '@/Helpers/formatNumber';
import { formatMAD as dh } from '@/utils/number';

// The group's farms side by side (VueGroupeService): the direction's page, and the super_admin's.
// A farm's line opens it (it becomes the active farm, its Accueil); the last line is the group.
function Ecart({ valeur }) {
    if (valeur === null || valeur === undefined) return <span className="text-gray-300">—</span>;
    const hausse = valeur > 0;
    return <span className={`text-xs font-bold ${hausse ? 'text-red-700' : 'text-emerald-700'}`}>{hausse ? '▲' : '▼'} {formatNumber(Math.abs(valeur), 1)} %</span>;
}

const vide = (v, f) => (v === null || v === undefined || v === 0 ? '—' : f(v));

export default function VueGroupe({ auth, fermes, total, period, precedente, domaines: d, groupes }) {
    const periodeParams = Object.fromEntries(Object.entries(period).filter(([k]) => k !== 'label'));
    const ouvrir = (ferme) => router.post(route('farms.activate', ferme.id));
    const groupesVus = Object.entries(groupes).filter(([g]) => g !== 'investissements');
    const date = (s) => s.split('-').reverse().join('/');

    const Ligne = ({ l, groupe = false }) => (
        <tr onClick={groupe ? undefined : () => ouvrir(l)} className={groupe ? 'bg-primary-50 font-black' : 'cursor-pointer hover:bg-gray-50'}>
            <td className="px-4 py-3 font-black text-gray-900 whitespace-nowrap">{l.name}{!groupe && <span className="ml-2 text-xs font-bold text-primary-700">Ouvrir →</span>}</td>
            {d.pointage && <>
                <td className="px-4 py-3 text-right whitespace-nowrap">{formatNumber(l.presents, 0)}</td>
                <td className={`px-4 py-3 text-right whitespace-nowrap ${l.a_preciser ? 'text-amber-700 font-bold' : ''}`}>{vide(l.a_preciser, (v) => formatNumber(v, 0))}</td>
                <td className={`px-4 py-3 text-right whitespace-nowrap ${l.a_cloturer ? 'text-amber-700 font-bold' : ''}`}>{vide(l.a_cloturer, (v) => formatNumber(v, 0))}</td>
            </>}
            {d.charges && <>
                <td className="px-4 py-3 text-right whitespace-nowrap">{vide(l.surface, (v) => `${formatNumber(v)} ha`)}</td>
                {groupesVus.map(([g]) => <td key={g} className="px-4 py-3 text-right whitespace-nowrap">{dh(l.groupes[g])}</td>)}
                <td className="px-4 py-3 text-right whitespace-nowrap font-black">{dh(l.total)}<div><Ecart valeur={l.ecart} /></div></td>
                <td className="px-4 py-3 text-right whitespace-nowrap">{l.par_ha !== null ? dh(l.par_ha) : '—'}</td>
                <td className="px-4 py-3 text-right whitespace-nowrap">{vide(l.kg, (v) => `${formatNumber(v, 0)} kg`)}</td>
                <td className="px-4 py-3 text-right whitespace-nowrap">{vide(l.revenu, dh)}</td>
                <td className="px-4 py-3 text-right whitespace-nowrap">{l.cout_kg !== null ? formatNumber(l.cout_kg) : '—'}</td>
                <td className={`px-4 py-3 text-right whitespace-nowrap ${l.marge !== null && l.marge < 0 ? 'text-red-700' : ''}`}>{l.marge !== null ? dh(l.marge) : '—'}</td>
            </>}
            {d.stock && <>
                <td className="px-4 py-3 text-right whitespace-nowrap">{dh(l.stock_valeur)}</td>
                <td className={`px-4 py-3 text-right whitespace-nowrap ${l.stock_faible ? 'text-amber-700 font-bold' : ''}`}>{vide(l.stock_faible, (v) => formatNumber(v, 0))}</td>
            </>}
            {d.achats && (
                <td className="px-4 py-3 text-right whitespace-nowrap">{l.impayees ? <>{dh(l.impayees_ttc)}<div className="text-xs text-gray-500">{l.impayees} factures</div></> : '—'}</td>
            )}
        </tr>
    );

    return (
        <AuthenticatedLayout user={auth.user} header={
            <div className="flex flex-wrap justify-between items-center gap-3">
                <div>
                    <h2 className="font-bold text-2xl text-gray-900 tracking-tight leading-tight">Vue groupe</h2>
                    <p className="text-sm text-gray-500 mt-1">Les fermes côte à côte — une ligne ouvre sa ferme</p>
                </div>
                <a href={route('groupe.export', periodeParams)} className="px-4 py-2 rounded-xl border border-gray-300 bg-white text-sm font-bold text-gray-700 hover:bg-gray-50">Exporter en Excel</a>
            </div>
        }>
            <Head title="Vue groupe" />

            <div className="py-6 sm:py-8">
                <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
                    <ReportPeriodPicker routeName="groupe.index" period={period} />
                    {d.charges && <p className="text-xs text-gray-500">Charges sans les investissements, comparées au {date(precedente.from)} – {date(precedente.to)} (▲ en hausse, ▼ en baisse).</p>}

                    <div className="bg-white rounded-2xl border border-gray-100 shadow-sm overflow-x-auto">
                        <table className="w-full text-sm table-cartes">
                            <thead>
                                <tr className="text-left text-gray-500 uppercase text-xs tracking-wider bg-gray-50">
                                    <th className="px-4 py-3">Ferme</th>
                                    {d.pointage && <>
                                        <th className="px-4 py-3 text-right">Présents</th>
                                        <th className="px-4 py-3 text-right">À préciser</th>
                                        <th className="px-4 py-3 text-right">À clôturer</th>
                                    </>}
                                    {d.charges && <>
                                        <th className="px-4 py-3 text-right">Surface</th>
                                        {groupesVus.map(([g, label]) => <th key={g} className="px-4 py-3 text-right">{label}</th>)}
                                        <th className="px-4 py-3 text-right">Charges</th>
                                        <th className="px-4 py-3 text-right">/ ha</th>
                                        <th className="px-4 py-3 text-right">Récolte</th>
                                        <th className="px-4 py-3 text-right">Ventes</th>
                                        <th className="px-4 py-3 text-right">/ kg</th>
                                        <th className="px-4 py-3 text-right">Marge</th>
                                    </>}
                                    {d.stock && <>
                                        <th className="px-4 py-3 text-right">Stock</th>
                                        <th className="px-4 py-3 text-right">Sous le minimum</th>
                                    </>}
                                    {d.achats && <th className="px-4 py-3 text-right">Non payé</th>}
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-gray-100">
                                {fermes.map(f => <Ligne key={f.id} l={f} />)}
                                {fermes.length > 1 && <Ligne l={total} groupe />}
                                {fermes.length === 0 && (
                                    <tr><td colSpan={20} className="px-4 py-10 text-center text-gray-500">Aucune ferme ne vous est ouverte.</td></tr>
                                )}
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
