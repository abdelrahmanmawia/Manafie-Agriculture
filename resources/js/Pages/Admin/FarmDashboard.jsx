import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link } from '@inertiajs/react';
import { t } from '@/Helpers/i18n';
import { LineChart, Line, XAxis, YAxis, CartesianGrid, Tooltip, ResponsiveContainer } from 'recharts';
import StatCard from '@/Components/StatCard';
import DashboardHeader from '@/Components/DashboardHeader';
import QuickActions from '@/Components/QuickActions';
import AttentionList from '@/Components/AttentionList';
import { formatInt, formatNumber, formatMAD } from '@/utils/number';
import { peutConsulter, voitPrix } from '@/utils/acces';

// The chart's axis: "1ère déc." rather than the period's full label, and "260 k" rather than 260000.
const MOIS_COURTS = ['janv.', 'févr.', 'mars', 'avr.', 'mai', 'juin', 'juil.', 'août', 'sept.', 'oct.', 'nov.', 'déc.'];
function periodeCourte(debut) {
    const [, m, j] = String(debut).slice(0, 10).split('-').map(Number);
    return `${j < 16 ? '1ère' : '2ème'} ${MOIS_COURTS[m - 1] ?? ''}`;
}
const milliers = (v) => (Math.abs(v) >= 1000 ? `${Math.round(v / 1000)} k` : String(v));

export default function FarmDashboard({
    auth,
    farm,
    stats,
    isSuperAdmin = false,
    peutChangerFerme = false,
    payrollTrend = [],
    harvestSummary = { total_kg: 0, total_revenue: 0 },
    stockStats = { products: 0, lowStock: 0, epuises: 0, enStock: 0, vehicles: 0, alerts: 0, valeur: 0, sortiesMois: 0, pleinsAVerifier: 0 },
    pointageDuJour = { presents: 0, a_preciser_jour: 0, jours_periode: 0, net_periode: 0, a_preciser_periode: 0 },
    technique = { dar: [], en_retard: 0 },
    achats = null,
    cartes = null,
    miseEnRoute = null,
    error = null,
}) {
    // A farm_manager with no farm_id assigned yet has nothing to render a dashboard for —
    // show the error message instead of crashing on farm.name/farm.id below.
    // Mirrors AuthenticatedLayout's own gating — a data_entry account without a domain flag
    // would otherwise see live Pointage/Stock numbers and dead-end links that just 403.
    const canAccessPointage = peutConsulter(auth.user, 'pointage');
    const canAccessStock = peutConsulter(auth.user, 'stock');
    // Treatment orders: the technicien's, read by the magasinier too.
    const canSeeTraitements = canAccessStock || peutConsulter(auth.user, 'technique');

    if (!farm) {
        return (
            <AuthenticatedLayout
                user={auth.user}
                header={<DashboardHeader title="Tableau de bord" />}
            >
                <Head title="Tableau de Bord Ferme" />
                <div className="py-12">
                    <div className="max-w-3xl mx-auto sm:px-6 lg:px-8">
                        <div className="bg-white rounded-2xl shadow-sm border border-amber-200 p-10 text-center">
                            <svg className="w-12 h-12 text-amber-500 mx-auto mb-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
                            </svg>
                            <p className="text-gray-700 font-bold">{error || 'Aucune ferme ne vous est assignée.'}</p>
                            <p className="text-sm text-gray-500 mt-2">Contactez un administrateur pour qu'une ferme vous soit assignée.</p>
                        </div>
                    </div>
                </div>
            </AuthenticatedLayout>
        );
    }

    return (
        <AuthenticatedLayout
            user={auth.user}
            header={
                <DashboardHeader
                    title={`Tableau de bord — ${farm.name}`}
                    actions={
                        <>
                            {(isSuperAdmin || peutChangerFerme) && (
                                <Link
                                    method="post"
                                    as="button"
                                    href={route('farms.deactivate')}
                                    className="text-xs bg-gray-200 hover:bg-gray-300 px-3 py-1 rounded font-bold transition-colors"
                                >
                                    Changer de Ferme
                                </Link>
                            )}
                            {canAccessPointage && (
                                <Link
                                    href={route('farms.settings', farm.id)}
                                    className="text-xs bg-primary-600 text-white hover:bg-primary-700 px-3 py-1 rounded font-bold transition-colors"
                                >
                                    {t('settings')} {t('fermes')}
                                </Link>
                            )}
                        </>
                    }
                />
            }
        >
            <Head title="Tableau de Bord Ferme" />

            <div className="py-12">
                <div className="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-10">

                    {miseEnRoute && ['super_admin', 'farm_manager'].includes(auth.user.role) && (
                        <div className="flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-amber-200 bg-amber-50 px-5 py-4">
                            <Link href={route('farms.mise-en-route')} className="min-w-0 flex-1 hover:underline">
                                <div className="font-black text-amber-900">Mise en route de la ferme : {miseEnRoute.faites} étape{miseEnRoute.faites > 1 ? 's' : ''} sur {miseEnRoute.total}</div>
                                <div className="text-sm text-amber-800">Ce qu'il manque encore pour la faire tourner, étape par étape.</div>
                            </Link>
                            <div className="flex items-center gap-4">
                                {/* Hidden for the farm; the page stays in Paramètres. */}
                                <Link href={route('farms.mise-en-route.masquer', farm.id)} method="post" as="button" preserveScroll
                                    className="text-sm font-semibold text-amber-800 hover:text-amber-950">Ne plus afficher</Link>
                                <Link href={route('farms.mise-en-route')} className="text-sm font-bold text-amber-900">Continuer →</Link>
                            </div>
                        </div>
                    )}

                    {/* VUE D'ENSEMBLE — where things stand today, for whoever follows the farm without
                        running it: the detail is one click away on each zone's own pages. */}
                    <div className="grid grid-cols-2 lg:grid-cols-3 xl:grid-cols-5 gap-4">
                        {canAccessPointage && (
                            <StatCard
                                label="Présents aujourd'hui"
                                value={formatInt(pointageDuJour.presents)}
                                tone="green"
                                href={route('pointage.today')}
                                trend={pointageDuJour.a_preciser_jour > 0
                                    ? { direction: 'down', label: `${pointageDuJour.a_preciser_jour} sans opération` }
                                    : { direction: 'calm', label: `${formatInt(stats.employees_count)} salariés` }}
                                icon={<path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm6 3a2 2 0 11-4 0 2 2 0 014 0zM7 10a2 2 0 11-4 0 2 2 0 014 0z" />}
                            />
                        )}
                        {canAccessPointage && (
                            <StatCard
                                label="Paie de la période"
                                value={formatMAD(pointageDuJour.net_periode, 0)}
                                tone="blue"
                                href={route('pointage.quinzaines')}
                                trend={stats.open_quinzaines > 0
                                    ? { direction: 'calm', label: `${formatInt(pointageDuJour.jours_periode)} jours pointés` }
                                    : { direction: 'flat', label: 'Aucune période ouverte' }}
                                icon={<path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z" />}
                            />
                        )}
                        {canAccessPointage && pointageDuJour.cout_periode && (
                            // What the open periods cost the farm, not what the workers get: the
                            // interim invoice (TTC), the direct divisions' net (+ 4%), transport.
                            <StatCard
                                label="Coût ferme de la période"
                                value={formatMAD(pointageDuJour.cout_periode.total, 0)}
                                tone="orange"
                                href={route('pointage.quinzaines')}
                                trend={stats.open_quinzaines > 0
                                    ? { direction: 'flat', label: `TTC ${formatMAD(pointageDuJour.cout_periode.ttc, 0)} · transport ${formatMAD(pointageDuJour.cout_periode.transport, 0)}${pointageDuJour.cout_periode.externes > 0 ? ` · externes ${formatMAD(pointageDuJour.cout_periode.externes, 0)}` : ''}` }
                                    : { direction: 'flat', label: 'Aucune période ouverte' }}
                                icon={<path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M9 7h6m0 10v-3m-3 3h.01M9 17h.01M9 14h.01M12 14h.01M15 11h.01M12 11h.01M9 11h.01M7 21h10a2 2 0 002-2V5a2 2 0 00-2-2H7a2 2 0 00-2 2v14a2 2 0 002 2z" />}
                            />
                        )}
                        {canAccessStock && (
                            // The magasin at a glance: how many products it follows, how many are under
                            // their minimum or empty (its value stays on the Stock dashboard).
                            <StatCard
                                label="Produits"
                                value={formatInt(stockStats.products)}
                                tone="green"
                                href={route('stock.inventory.index')}
                                trend={stockStats.lowStock > 0
                                    ? { direction: 'down', label: `${formatInt(stockStats.lowStock)} sous le minimum · ${formatInt(stockStats.epuises)} épuisé(s)` }
                                    : { direction: 'calm', label: `${formatInt(stockStats.enStock)} en stock · ${formatInt(stockStats.epuises)} épuisé(s)` }}
                                icon={<path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4" />}
                            />
                        )}
                        {canAccessStock && voitPrix(auth.user) && (
                            <StatCard
                                label="Sorties du mois"
                                value={formatMAD(stockStats.sortiesMois, 0)}
                                tone="orange"
                                href={route('stock.reports.consumption-by-operation')}
                                trend={{ direction: 'flat', label: 'Consommations et pleins' }}
                                icon={<path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M19 14l-7 7m0 0l-7-7m7 7V3" />}
                            />
                        )}
                    </div>

                    {/* À SURVEILLER — only what needs someone's attention, each opening its list. */}
                    <AttentionList
                        points={[
                            canAccessPointage && stats.overdue_quinzaines > 0 && { href: route('pointage.quinzaines'), text: `${stats.overdue_quinzaines} période(s) terminée(s) à clôturer` },
                            canAccessPointage && pointageDuJour.a_preciser_periode > 0 && { href: route('pointage.today'), text: `${formatInt(pointageDuJour.a_preciser_periode)} jour(s) « à préciser » dans les périodes ouvertes` },
                            canAccessStock && stockStats.lowStock > 0 && { href: route('stock.inventory.index', { low_stock: 1 }), text: `${stockStats.lowStock} produit(s) en stock faible` },
                            canAccessStock && stockStats.pleinsAVerifier > 0 && { href: route('stock.fuel-transactions.index', { anomalies: 1 }), text: `${stockStats.pleinsAVerifier} plein(s) de carburant à vérifier ce mois` },
                            // A treated zone can't be harvested yet: whoever records harvests needs it too.
                            ...technique.dar.map((d) => ({
                                href: canSeeTraitements ? route('technique.traitements.index', { statut: 'execute' }) : route('harvests.index'),
                                text: `${d.zone} : récolte interdite jusqu'au ${d.jusquau.split('-').reverse().join('/')} (${d.numero})`,
                            })),
                            canSeeTraitements && technique.en_retard > 0 && { href: route('technique.traitements.index', { statut: 'prevu' }), text: `${technique.en_retard} ordre(s) de traitement prévu(s) en retard` },
                            cartes?.a_refaire > 0 && { href: route('employees.index', { carte: 'a_refaire' }), text: `${cartes.a_refaire} carte(s) nationale(s) à refaire` },
                            cartes?.absente > 0 && { href: route('employees.index', { carte: 'absente' }), text: `${cartes.absente} ouvrier(s) actif(s) sans carte nationale` },
                            achats?.a_saisir > 0 && { href: route('achats.factures.index'), text: `${achats.a_saisir} facture(s) manquante(s) cette année` },
                            achats?.impayees > 0 && { href: route('achats.factures.index', { statut: 'impayees' }), text: `${achats.impayees} facture(s) non payée(s) : ${formatInt(achats.impayees_ttc)} DH` },
                        ].filter(Boolean)}
                    />

                    {/* OPÉRATIONS DU JOUR — what the farm's workers are on today, with how many. */}
                    {canAccessPointage && (
                        <div className="bg-white rounded-2xl border border-gray-100 shadow-sm overflow-hidden">
                            <div className="px-6 py-4 flex items-center justify-between gap-4 border-b border-gray-100">
                                <h3 className="text-sm font-semibold text-gray-600 uppercase tracking-widest">Opérations d'aujourd'hui</h3>
                                <Link href={route('pointage.today')} className="text-xs font-bold text-primary-600 hover:text-primary-800 uppercase tracking-widest">
                                    Pointage du jour →
                                </Link>
                            </div>
                            {pointageDuJour.presents === 0 ? (
                                <p className="px-6 py-8 text-center text-sm text-gray-500">Aucun ouvrier pointé aujourd'hui pour le moment.</p>
                            ) : (
                                <div className="overflow-x-auto">
                                    <table className="min-w-full text-sm">
                                        <thead>
                                            <tr className="text-left text-xs font-semibold text-gray-500 uppercase tracking-wider bg-gray-50">
                                                <th className="px-6 py-2.5">Opération</th>
                                                <th className="px-6 py-2.5">Blocs</th>
                                                <th className="px-6 py-2.5 text-right">Effectif</th>
                                            </tr>
                                        </thead>
                                        <tbody className="divide-y divide-gray-100">
                                            {(pointageDuJour.operations_jour || []).map((op) => (
                                                <tr key={op.operation}>
                                                    <td className="px-6 py-2.5 font-medium text-gray-900">
                                                        {op.operation}
                                                        {op.abreviation && <span className="ml-2 text-xs text-gray-400">{op.abreviation}</span>}
                                                    </td>
                                                    <td className="px-6 py-2.5 text-gray-600">{op.blocs.join(' · ')}</td>
                                                    <td className="px-6 py-2.5 text-right font-semibold text-gray-900 tabular-nums">{formatInt(op.effectif)}</td>
                                                </tr>
                                            ))}
                                            {pointageDuJour.a_preciser_jour > 0 && (
                                                <tr className="bg-amber-50">
                                                    <td className="px-6 py-2.5 font-medium text-amber-800" colSpan={2}>Présents, opération à préciser</td>
                                                    <td className="px-6 py-2.5 text-right font-semibold text-amber-800 tabular-nums">{formatInt(pointageDuJour.a_preciser_jour)}</td>
                                                </tr>
                                            )}
                                        </tbody>
                                        <tfoot>
                                            <tr className="border-t border-gray-200 bg-gray-50">
                                                <td className="px-6 py-2.5 font-bold text-gray-900" colSpan={2}>Total présents</td>
                                                <td className="px-6 py-2.5 text-right font-bold text-gray-900 tabular-nums">{formatInt(pointageDuJour.presents)}</td>
                                            </tr>
                                        </tfoot>
                                    </table>
                                </div>
                            )}
                        </div>
                    )}

                    {/* POINTAGE & PAIE — farm-wide financial pulse (all divisions combined); this is
                        unique to the Hub, it has no per-zone equivalent. */}
                    {canAccessPointage && (
                    <div className="space-y-6">
                        <div className="flex justify-between items-center gap-3 px-4 sm:px-0">
                            <h3 className="text-lg sm:text-2xl font-black text-gray-900 uppercase tracking-tight">Pointage &amp; Paie</h3>
                            <Link
                                href={route('analytics.index')}
                                className="text-xs sm:text-sm font-bold text-primary-600 hover:text-primary-800 uppercase tracking-wide sm:tracking-widest text-right"
                            >
                                <span className="sm:hidden">Analyses →</span><span className="hidden sm:inline">Voir l'Analyse Complète →</span>
                            </Link>
                        </div>

                        <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
                            <div className="lg:col-span-2 bg-white rounded-2xl shadow-sm border border-gray-100 p-6">
                                <h4 className="text-sm font-bold text-gray-500 uppercase tracking-widest mb-4">Coût de la Main d'Œuvre par Quinzaine</h4>
                                {payrollTrend.length === 0 ? (
                                    <p className="text-sm text-gray-400 py-12 text-center">Aucune quinzaine enregistrée pour cette ferme.</p>
                                ) : (
                                    <div className="h-64 sm:h-80 w-full">
                                        <ResponsiveContainer width="100%" height="100%">
                                            <LineChart data={payrollTrend.map(p => ({ ...p, court: periodeCourte(p.start_date) }))} margin={{ left: 4, right: 28 }}>
                                                <CartesianGrid strokeDasharray="3 3" vertical={false} stroke="#f3f4f6" />
                                                <XAxis dataKey="court" tick={{ fontSize: 11, fontWeight: 600 }} interval="preserveStartEnd" minTickGap={8} />
                                                <YAxis tick={{ fontSize: 11 }} width={48} tickFormatter={milliers} />
                                                <Tooltip formatter={(value) => [formatMAD(value), 'Net']} labelFormatter={(court, items) => items?.[0]?.payload?.label || court} />
                                                <Line type="monotone" dataKey="total_net" stroke="#10b981" strokeWidth={4} dot={{ r: 6 }} />
                                            </LineChart>
                                        </ResponsiveContainer>
                                    </div>
                                )}
                            </div>
                            <div className="grid grid-cols-1 gap-6">
                                <StatCard
                                    label="Récolte (kg)"
                                    value={formatNumber(harvestSummary.total_kg, 0)}
                                    tone="green"
                                    icon={<path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M9 20l-5.447-2.724A1 1 0 013 16.382V5.618a1 1 0 011.447-.894L9 7m0 13l6-3m-6 3V7m6 10l4.553 2.276A1 1 0 0021 18.382V7.618a1 1 0 00-.553-.894L15 4m0 13V4m0 0L9 7" />}
                                />
                                <StatCard
                                    label="Revenu de Récolte"
                                    value={formatMAD(harvestSummary.total_revenue)}
                                    tone="blue"
                                    icon={<path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />}
                                />
                            </div>
                        </div>
                    </div>
                    )}

                    {/* ACCÈS RAPIDE — a launchpad into each zone's own dashboard, instead of
                        repeating that zone's content here. */}
                    <QuickActions
                        items={[
                            canAccessPointage && {
                                href: route('pointage.today'),
                                label: "Pointage du jour",
                                color: 'green',
                                icon: 'M9 20l-5.447-2.724A1 1 0 013 16.382V5.618a1 1 0 011.447-.894L9 7m0 13l6-3m-6 3V7m6 10l4.553 2.276A1 1 0 0021 18.382V7.618a1 1 0 00-.553-.894L15 4m0 13V4m0 0L9 7',
                            },
                            canAccessStock && {
                                href: route('stock.dashboard'),
                                label: 'Gestion de Stock',
                                color: 'teal',
                                icon: 'M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4m0-10l8-4m-8 4L4 7m8 4v10',
                            },
                            canAccessPointage && {
                                href: route('employees.index'),
                                label: 'Employés',
                                color: 'green',
                                icon: 'M12 4.354a4 4 0 110 5.292M15 21H3v-1a6 6 0 0112 0v1zm0 0h6v-1a6 6 0 00-9-5.197M13 7a4 4 0 11-8 0 4 4 0 018 0z',
                            },
                            canAccessPointage && {
                                href: route('analytics.index'),
                                label: 'Analyses & Statistiques',
                                color: 'orange',
                                icon: 'M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z',
                            },
                        ].filter(Boolean)}
                    />
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
