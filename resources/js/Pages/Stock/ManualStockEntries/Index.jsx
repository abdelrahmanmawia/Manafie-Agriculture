import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { useConfirm } from '@/Components/ConfirmDialog';
import { Head, Link, useForm, router } from '@inertiajs/react';
import { useState } from 'react';
import Modal from '@/Components/Modal';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import DangerButton from '@/Components/DangerButton';
import TextInput from '@/Components/TextInput';
import InputLabel from '@/Components/InputLabel';
import InputError from '@/Components/InputError';
import Pagination from '@/Components/Pagination';
import { formatNumber } from '@/utils/number';
import useListFilters from '@/utils/useListFilters';
import { peutSaisir } from '@/utils/acces';
import { ENTRY_TYPE_LABELS, UNIT_TYPE_LABELS, meterLabel } from '@/utils/stockLabels';

import { dateCourte as formatDate } from '@/utils/date';
import SearchSelect from '@/Components/SearchSelect';

// What the last sortie of the day shared — who took it, the type, operation, bloc, secteur —
// kept in this browser: the magasinier serves the same person and bloc several times a day, so a
// new sortie starts from them (shown as such, one click clears them). Only that day's: the next
// morning starts blank.
const MEMOIRE = 'stock-sortie-derniere';
const CHAMPS_REPRIS = ['entry_type', 'employee_id', 'employee_name', 'operation_id', 'bloc_id', 'sector_id'];
const aujourdhui = () => new Date().toISOString().slice(0, 10);
const lireMemoire = () => {
    try {
        const m = JSON.parse(window.localStorage.getItem(MEMOIRE) || 'null');
        return m && m.jour === aujourdhui() ? m : null;
    } catch {
        return null;
    }
};
const garderMemoire = (data) => {
    try {
        window.localStorage.setItem(MEMOIRE, JSON.stringify({ jour: aujourdhui(), ...Object.fromEntries(CHAMPS_REPRIS.map((k) => [k, data[k] ?? ''])) }));
    } catch {
        // storage unavailable: the next sortie just starts blank
    }
};

export default function Index({ auth, manualStockEntries, filters = {}, products, employees, vehicles, blocs, sectors, parcelles, operations, vehicleMaintenanceLogs, exitTypes }) {
    const [isCreating, setIsCreating] = useState(false);
    const { values, set, reset: resetFilters, active } = useListFilters('stock.manual-entries.index', filters);
    const filteredEntries = manualStockEntries.data;

    const [deletingEntry, setDeletingEntry] = useState(null);
    const [isDeleteModalOpen, setIsDeleteModalOpen] = useState(false);
    const [isManagingTypes, setIsManagingTypes] = useState(false);
    // Toggle between picking an existing Employee and typing a name for someone outside the
    // farm's employee list (a contractor, another farm's driver...) — the two fields are
    // mutually exclusive on submit, so switching modes clears whichever one isn't shown.
    const [employeeInputMode, setEmployeeInputMode] = useState('list');
    // The fields this new sortie took from the day's last one (empty: it started blank).
    const [repris, setRepris] = useState([]);
    // The magasinier (Stock saisie) records sorties and manages their types; others only consult.
    const canWrite = peutSaisir(auth.user, 'stock');

    // Several products can leave at once: one line each, the rest of the form shared by all.
    const emptyLine = () => ({ product_id: '', quantity: '' });
    const { data, setData, post, processing, reset, errors } = useForm({
        lignes: [emptyLine()],
        entry_type: 'consumption',
        employee_id: '',
        employee_name: '',
        vehicle_id: '',
        maintenance_log_id: '',
        pointage_record_id: '',
        operation_id: '',
        bloc_id: '',
        sector_id: '',
        parcelle_id: '',
        date: new Date().toISOString().slice(0, 10),
        notes: '',
        odometer_km: '',
    });

    const formatLogOption = (log) => {
        const date = new Date(log.performed_at).toLocaleDateString('fr-FR', { day: '2-digit', month: 'short', year: 'numeric' });
        return `${date} — ${log.description.slice(0, 60)}`;
    };
    const vehicleLogsFor = (vehicleId) => vehicleMaintenanceLogs.filter((log) => String(log.vehicle_id) === String(vehicleId));

    const filteredSectors = data.bloc_id
        ? sectors.filter((sector) => String(sector.bloc_id) === String(data.bloc_id))
        : [];
    const filteredParcelles = data.sector_id
        ? parcelles.filter((parcelle) => String(parcelle.sector_id) === String(data.sector_id))
        : [];

    const selectedVehicle = vehicles.find((v) => String(v.id) === String(data.vehicle_id));
    // A tractor/truck works a field (bloc/opération apply); a car/van is just transport (they don't).
    const hidesFieldContext = selectedVehicle && ['car', 'van'].includes(selectedVehicle.type);

    // A new sortie, from the day's last one where it still makes sense (every id still listed).
    const ouvrirNouvelle = () => {
        const m = lireMemoire();
        const existe = (liste, id) => liste.some((x) => String(x.id) === String(id));
        const valides = m ? {
            entry_type: exitTypes.some((t) => t.key === m.entry_type) ? m.entry_type : '',
            employee_id: existe(employees, m.employee_id) ? String(m.employee_id) : '',
            employee_name: m.employee_name || '',
            operation_id: existe(operations, m.operation_id) ? String(m.operation_id) : '',
            bloc_id: existe(blocs, m.bloc_id) ? String(m.bloc_id) : '',
            sector_id: existe(sectors, m.sector_id) && sectors.some((x) => String(x.id) === String(m.sector_id) && String(x.bloc_id) === String(m.bloc_id)) ? String(m.sector_id) : '',
        } : {};
        const pris = Object.keys(valides).filter((k) => valides[k] && !(k === 'entry_type' && valides[k] === 'consumption'));
        if (pris.length > 0) {
            setData((prev) => ({ ...prev, ...Object.fromEntries(pris.map((k) => [k, valides[k]])) }));
            setEmployeeInputMode(valides.employee_name && !valides.employee_id ? 'text' : 'list');
        }
        setRepris(pris);
        setIsCreating(true);
    };
    const effacerRepris = () => {
        setData((prev) => ({ ...prev, entry_type: 'consumption', employee_id: '', employee_name: '', operation_id: '', bloc_id: '', sector_id: '', parcelle_id: '' }));
        setEmployeeInputMode('list');
        setRepris([]);
    };
    const LIBELLES_REPRIS = { entry_type: 'type', employee_id: 'personne', employee_name: 'personne', operation_id: 'opération', bloc_id: 'bloc', sector_id: 'secteur' };
    const reprisTexte = [...new Set(repris.map((k) => LIBELLES_REPRIS[k]))].join(', ');

    const submit = (e) => {
        e.preventDefault();
        const envoye = data;
        post(route('stock.manual-entries.store'), {
            onSuccess: () => {
                garderMemoire(envoye);
                setRepris([]);
                reset();
                setEmployeeInputMode('list');
                setIsCreating(false);
            },
        });
    };

    // Only fuel/oil/parts-type products are tied to a specific vehicle when they leave the magasin.
    const productOf = (ligne) => products.find((p) => String(p.id) === String(ligne.product_id));
    const lineProducts = data.lignes.map(productOf).filter(Boolean);
    const isVehicleConsumable = lineProducts.some((p) => p.category?.is_vehicle_related);
    // Fuel consumed is a fill-up: recorded on the Carburant page, for the vehicle (required).
    const isRavitaillement = data.entry_type === 'consumption' && lineProducts.some((p) => p.category?.is_carburant);

    const setLine = (index, field, value) => setData((prev) => {
        const lignes = prev.lignes.map((l, i) => (i === index ? { ...l, [field]: value } : l));
        // No vehicle-related product left: no vehicle to keep.
        const stillVehicle = lignes.some((l) => productOf(l)?.category?.is_vehicle_related);
        return { ...prev, lignes, vehicle_id: stillVehicle ? prev.vehicle_id : '', maintenance_log_id: stillVehicle ? prev.maintenance_log_id : '' };
    });
    const addLine = () => setData((prev) => ({ ...prev, lignes: [...prev.lignes, emptyLine()] }));
    const removeLine = (index) => setData((prev) => ({ ...prev, lignes: prev.lignes.filter((_, i) => i !== index) }));
    const chosenIds = data.lignes.map((l) => String(l.product_id)).filter(Boolean);

    const getEntryTypeColor = (type) => {
        const colors = {
            'consumption': 'bg-red-100 text-red-800',
            'transfer': 'bg-primary-100 text-primary-800',
            'loss': 'bg-orange-100 text-orange-800',
            'theft': 'bg-purple-100 text-purple-800',
            'damage': 'bg-yellow-100 text-yellow-800',
            'maintenance': 'bg-teal-100 text-teal-800',
        };
        return colors[type] || 'bg-gray-100 text-gray-800';
    };

    const getEntryTypeLabel = (type) => exitTypes.find((t) => t.key === type)?.label || ENTRY_TYPE_LABELS[type] || type;

    const selectedExitType = exitTypes.find((t) => t.key === data.entry_type);

    const handleDelete = () => {
        if (deletingEntry) {
            router.delete(route('stock.manual-entries.destroy', deletingEntry.id), {
                onSuccess: () => {
                    setIsDeleteModalOpen(false);
                    setDeletingEntry(null);
                },
            });
        }
    };

    const openDeleteModal = (entry) => {
        setDeletingEntry(entry);
        setIsDeleteModalOpen(true);
    };

    const closeDeleteModal = () => {
        setIsDeleteModalOpen(false);
        setDeletingEntry(null);
    };

    return (
        <AuthenticatedLayout
            user={auth.user}
            header={
                <div className="flex flex-wrap justify-between items-center gap-4">
                    <div>
                        <h2 className="font-bold text-2xl text-gray-900 tracking-tight leading-tight">Sorties de stock</h2>
                        <p className="text-sm text-gray-500 mt-1">Enregistrez les consommations, transferts et ajustements de stock</p>
                    </div>
                    {canWrite && (
                        <div className="flex flex-wrap items-center gap-2 sm:gap-3">
                            <button
                                onClick={() => setIsManagingTypes(true)}
                                className="text-gray-500 hover:text-gray-700 px-3 py-2.5 sm:px-4 sm:py-3 rounded-xl font-bold uppercase tracking-wider sm:tracking-widest text-xs sm:text-sm border-2 border-gray-200 hover:border-gray-300 transition-all flex items-center gap-2"
                            >
                                <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z" />
                                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
                                </svg>
                                Types de Sortie
                            </button>
                            <button data-raccourci="n"
                                onClick={ouvrirNouvelle}
                                className="bg-primary-600 hover:bg-primary-700 text-white px-3 py-2.5 sm:px-6 sm:py-3 rounded-xl font-black uppercase tracking-wider sm:tracking-widest text-xs sm:text-sm shadow-md transition-all flex items-center gap-2"
                            >
                                <svg className="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M12 6v6m0 0v6m0-6h6m-6 0H6" />
                                </svg>
                                Nouvelle Sortie
                            </button>
                        </div>
                    )}
                </div>
            }
        >
            <Head title="Sorties de Stock" />

            <div className="py-8">
                <div className="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
                    {/* Filters */}
                    <div className="bg-white shadow-sm sm:rounded-2xl border border-gray-100 p-6">
                        <div className="grid grid-cols-2 md:grid-cols-5 gap-3 md:gap-4">
                            <div className="col-span-2">
                                <label className="block text-sm font-medium text-gray-700 mb-2">Rechercher</label>
                                <div className="relative">
                                    <input
                                        type="text"
                                        placeholder="Produit, employé, véhicule..."
                                        value={values.search || ''}
                                        onChange={(e) => set('search', e.target.value)}
                                        className="w-full pl-10 pr-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-primary-500 focus:border-primary-500"
                                    />
                                    <svg className="absolute left-3 top-2.5 h-5 w-5 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                                    </svg>
                                </div>
                            </div>
                            <div className="col-span-2 md:col-span-1">
                                <label className="block text-sm font-medium text-gray-700 mb-2">Type de Sortie</label>
                                <select
                                    value={values.entry_type || ''}
                                    onChange={(e) => set('entry_type', e.target.value)}
                                    className="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-primary-500 focus:border-primary-500"
                                >
                                    <option value="">Tous les types</option>
                                    {exitTypes.map((exitType) => (
                                        <option key={exitType.key} value={exitType.key}>{exitType.label}</option>
                                    ))}
                                </select>
                            </div>
                            <div>
                                <label className="block text-sm font-medium text-gray-700 mb-2">Du</label>
                                <input type="date" value={values.from || ''} onChange={(e) => set('from', e.target.value)} className="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-primary-500 focus:border-primary-500" />
                            </div>
                            <div>
                                <label className="block text-sm font-medium text-gray-700 mb-2">Au</label>
                                <input type="date" value={values.to || ''} onChange={(e) => set('to', e.target.value)} className="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-primary-500 focus:border-primary-500" />
                            </div>
                        </div>
                        <div className="mt-3 flex flex-wrap items-center gap-4 text-xs">
                            {/* Opened from Charges de la ferme on one bloc. */}
                            {values.bloc_id && (
                                <span className="inline-flex items-center gap-1 rounded-full bg-primary-50 border border-primary-200 px-2.5 py-1 font-semibold text-primary-800">
                                    Bloc : {blocs.find((b) => String(b.id) === String(values.bloc_id))?.name || values.bloc_id}
                                    <button type="button" onClick={() => set('bloc_id', '')} className="ml-1 text-primary-600 hover:text-primary-900" title="Tous les blocs">✕</button>
                                </span>
                            )}
                            {active && (
                                <button type="button" onClick={resetFilters} className="font-medium text-gray-500 hover:text-primary-600">
                                    Effacer les filtres
                                </button>
                            )}
                        </div>
                    </div>

                    {/* Entries Table */}
                    <div className="bg-white shadow-sm sm:rounded-2xl border border-gray-100 overflow-hidden">
                        <div className="p-6 border-b border-gray-100">
                            <div className="flex flex-wrap justify-between items-center gap-3">
                                <h3 className="text-lg font-black text-gray-800 uppercase tracking-tighter">Historique des Sorties</h3>
                                <span className="text-sm text-gray-500">{manualStockEntries.total} sortie(s)</span>
                            </div>
                        </div>

                        {filteredEntries.length === 0 ? (
                            <div className="text-center py-16">
                                <svg className="mx-auto h-12 w-12 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2h-2a2 2 0 01-2-2z" />
                                </svg>
                                <p className="mt-4 text-gray-500">Aucune sortie trouvée</p>
                                {canWrite && !active && (
                                    <button
                                        onClick={ouvrirNouvelle}
                                        className="mt-4 text-primary-600 hover:text-primary-700 font-medium"
                                    >
                                        Enregistrer votre première sortie
                                    </button>
                                )}
                            </div>
                        ) : (
                            <div className="overflow-x-auto liste-longue">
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
                                            <th scope="col" className="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">
                                                Responsable
                                            </th>
                                            <th scope="col" className="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">
                                                Destination
                                            </th>
                                            <th scope="col" className="relative px-6 py-3">
                                                <span className="sr-only">Actions</span>
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody className="bg-white divide-y divide-gray-200">
                                        {filteredEntries.map((entry) => (
                                            <tr key={entry.id} className="hover:bg-gray-50 transition-colors">
                                                <td className="px-6 py-4 whitespace-nowrap text-sm text-gray-500">
                                                    {formatDate(entry.date)}
                                                    {/* On a phone the card's title: the date and the product. */}
                                                    <span className="sm:hidden font-bold text-gray-900"> · {entry.product?.name || 'N/A'}</span>
                                                </td>
                                                <td className="px-6 py-4 whitespace-nowrap max-sm:!hidden">
                                                    <div className="flex items-center">
                                                        <div className="flex-shrink-0 h-8 w-8 bg-primary-100 rounded-full flex items-center justify-center">
                                                            <svg className="h-4 w-4 text-primary-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                                <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4m0-10l8-4m-8 4L4 7m8 4v10" />
                                                            </svg>
                                                        </div>
                                                        <div className="ml-3">
                                                            <div className="text-sm font-medium text-gray-900">{entry.product?.name || 'N/A'}</div>
                                                        </div>
                                                    </div>
                                                </td>
                                                <td className="px-6 py-4 whitespace-nowrap">
                                                    <span className={`px-2 py-1 inline-flex text-xs leading-5 font-semibold rounded-full ${getEntryTypeColor(entry.entry_type)}`}>
                                                        {getEntryTypeLabel(entry.entry_type)}
                                                    </span>
                                                </td>
                                                <td className="px-6 py-4 whitespace-nowrap">
                                                    <div className="text-sm font-medium text-gray-900">{formatNumber(entry.quantity)} {UNIT_TYPE_LABELS[entry.product?.unit_type] || entry.product?.unit_type || ''}</div>
                                                </td>
                                                <td className={`px-6 py-4 whitespace-nowrap text-sm text-gray-500 ${entry.employee?.full_name || entry.employee_name ? '' : 'max-sm:!hidden'}`}>
                                                    {entry.employee?.full_name || (entry.employee_name ? (
                                                        <span>{entry.employee_name} <span className="text-[10px] font-bold text-amber-600 uppercase">(externe)</span></span>
                                                    ) : 'N/A')}
                                                </td>
                                                <td className="px-6 py-4 whitespace-nowrap text-sm text-gray-500">
                                                    <div className="text-xs">
                                                        {entry.vehicle?.name && <div>{entry.vehicle.name}</div>}
                                                        {entry.maintenance_log && <div className="text-teal-600">🔧 {entry.maintenance_log.description.slice(0, 30)}</div>}
                                                        {entry.operation?.name && <div>{entry.operation.name}</div>}
                                                        {entry.bloc?.name && <div>{entry.bloc.name}</div>}
                                                        {!entry.vehicle && !entry.operation && !entry.bloc && <span>-</span>}
                                                    </div>
                                                </td>
                                                <td className="px-6 py-4 whitespace-nowrap text-right text-sm font-medium">
                                                    <div className="flex items-center justify-end space-x-2">
                                                        <Link
                                                            href={route('stock.manual-entries.show', entry.id)}
                                                            className="text-gray-400 hover:text-primary-600 transition-colors"
                                                            title="Voir"
                                                        >
                                                            <svg className="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                                <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
                                                                <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z" />
                                                            </svg>
                                                        </Link>
                                                        {/* A treatment order's sortie changes only through its order. */}
                                                        {entry.ordre_traitement && (
                                                            <Link
                                                                href={route('technique.traitements.index')}
                                                                className="px-2 py-0.5 rounded-full bg-lime-50 text-lime-700 text-[11px] font-bold hover:bg-lime-100"
                                                                title="Sortie d'un ordre de traitement : elle se modifie depuis Traitements"
                                                            >
                                                                OT-{String(entry.ordre_traitement.numero).padStart(6, '0')}
                                                            </Link>
                                                        )}
                                                        {canWrite && !entry.ordre_traitement && (
                                                            <Link
                                                                href={route('stock.manual-entries.edit', entry.id)}
                                                                className="text-gray-400 hover:text-primary-600 transition-colors"
                                                                title="Modifier"
                                                            >
                                                                <svg className="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z" />
                                                                </svg>
                                                            </Link>
                                                        )}
                                                        {canWrite && !entry.ordre_traitement && (
                                                            <button
                                                                onClick={() => openDeleteModal(entry)}
                                                                className="text-gray-400 hover:text-red-600 transition-colors"
                                                                title="Supprimer"
                                                            >
                                                                <svg className="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                                                                </svg>
                                                            </button>
                                                        )}
                                                    </div>
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        )}
                        <Pagination paginator={manualStockEntries} />
                    </div>
                </div>
            </div>

            {/* CREATE STOCK SORTIE MODAL */}
            <Modal show={isCreating} onClose={() => setIsCreating(false)}>
                <div className="p-4 sm:p-8">
                    <div className="flex justify-between items-center mb-6">
                        <h3 className="text-xl font-black text-gray-800 uppercase tracking-tighter">Enregistrer une Sortie de Stock</h3>
                        <button
                            onClick={() => setIsCreating(false)}
                            className="text-gray-400 hover:text-gray-600 transition-colors"
                        >
                            <svg className="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M6 18L18 6M6 6l12 12" />
                            </svg>
                        </button>
                    </div>
                    {repris.length > 0 && (
                        <div className="-mt-3 mb-4 flex flex-wrap items-center justify-between gap-2 rounded-lg bg-primary-50 border border-primary-100 px-3 py-2 text-xs text-primary-800">
                            <span>Repris de la dernière sortie : {reprisTexte}.</span>
                            <button type="button" onClick={effacerRepris} className="font-bold underline">Effacer</button>
                        </div>
                    )}
                    <form onSubmit={submit} className="space-y-6">
                        <div className="grid grid-cols-1 md:grid-cols-2 gap-6">

                            <div className="md:col-span-2">
                                <InputLabel value="Produits sortis *" />
                                <div className="mt-1 space-y-2">
                                    {data.lignes.map((ligne, index) => {
                                        const product = productOf(ligne);
                                        const unit = product ? (UNIT_TYPE_LABELS[product.unit_type] || product.unit_type) : '';
                                        const over = product && Number(ligne.quantity) > Number(product.quantity_on_hand ?? 0);
                                        return (
                                            <div key={index}>
                                                <div className="flex flex-wrap sm:flex-nowrap items-start gap-2">
                                                    <div className="w-full sm:w-auto sm:flex-1 min-w-0">
                                                        <SearchSelect
                                                            aria-label={`Produit ${index + 1}`}
                                                            className="block w-full border-gray-300 focus:border-primary-500 focus:ring-primary-500 rounded-lg shadow-sm text-sm"
                                                            value={ligne.product_id}
                                                            onChange={(v) => setLine(index, 'product_id', v)}
                                                            placeholder="-- Produit --"
                                                            required
                                                            options={products.map((p) => ({
                                                                value: p.id,
                                                                label: p.name,
                                                                hint: `dispo ${formatNumber(p.quantity_on_hand ?? 0)} ${UNIT_TYPE_LABELS[p.unit_type] || p.unit_type}`,
                                                                disabled: chosenIds.includes(String(p.id)) && String(p.id) !== String(ligne.product_id),
                                                            }))}
                                                        />
                                                    </div>
                                                    <div className="flex-1 sm:flex-none sm:w-36 shrink-0">
                                                        <div className="relative">
                                                            <input
                                                                aria-label={`Quantité ${index + 1}`}
                                                                type="number" inputMode="decimal"
                                                                step="0.01"
                                                                min="0.01"
                                                                className={`block w-full rounded-lg shadow-sm text-sm pr-14 ${over ? 'border-red-400 focus:border-red-500 focus:ring-red-500' : 'border-gray-300 focus:border-primary-500 focus:ring-primary-500'}`}
                                                                value={ligne.quantity}
                                                                onChange={(e) => setLine(index, 'quantity', e.target.value)}
                                                                placeholder="Qté"
                                                                required
                                                            />
                                                            <span className="absolute right-3 top-2 text-xs text-gray-400">{unit}</span>
                                                        </div>
                                                    </div>
                                                    <button
                                                        type="button"
                                                        onClick={() => removeLine(index)}
                                                        disabled={data.lignes.length === 1}
                                                        className="mt-2 text-gray-400 hover:text-red-600 disabled:opacity-20"
                                                        title="Retirer ce produit"
                                                    >
                                                        <svg className="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                            <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M6 18L18 6M6 6l12 12" />
                                                        </svg>
                                                    </button>
                                                </div>
                                                {over && <p className="mt-1 text-xs text-red-600">Plus que le stock disponible ({formatNumber(product.quantity_on_hand ?? 0)} {unit}).</p>}
                                                <InputError message={errors[`lignes.${index}.product_id`]} className="mt-1" />
                                                <InputError message={errors[`lignes.${index}.quantity`]} className="mt-1" />
                                            </div>
                                        );
                                    })}
                                </div>
                                <button type="button" onClick={addLine} className="mt-2 text-sm font-bold text-primary-600 hover:text-primary-800">
                                    + Ajouter un produit
                                </button>
                                <InputError message={errors.lignes} className="mt-2" />
                            </div>

                            <div>
                                <InputLabel htmlFor="entry_type" value="Type de Sortie *" />
                                <select
                                    id="entry_type"
                                    className="mt-1 block w-full border-gray-300 focus:border-primary-500 focus:ring-primary-500 rounded-lg shadow-sm"
                                    value={data.entry_type}
                                    onChange={(e) => {
                                        const nextType = exitTypes.find((t) => t.key === e.target.value);
                                        setData((prev) => ({
                                            ...prev,
                                            entry_type: e.target.value,
                                            maintenance_log_id: nextType?.requires_maintenance_log ? prev.maintenance_log_id : '',
                                        }));
                                    }}
                                    required
                                >
                                    {exitTypes.map((exitType) => (
                                        <option key={exitType.key} value={exitType.key}>{exitType.label}</option>
                                    ))}
                                </select>
                                <InputError message={errors.entry_type} className="mt-2" />
                            </div>

                            <div>
                                <InputLabel htmlFor="date" value="Date *" />
                                <TextInput
                                    id="date"
                                    type="date"
                                    className="mt-1 block w-full"
                                    value={data.date}
                                    onChange={(e) => setData('date', e.target.value)}
                                    required
                                />
                                <InputError message={errors.date} className="mt-2" />
                            </div>

                            <div>
                                <div className="flex items-center justify-between mb-1">
                                    <InputLabel htmlFor="employee_id" value="Qui a pris le produit ?" />
                                    <button
                                        type="button"
                                        onClick={() => {
                                            const next = employeeInputMode === 'list' ? 'text' : 'list';
                                            setEmployeeInputMode(next);
                                            setData(next === 'list'
                                                ? { ...data, employee_name: '' }
                                                : { ...data, employee_id: '' });
                                        }}
                                        className="text-xs font-bold text-primary-600 hover:text-primary-800"
                                    >
                                        {employeeInputMode === 'list' ? 'Personne hors ferme ?' : '← Choisir un employé'}
                                    </button>
                                </div>
                                {employeeInputMode === 'list' ? (
                                    <SearchSelect
                                        id="employee_id"
                                        className="mt-1 block w-full border-gray-300 focus:border-primary-500 focus:ring-primary-500 rounded-lg shadow-sm"
                                        value={data.employee_id}
                                        onChange={(v) => setData('employee_id', v)}
                                        placeholder="-- Sélectionner un employé --"
                                        emptyLabel="— Aucun —"
                                        options={employees.map((employee) => ({ value: employee.id, label: employee.full_name }))}
                                    />
                                ) : (
                                    <TextInput
                                        id="employee_name"
                                        className="mt-1 block w-full"
                                        placeholder="Nom de la personne"
                                        value={data.employee_name}
                                        onChange={(e) => setData('employee_name', e.target.value)}
                                    />
                                )}
                                <InputError message={errors.employee_id} className="mt-2" />
                                <InputError message={errors.employee_name} className="mt-2" />
                            </div>

                            {isVehicleConsumable && (
                                <div>
                                    <InputLabel htmlFor="vehicle_id" value={isRavitaillement ? 'Véhicule / matériel ravitaillé *' : 'Véhicule'} />
                                    <SearchSelect
                                        id="vehicle_id"
                                        className="mt-1 block w-full border-gray-300 focus:border-primary-500 focus:ring-primary-500 rounded-lg shadow-sm"
                                        value={data.vehicle_id}
                                        onChange={(v) => setData((prev) => ({ ...prev, vehicle_id: v, maintenance_log_id: '' }))}
                                        placeholder="-- Sélectionner un véhicule --"
                                        emptyLabel="— Aucun —"
                                        options={vehicles.map((vehicle) => ({ value: vehicle.id, label: vehicle.name, hint: vehicle.plate_number || vehicle.serial_number || '' }))}
                                    />
                                    <InputError message={errors.vehicle_id} className="mt-2" />
                                    {isRavitaillement && (
                                        <p className="mt-2 text-xs text-orange-700">
                                            Ce plein est enregistré comme ravitaillement : il apparaît dans Carburant (coût du véhicule), pas dans les sorties.
                                        </p>
                                    )}
                                </div>
                            )}

                            {isVehicleConsumable && data.vehicle_id && (
                                <div>
                                    <InputLabel htmlFor="odometer_km" value={meterLabel(selectedVehicle?.type)} />
                                    <TextInput
                                        id="odometer_km"
                                        type="number" inputMode="decimal"
                                        step="0.01"
                                        min="0"
                                        className="mt-1 block w-full"
                                        value={data.odometer_km}
                                        onChange={(e) => setData('odometer_km', e.target.value)}
                                        placeholder="Ex: 12500.5"
                                    />
                                    <InputError message={errors.odometer_km} className="mt-2" />
                                </div>
                            )}

                            {isVehicleConsumable && data.vehicle_id && selectedExitType?.requires_maintenance_log && (
                                <div className="md:col-span-2">
                                    <InputLabel htmlFor="maintenance_log_id" value="Intervention de Maintenance Liée" />
                                    <select
                                        id="maintenance_log_id"
                                        className="mt-1 block w-full border-gray-300 focus:border-primary-500 focus:ring-primary-500 rounded-lg shadow-sm"
                                        value={data.maintenance_log_id}
                                        onChange={(e) => setData('maintenance_log_id', e.target.value)}
                                    >
                                        <option value="">-- Aucune (pièce hors intervention) --</option>
                                        {vehicleLogsFor(data.vehicle_id).map((log) => (
                                            <option key={log.id} value={log.id}>{formatLogOption(log)}</option>
                                        ))}
                                    </select>
                                    <p className="text-xs text-gray-500 mt-1">Rattache le coût de cette pièce à une intervention enregistrée sur la fiche du véhicule.</p>
                                    <InputError message={errors.maintenance_log_id} className="mt-2" />
                                </div>
                            )}

                            {!hidesFieldContext && (
                                <>
                                    <div>
                                        <InputLabel htmlFor="operation_id" value="Opération" />
                                        <SearchSelect
                                            id="operation_id"
                                            className="mt-1 block w-full border-gray-300 focus:border-primary-500 focus:ring-primary-500 rounded-lg shadow-sm"
                                            value={data.operation_id}
                                            onChange={(v) => setData('operation_id', v)}
                                            placeholder="-- Sélectionner une opération --"
                                            emptyLabel="— Aucune —"
                                            options={operations.map((operation) => ({ value: operation.id, label: operation.name, hint: operation.abbreviation || '' }))}
                                        />
                                        <InputError message={errors.operation_id} className="mt-2" />
                                    </div>

                                    <div className="grid grid-cols-1 sm:grid-cols-3 gap-3 sm:gap-4 md:col-span-2">
                                        <div>
                                            <InputLabel htmlFor="bloc_id" value="Bloc" />
                                            <select
                                                id="bloc_id"
                                                className="mt-1 block w-full border-gray-300 focus:border-primary-500 focus:ring-primary-500 rounded-lg shadow-sm"
                                                value={data.bloc_id}
                                                onChange={(e) => setData((prev) => ({ ...prev, bloc_id: e.target.value, sector_id: '', parcelle_id: '' }))}
                                            >
                                                <option value="">-- Sélectionner --</option>
                                                {blocs.map((bloc) => (
                                                    <option key={bloc.id} value={bloc.id}>{bloc.name}</option>
                                                ))}
                                            </select>
                                            <InputError message={errors.bloc_id} className="mt-2" />
                                        </div>
                                        <div>
                                            <InputLabel htmlFor="sector_id" value="Secteur" />
                                            <select
                                                id="sector_id"
                                                className="mt-1 block w-full border-gray-300 focus:border-primary-500 focus:ring-primary-500 rounded-lg shadow-sm disabled:bg-gray-100 disabled:text-gray-400"
                                                value={data.sector_id}
                                                onChange={(e) => setData((prev) => ({ ...prev, sector_id: e.target.value, parcelle_id: '' }))}
                                                disabled={!data.bloc_id}
                                            >
                                                <option value="">{data.bloc_id ? '-- Sélectionner --' : '-- Choisir un bloc d\'abord --'}</option>
                                                {filteredSectors.map((sector) => (
                                                    <option key={sector.id} value={sector.id}>{sector.name}</option>
                                                ))}
                                            </select>
                                            <InputError message={errors.sector_id} className="mt-2" />
                                        </div>
                                        <div>
                                            <InputLabel htmlFor="parcelle_id" value="Parcelle" />
                                            <select
                                                id="parcelle_id"
                                                className="mt-1 block w-full border-gray-300 focus:border-primary-500 focus:ring-primary-500 rounded-lg shadow-sm disabled:bg-gray-100 disabled:text-gray-400"
                                                value={data.parcelle_id}
                                                onChange={(e) => setData('parcelle_id', e.target.value)}
                                                disabled={!data.sector_id}
                                            >
                                                <option value="">{data.sector_id ? '-- Sélectionner --' : '-- Choisir un secteur d\'abord --'}</option>
                                                {filteredParcelles.map((parcelle) => (
                                                    <option key={parcelle.id} value={parcelle.id}>{parcelle.name}</option>
                                                ))}
                                            </select>
                                            <InputError message={errors.parcelle_id} className="mt-2" />
                                        </div>
                                    </div>
                                </>
                            )}

                            <div className="md:col-span-2">
                                <InputLabel htmlFor="notes" value="Notes" />
                                <textarea
                                    id="notes"
                                    className="mt-1 block w-full border-gray-300 focus:border-primary-500 focus:ring-primary-500 rounded-lg shadow-sm"
                                    value={data.notes}
                                    onChange={(e) => setData('notes', e.target.value)}
                                    rows="3"
                                    placeholder="Ajoutez des notes supplémentaires..."
                                ></textarea>
                                <InputError message={errors.notes} className="mt-2" />
                            </div>
                        </div>

                        <div className="flex justify-end gap-4 pt-6 border-t mt-6">
                            <SecondaryButton onClick={() => setIsCreating(false)}>Annuler</SecondaryButton>
                            <PrimaryButton disabled={processing} className="bg-primary-600 hover:bg-primary-700">
                                {processing ? 'Enregistrement...' : data.lignes.length > 1 ? `Enregistrer les ${data.lignes.length} produits` : 'Enregistrer la Sortie'}
                            </PrimaryButton>
                        </div>
                    </form>
                </div>
            </Modal>

            {/* DELETE CONFIRMATION MODAL */}
            <Modal show={isDeleteModalOpen} onClose={closeDeleteModal}>
                <div className="p-6">
                    <div className="flex items-center gap-4 mb-4">
                        <div className="h-12 w-12 bg-red-100 rounded-full flex items-center justify-center">
                            <svg className="h-6 w-6 text-red-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
                            </svg>
                        </div>
                        <div>
                            <h3 className="text-lg font-bold text-gray-900">Confirmer la suppression</h3>
                            <p className="text-sm text-gray-500">Cette action est irréversible</p>
                        </div>
                    </div>
                    {deletingEntry && (
                        <div className="bg-gray-50 rounded-lg p-4 mb-4">
                            <p className="text-sm text-gray-600">
                                <span className="font-medium">Produit:</span> {deletingEntry.product?.name}<br />
                                <span className="font-medium">Quantité:</span> {formatNumber(deletingEntry.quantity)} {UNIT_TYPE_LABELS[deletingEntry.product?.unit_type] || deletingEntry.product?.unit_type}<br />
                                <span className="font-medium">Date:</span> {formatDate(deletingEntry.date)}
                            </p>
                        </div>
                    )}
                    <p className="text-sm text-gray-600 mb-6">
                        Êtes-vous sûr de vouloir supprimer cette sortie de stock ? Cette action annulera également le mouvement de stock correspondant.
                    </p>
                    <div className="flex justify-end gap-3">
                        <SecondaryButton onClick={closeDeleteModal}>Annuler</SecondaryButton>
                        <DangerButton onClick={handleDelete}>Supprimer</DangerButton>
                    </div>
                </div>
            </Modal>

            {canWrite && (
                <Modal show={isManagingTypes} onClose={() => setIsManagingTypes(false)}>
                    <ManageExitTypesModal exitTypes={exitTypes} onClose={() => setIsManagingTypes(false)} />
                </Modal>
            )}
        </AuthenticatedLayout>
    );
}

// A farm_manager/super_admin's own settings for what "Type de Sortie" actually offers on the
// create/edit forms — everyone else just picks from whatever's listed there.
function ManageExitTypesModal({ exitTypes, onClose }) {
    const [confirmer, confirmDialog] = useConfirm();
    const [editingId, setEditingId] = useState(null);
    const [editingLabel, setEditingLabel] = useState('');
    const [deleteError, setDeleteError] = useState('');

    const { data, setData, post, processing, errors, reset } = useForm({
        label: '',
        requires_maintenance_log: false,
    });

    const submitNew = (e) => {
        e.preventDefault();
        post(route('stock.exit-types.store'), { onSuccess: () => reset() });
    };

    const startEditing = (exitType) => {
        setEditingId(exitType.id);
        setEditingLabel(exitType.label);
    };

    const saveEditing = (exitType) => {
        if (!editingLabel.trim() || editingLabel === exitType.label) {
            setEditingId(null);
            return;
        }
        router.put(route('stock.exit-types.update', exitType.id), { label: editingLabel }, {
            onSuccess: () => setEditingId(null),
        });
    };

    const remove = async (exitType) => {
        if (!(await confirmer({ titre: 'Supprimer le type', message: `Supprimer le type « ${exitType.label} » ?`, bouton: 'Supprimer', danger: true }))) return;
        setDeleteError('');
        router.delete(route('stock.exit-types.destroy', exitType.id), {
            onError: (errs) => setDeleteError(errs.exit_type || 'Suppression impossible.'),
        });
    };

    return (
        <div className="p-8">
            {confirmDialog}
            <div className="flex justify-between items-center mb-6">
                <h3 className="text-xl font-black text-gray-800 uppercase tracking-tighter">Types de Sortie</h3>
                <button onClick={onClose} className="text-gray-400 hover:text-gray-600 transition-colors">
                    <svg className="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M6 18L18 6M6 6l12 12" />
                    </svg>
                </button>
            </div>

            <p className="text-sm text-gray-500 mb-4">
                Ces options apparaissent dans le champ "Type de Sortie" du formulaire de sortie de stock.
            </p>

            {deleteError && (
                <div className="mb-4 text-sm text-red-600 bg-red-50 border border-red-200 rounded-lg px-3 py-2">{deleteError}</div>
            )}

            <ul className="divide-y divide-gray-100 border border-gray-200 rounded-xl mb-6">
                {exitTypes.map((exitType) => (
                    <li key={exitType.id} className="flex items-center justify-between gap-3 px-4 py-3">
                        {editingId === exitType.id ? (
                            <input
                                type="text"
                                autoFocus
                                value={editingLabel}
                                onChange={(e) => setEditingLabel(e.target.value)}
                                onBlur={() => saveEditing(exitType)}
                                onKeyDown={(e) => e.key === 'Enter' && saveEditing(exitType)}
                                className="flex-1 border-gray-300 focus:border-primary-500 focus:ring-primary-500 rounded-lg shadow-sm text-sm"
                            />
                        ) : (
                            <button
                                onClick={() => startEditing(exitType)}
                                className="flex-1 text-left text-sm font-medium text-gray-700 hover:text-primary-600"
                            >
                                {exitType.label}
                                {exitType.requires_maintenance_log && (
                                    <span className="ml-2 text-[10px] font-bold uppercase tracking-wide text-teal-700 bg-teal-50 px-1.5 py-0.5 rounded">
                                        Maintenance
                                    </span>
                                )}
                            </button>
                        )}
                        <button
                            onClick={() => remove(exitType)}
                            className="text-gray-400 hover:text-red-600 transition-colors"
                            title="Supprimer"
                        >
                            <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                            </svg>
                        </button>
                    </li>
                ))}
            </ul>

            <form onSubmit={submitNew} className="border-t pt-4 space-y-3">
                <InputLabel htmlFor="new_exit_type_label" value="Ajouter un type" />
                <div className="flex gap-3">
                    <TextInput
                        id="new_exit_type_label"
                        className="flex-1"
                        placeholder="Ex: Retour Fournisseur"
                        value={data.label}
                        onChange={(e) => setData('label', e.target.value)}
                    />
                    <PrimaryButton disabled={processing} className="bg-primary-600 hover:bg-primary-700">
                        Ajouter
                    </PrimaryButton>
                </div>
                <InputError message={errors.label} />
                <label className="flex items-center gap-2 text-sm text-gray-600 cursor-pointer select-none">
                    <input
                        type="checkbox"
                        checked={data.requires_maintenance_log}
                        onChange={(e) => setData('requires_maintenance_log', e.target.checked)}
                        className="rounded border-gray-300 text-primary-600 focus:ring-primary-500"
                    />
                    Ce type est lié à une intervention de maintenance (affiche le champ "Intervention liée")
                </label>
            </form>
        </div>
    );
}
