import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, router } from '@inertiajs/react';
import Pagination from '@/Components/Pagination';
import ReportPeriodPicker from '@/Components/ReportPeriodPicker';
import { formatNumber, formatInt, formatMAD } from '@/utils/number';
import { UNIT_TYPE_LABELS } from '@/utils/stockLabels';

import { dateCourte as formatDate } from '@/utils/date';
import { voitPrix } from '@/utils/acces';
const TYPES = [['', 'Tous'], ['in', 'Entrées'], ['out', 'Sorties'], ['adjustment', 'Ajustements']];

export default function MovementHistory({ auth, movementHistory: paginator, stats = {}, movementType = null, period }) {
    const prix = voitPrix(auth.user);
    const movementHistory = paginator.data;
    const stat = (type, key) => stats[type]?.[key] ?? 0;
    const totalCount = Object.values(stats).reduce((sum, s) => sum + s.count, 0);
    const { label, ...periodParams } = period;
    const filterType = (type) => router.get(route('stock.reports.movement-history'), { ...periodParams, ...(type ? { movement_type: type } : {}) }, { preserveState: true, preserveScroll: true, replace: true });

    const getMovementTypeColor = (type) => {
        switch (type) {
            case 'in': return 'bg-green-100 text-green-800';
            case 'out': return 'bg-red-100 text-red-800';
            case 'transfer': return 'bg-primary-100 text-primary-800';
            case 'adjustment': return 'bg-yellow-100 text-yellow-800';
            default: return 'bg-gray-100 text-gray-800';
        }
    };

    const getMovementTypeLabel = (type) => {
        switch (type) {
            case 'in': return 'Entrée';
            case 'out': return 'Sortie';
            case 'transfer': return 'Transfert';
            case 'adjustment': return 'Ajustement';
            default: return type;
        }
    };

    return (
        <AuthenticatedLayout
            user={auth.user}
            header={
                <div className="flex flex-wrap justify-between items-center gap-4">
                    <div className="flex items-center gap-4">
                        <Link
                            href={route('stock.reports.index')}
                            className="text-gray-500 hover:text-gray-700 transition-colors"
                        >
                            <svg className="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M10 19l-7-7m0 0l7-7m-7 7h18" />
                            </svg>
                        </Link>
                        <div>
                            <h2 className="font-black text-2xl text-gray-800 uppercase tracking-tighter leading-tight">Historique des Mouvements de Stock</h2>
                            <p className="text-sm text-gray-500 mt-1">Entrées, sorties et ajustements de la période</p>
                        </div>
                    </div>
                </div>
            }
        >
            <Head title="Historique des Mouvements" />

            <div className="py-8">
                <div className="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
                    <ReportPeriodPicker routeName="stock.reports.movement-history" period={period} extra={movementType ? { movement_type: movementType } : {}} />
                    {/* Stats Cards */}
                    <div className={`grid grid-cols-2 gap-2 sm:gap-4 ${prix ? 'md:grid-cols-4' : 'md:grid-cols-3'}`}>
                        <div className="bg-white shadow-sm rounded-xl sm:rounded-2xl border border-gray-100 p-3.5 sm:p-6">
                            <div className="flex items-center justify-between">
                                <div>
                                    <p className="text-xs sm:text-sm text-gray-500">Total Mouvements</p>
                                    <p className="text-lg sm:text-2xl font-bold text-gray-900 mt-1">{formatInt(totalCount)}</p>
                                    <p className="text-xs text-gray-500 mt-1">dont {formatInt(stat('adjustment', 'count'))} ajustement(s)</p>
                                </div>
                                <div className="hidden sm:flex h-12 w-12 bg-primary-100 rounded-xl items-center justify-center">
                                    <svg className="h-6 w-6 text-primary-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M9 17v-2m3 2v-4m3 4v-6m2 10H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2h-2a2 2 0 01-2-2z" />
                                    </svg>
                                </div>
                            </div>
                        </div>
                        <div className="bg-white shadow-sm rounded-xl sm:rounded-2xl border border-gray-100 p-3.5 sm:p-6">
                            <div className="flex items-center justify-between">
                                <div>
                                    <p className="text-xs sm:text-sm text-gray-500">Entrées</p>
                                    <p className="text-lg sm:text-2xl font-bold text-green-600 mt-1">{formatInt(stat('in', 'count'))}</p>
                                    {prix && <p className="text-xs text-gray-500 mt-1">{formatMAD(stat('in', 'valeur'))}</p>}
                                </div>
                                <div className="hidden sm:flex h-12 w-12 bg-green-100 rounded-xl items-center justify-center">
                                    <svg className="h-6 w-6 text-green-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M5 10l7-7m0 0l7 7m-7-7v18" />
                                    </svg>
                                </div>
                            </div>
                        </div>
                        <div className="bg-white shadow-sm rounded-xl sm:rounded-2xl border border-gray-100 p-3.5 sm:p-6">
                            <div className="flex items-center justify-between">
                                <div>
                                    <p className="text-xs sm:text-sm text-gray-500">Sorties</p>
                                    <p className="text-lg sm:text-2xl font-bold text-red-600 mt-1">{formatInt(stat('out', 'count'))}</p>
                                    {prix && <p className="text-xs text-gray-500 mt-1">{formatMAD(stat('out', 'valeur'))}</p>}
                                </div>
                                <div className="hidden sm:flex h-12 w-12 bg-red-100 rounded-xl items-center justify-center">
                                    <svg className="h-6 w-6 text-red-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M19 14l-7 7m0 0l-7-7m7 7V3" />
                                    </svg>
                                </div>
                            </div>
                        </div>
                        {prix && <div className="bg-white shadow-sm rounded-xl sm:rounded-2xl border border-gray-100 p-3.5 sm:p-6">
                            <div className="flex items-center justify-between">
                                <div>
                                    <p className="text-xs sm:text-sm text-gray-500">Entrées − Sorties</p>
                                    <p className="text-lg sm:text-2xl font-bold text-gray-900 mt-1">{formatMAD(stat('in', 'valeur') - stat('out', 'valeur'))}</p>
                                </div>
                                <div className="hidden sm:flex h-12 w-12 bg-purple-100 rounded-xl items-center justify-center">
                                    <svg className="h-6 w-6 text-purple-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                                    </svg>
                                </div>
                            </div>
                        </div>}
                    </div>

                    {/* Movement History Table */}
                    <div className="bg-white shadow-sm sm:rounded-2xl border border-gray-100 overflow-hidden">
                        <div className="p-6 border-b border-gray-100 flex flex-wrap items-center justify-between gap-3">
                            <h3 className="text-lg font-black text-gray-800 uppercase tracking-tighter">Historique Détaillé des Mouvements de Stock</h3>
                            <div className="inline-flex rounded-lg border border-gray-200 p-0.5 bg-gray-50">
                                {TYPES.map(([type, typeLabel]) => (
                                    <button
                                        key={type}
                                        type="button"
                                        onClick={() => filterType(type)}
                                        className={`px-3 py-1.5 text-xs font-semibold rounded-md ${(movementType || '') === type ? 'bg-white shadow-sm text-primary-700' : 'text-gray-500 hover:text-gray-800'}`}
                                    >
                                        {typeLabel}
                                    </button>
                                ))}
                            </div>
                        </div>
                        <div className="p-6">
                            {movementHistory.length === 0 ? (
                                <div className="text-center py-12 bg-gray-50 rounded-xl border-2 border-dashed border-gray-200">
                                    <svg className="mx-auto h-12 w-12 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M9 17v-2m3 2v-4m3 4v-6m2 10H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2h-2a2 2 0 01-2-2z" />
                                    </svg>
                                    <p className="mt-4 text-gray-500">Aucun mouvement de stock enregistré pour la période sélectionnée.</p>
                                </div>
                            ) : (
                                <div className="overflow-x-auto">
                                    <table className="table-cartes min-w-full divide-y divide-gray-200">
                                        <thead className="bg-gray-50">
                                            <tr>
                                                <th scope="col" className="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">
                                                    Date
                                                </th>
                                                <th scope="col" className="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">
                                                    Produit
                                                </th>
                                                <th scope="col" className="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">
                                                    Type
                                                </th>
                                                <th scope="col" className="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">
                                                    Quantité
                                                </th>
                                                {prix && <th scope="col" className="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">
                                                    Coût Total
                                                </th>}
                                                <th scope="col" className="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">
                                                    Effectué par
                                                </th>
                                                <th scope="col" className="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">
                                                    Pris par
                                                </th>
                                                <th scope="col" className="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">
                                                    Destination
                                                </th>
                                                <th scope="col" className="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">
                                                    Notes
                                                </th>
                                            </tr>
                                        </thead>
                                        <tbody className="bg-white divide-y divide-gray-200">
                                            {movementHistory.map((movement) => {
                                                const destination = [movement.reference?.bloc?.name, movement.reference?.sector?.name, movement.reference?.parcelle?.name].filter(Boolean).join(' / ') || movement.reference?.vehicle?.name;
                                                // On a phone an empty line is left out of the card.
                                                const vide = (valeur) => (valeur ? '' : 'max-sm:!hidden');
                                                return (
                                                <tr key={movement.id} className="hover:bg-gray-50 transition-colors">
                                                    <td className="px-6 py-4 whitespace-nowrap text-sm text-gray-600">
                                                        {/* On a phone the card's title: date · product, its type beside it. */}
                                                        <div className="flex items-baseline justify-between gap-3">
                                                            <span>{formatDate(movement.date)}<span className="sm:hidden"> · {movement.product?.name}</span></span>
                                                            <span className={`sm:hidden shrink-0 px-2 inline-flex text-xs leading-5 font-semibold rounded-full ${getMovementTypeColor(movement.movement_type)}`}>
                                                                {getMovementTypeLabel(movement.movement_type)}
                                                            </span>
                                                        </div>
                                                    </td>
                                                    <td className="px-6 py-4 whitespace-nowrap text-sm font-medium text-gray-900 max-sm:!hidden">
                                                        {movement.product?.name}
                                                    </td>
                                                    <td className="px-6 py-4 whitespace-nowrap text-sm max-sm:!hidden">
                                                        <span className={`px-2 py-1 inline-flex text-xs leading-5 font-semibold rounded-full ${getMovementTypeColor(movement.movement_type)}`}>
                                                            {getMovementTypeLabel(movement.movement_type)}
                                                        </span>
                                                    </td>
                                                    <td className="px-6 py-4 whitespace-nowrap text-sm text-gray-600">
                                                        {formatNumber(movement.quantity)} {UNIT_TYPE_LABELS[movement.product?.unit_type] || movement.product?.unit_type}
                                                    </td>
                                                    {prix && <td className={`px-6 py-4 whitespace-nowrap text-sm text-gray-600 ${vide(movement.total_cost)}`}>
                                                        {movement.total_cost ? formatMAD(movement.total_cost) : 'N/A'}
                                                    </td>}
                                                    <td className={`px-6 py-4 whitespace-nowrap text-sm text-gray-600 ${vide(movement.performed_by?.name)}`}>
                                                        {movement.performed_by?.name || 'N/A'}
                                                    </td>
                                                    <td className={`px-6 py-4 whitespace-nowrap text-sm text-gray-600 ${vide(movement.reference?.employee?.full_name)}`}>
                                                        {movement.reference?.employee?.full_name || 'N/A'}
                                                    </td>
                                                    <td className={`px-6 py-4 whitespace-nowrap text-sm text-gray-600 ${vide(destination)}`}>
                                                        {destination || 'N/A'}
                                                    </td>
                                                    <td className={`px-6 py-4 whitespace-nowrap text-sm text-gray-600 ${vide(movement.notes)}`}>
                                                        {movement.notes || 'N/A'}
                                                    </td>
                                                </tr>
                                                );
                                            })}
                                        </tbody>
                                    </table>
                                </div>
                            )}
                        </div>
                        <Pagination paginator={paginator} />
                    </div>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
