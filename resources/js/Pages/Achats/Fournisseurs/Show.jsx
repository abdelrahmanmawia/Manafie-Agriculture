import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import Modal from '@/Components/Modal';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import DangerButton from '@/Components/DangerButton';
import TextInput from '@/Components/TextInput';
import InputLabel from '@/Components/InputLabel';
import InputError from '@/Components/InputError';
import ToggleSwitch from '@/Components/ToggleSwitch';
import { formatNumber, formatMAD, formatInt } from '@/utils/number';
import { UNIT_TYPE_LABELS } from '@/utils/stockLabels';
import { peutSaisir, voitPrix } from '@/utils/acces';
import FactureFichier from '@/Components/Achats/FactureFichier';

function formatDate(value) {
    if (!value) return '—';
    return new Date(value).toLocaleDateString('fr-FR', { day: '2-digit', month: 'short', year: 'numeric' });
}

const STATUT_FACTURE = { a_payer: ['À payer', 'bg-amber-100 text-amber-800'], payee: ['Payée', 'bg-green-100 text-green-700'] };

// A supplier's bills (for Achats) and its delivery history — every "in" stock movement where
// they're on file as the source. Mirrors Stock/Vehicles/Show.jsx's header/stats/table shape.
export default function Show({ auth, supplier, stats, factures = null, facturesStats = null }) {
    // The magasinier reads the réceptions in quantities (MasquerPrix).
    const prix = voitPrix(auth.user);
    const [isRenaming, setIsRenaming] = useState(false);
    const [confirmingDeletion, setConfirmingDeletion] = useState(false);

    const renameForm = useForm({ name: supplier.name });
    const deleteForm = useForm();

    const openRename = () => {
        renameForm.clearErrors();
        renameForm.setData('name', supplier.name);
        setIsRenaming(true);
    };

    const submitRename = (e) => {
        e.preventDefault();
        renameForm.put(route('achats.fournisseurs.update', supplier.id), {
            preserveScroll: true,
            onSuccess: () => setIsRenaming(false),
        });
    };

    const handleToggleActive = () => {
        router.put(route('achats.fournisseurs.update', supplier.id), { is_active: !supplier.is_active }, { preserveScroll: true });
    };

    const confirmDelete = () => {
        deleteForm.delete(route('achats.fournisseurs.destroy', supplier.id), {
            preserveScroll: true,
            onSuccess: () => setConfirmingDeletion(false),
        });
    };

    const movements = supplier.stock_movements ?? [];

    return (
        <AuthenticatedLayout
            user={auth.user}
            header={
                <div className="flex flex-wrap justify-between items-center gap-3 sm:gap-4">
                    <div className="flex items-center gap-3 sm:gap-4">
                        <Link href={route('achats.fournisseurs.index')} className="text-gray-500 hover:text-gray-700 transition-colors">
                            <svg className="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M10 19l-7-7m0 0l7-7m-7 7h18" />
                            </svg>
                        </Link>
                        <div>
                            <h2 className="font-bold text-lg sm:text-2xl text-gray-900 tracking-tight leading-tight">Détails du fournisseur</h2>
                            <p className="hidden sm:block text-sm text-gray-500 mt-1">{factures ? 'Factures et réceptions' : 'Historique des réceptions'}</p>
                        </div>
                    </div>
                    {peutSaisir(auth.user, 'achats') && (
                        <div className="flex items-center gap-2">
                            <button
                                type="button"
                                onClick={openRename}
                                className="bg-primary-600 hover:bg-primary-700 text-white px-3 sm:px-4 py-2 rounded-xl font-black uppercase tracking-wider sm:tracking-widest text-xs sm:text-base shadow-md transition-all flex items-center gap-2"
                            >
                                <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z" />
                                </svg>
                                Modifier
                            </button>
                            <DangerButton onClick={() => setConfirmingDeletion(true)} className="rounded-xl">Supprimer</DangerButton>
                        </div>
                    )}
                </div>
            }
        >
            <Head title={`Fournisseur: ${supplier.name}`} />

            <div className="py-4 sm:py-8">
                <div className="max-w-6xl mx-auto sm:px-6 lg:px-8 space-y-4 sm:space-y-6">
                    {/* Header Card */}
                    <div className="bg-white shadow-sm sm:rounded-2xl border border-gray-100 overflow-hidden">
                        <div className="p-4 sm:p-6">
                            <div className="flex items-center sm:items-start justify-between gap-3">
                                <div className="flex items-center gap-3 sm:gap-4 min-w-0">
                                    <div className="flex-shrink-0 h-11 w-11 sm:h-16 sm:w-16 bg-gray-100 rounded-xl flex items-center justify-center">
                                        <svg className="h-6 w-6 sm:h-8 sm:w-8 text-gray-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M3 3h2l.4 2M7 13h10l4-8H5.4M7 13L5.4 5M7 13l-2.293 2.293c-.63.63-.184 1.707.707 1.707H17m0 0a2 2 0 100 4 2 2 0 000-4zm-8 2a2 2 0 11-4 0 2 2 0 014 0z" />
                                        </svg>
                                    </div>
                                    <h3 className="text-lg sm:text-2xl font-black text-gray-900 uppercase tracking-tighter leading-tight break-words min-w-0">{supplier.name}</h3>
                                </div>
                                <div className="px-3 sm:px-4 py-2 rounded-lg flex items-center gap-2 sm:gap-3 bg-gray-50 shrink-0">
                                    <span className={`font-semibold text-sm ${supplier.is_active ? 'text-green-600' : 'text-gray-500'}`}>
                                        {supplier.is_active ? 'Actif' : 'Inactif'}
                                    </span>
                                    <ToggleSwitch
                                        checked={supplier.is_active}
                                        onChange={handleToggleActive}
                                        disabled={!peutSaisir(auth.user, 'achats')}
                                    />
                                </div>
                            </div>
                        </div>
                    </div>

                    {/* Its labour contract, managed on the Main-d'œuvre tab of Factures. */}
                    {factures && supplier.mode_facturation && (
                        <div className="bg-white shadow-sm sm:rounded-2xl border border-gray-100 p-4 sm:p-6 flex flex-wrap justify-between items-start gap-3">
                            <div className="text-sm text-gray-700 space-y-1">
                                <div className="text-xs font-bold uppercase tracking-wide text-gray-500">Contrat de main-d'œuvre{supplier.service ? ` — ${supplier.service}` : ''}</div>
                                <div>{supplier.mode_facturation === 'forfait'
                                    ? `Forfait : ${supplier.forfait !== null ? formatMAD(supplier.forfait) : 'non indiqué'} par période`
                                    : `Prix : nuit ${supplier.prix_nuit !== null ? formatMAD(supplier.prix_nuit) : '—'} · jour ${supplier.prix_jour !== null ? formatMAD(supplier.prix_jour) : '—'}`}</div>
                                <div>Effectif : nuit {supplier.effectif_nuit ?? '—'} · jour {supplier.effectif_jour ?? '—'}{(supplier.contrat_debut || supplier.contrat_fin) ? ` · du ${formatDate(supplier.contrat_debut)} au ${formatDate(supplier.contrat_fin)}` : ''}</div>
                            </div>
                            <Link href={route('achats.main-oeuvre.index', { supplier_id: supplier.id })} className="text-sm font-bold text-primary-700 hover:underline">Ses factures de main-d'œuvre →</Link>
                        </div>
                    )}

                    {/* Quick Stats — the réceptions'; left out for a supplier that only sends bills. */}
                    {(stats.total_deliveries > 0 || !factures) && (
                    <div className={`grid grid-cols-2 gap-3 sm:gap-4 ${prix ? 'md:grid-cols-4' : 'md:grid-cols-3'}`}>
                        <div className="bg-white shadow-sm sm:rounded-2xl border border-gray-100 p-4 sm:p-6">
                            <p className="text-xs sm:text-sm text-gray-500">Total Livraisons</p>
                            <p className="text-lg sm:text-2xl font-bold text-gray-900 mt-1">{formatInt(stats.total_deliveries)}</p>
                        </div>
                        {prix && <div className="bg-white shadow-sm sm:rounded-2xl border border-gray-100 p-4 sm:p-6">
                            <p className="text-xs sm:text-sm text-gray-500">Valeur Totale</p>
                            <p className="text-lg sm:text-2xl font-bold text-green-700 mt-1">{formatMAD(stats.total_value)}</p>
                        </div>}
                        <div className="bg-white shadow-sm sm:rounded-2xl border border-gray-100 p-4 sm:p-6">
                            <p className="text-xs sm:text-sm text-gray-500">Produits Distincts</p>
                            <p className="text-lg sm:text-2xl font-bold text-gray-900 mt-1">{formatInt(stats.distinct_products)}</p>
                        </div>
                        <div className="bg-white shadow-sm sm:rounded-2xl border border-gray-100 p-4 sm:p-6">
                            <p className="text-xs sm:text-sm text-gray-500">Dernière Livraison</p>
                            <p className="text-lg sm:text-2xl font-bold text-gray-900 mt-1">{formatDate(stats.last_delivery_date)}</p>
                        </div>
                    </div>
                    )}

                    {factures && (
                        <div className="bg-white shadow-sm sm:rounded-2xl border border-gray-100 overflow-hidden">
                            <div className="px-4 py-3 sm:p-6 border-b border-gray-100 flex flex-wrap justify-between items-center gap-2 sm:gap-3">
                                <h4 className="text-sm sm:text-lg font-black text-gray-800 uppercase tracking-tighter">Factures</h4>
                                <div className="flex flex-wrap gap-x-4 gap-y-1 text-xs sm:text-sm">
                                    <span className="text-gray-500">{formatInt(facturesStats.nombre)} facture(s) · <strong className="text-gray-900">{formatMAD(facturesStats.ttc)}</strong></span>
                                    {facturesStats.a_payer > 0 && <span className="font-semibold text-amber-700">À payer : {formatMAD(facturesStats.a_payer)}</span>}
                                    <Link href={route('achats.factures.index', { supplier_id: supplier.id })} className="font-bold text-primary-700 hover:underline">Voir dans Factures →</Link>
                                </div>
                            </div>
                            {factures.length === 0 ? (
                                <p className="px-6 py-10 text-center text-gray-500 italic">Aucune facture enregistrée pour ce fournisseur.</p>
                            ) : (
                                <div className="overflow-x-auto sm:max-h-96">
                                    <table className="table-cartes w-full text-sm">
                                        <thead className="sticky top-0">
                                            <tr className="text-left text-gray-500 uppercase text-xs tracking-wider bg-gray-50">
                                                <th className="px-6 py-3 font-semibold">Date</th>
                                                <th className="px-6 py-3 font-semibold">Type</th>
                                                <th className="px-6 py-3 font-semibold">N° facture</th>
                                                <th className="px-6 py-3 font-semibold text-right">TTC</th>
                                                <th className="px-6 py-3 font-semibold text-center">Statut</th>
                                                <th className="px-6 py-3 font-semibold">Fichier</th>
                                            </tr>
                                        </thead>
                                        <tbody className="divide-y divide-gray-100">
                                            {factures.map((f) => (
                                                <tr key={f.id}>
                                                    <td className="px-6 py-3 text-gray-600 whitespace-nowrap">
                                                        <div className="flex items-center justify-between gap-2">
                                                            <span className="max-sm:font-medium max-sm:text-gray-900">{formatDate(f.date_facture)}</span>
                                                            <span className="sm:hidden font-semibold text-gray-900">{formatMAD(f.montant_ttc)}</span>
                                                        </div>
                                                        <div className="sm:hidden mt-0.5 flex items-center justify-between gap-2 text-xs text-gray-500 whitespace-normal">
                                                            <span>{f.type_label}{f.numero ? ` · n° ${f.numero}` : ''}</span>
                                                            <span className={'shrink-0 text-[10px] font-black uppercase px-2 py-0.5 rounded ' + (STATUT_FACTURE[f.statut]?.[1] || '')}>{STATUT_FACTURE[f.statut]?.[0]}</span>
                                                        </div>
                                                    </td>
                                                    <td className="px-6 py-3 text-gray-800 max-sm:!hidden">{f.type_label}</td>
                                                    <td className="px-6 py-3 text-gray-600 max-sm:!hidden">{f.numero || '—'}</td>
                                                    <td className="px-6 py-3 text-right font-semibold text-gray-800 whitespace-nowrap max-sm:!hidden">{formatMAD(f.montant_ttc)}</td>
                                                    <td className="px-6 py-3 text-center max-sm:!hidden"><span className={'text-[10px] font-black uppercase px-2 py-1 rounded ' + (STATUT_FACTURE[f.statut]?.[1] || '')}>{STATUT_FACTURE[f.statut]?.[0]}</span></td>
                                                    <td className="px-6 py-3"><FactureFichier facture={f} titre={`${supplier.name}${f.numero ? ` — n° ${f.numero}` : ''}`} sousTitre={`${f.type_label} · ${formatMAD(f.montant_ttc)}`} /></td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            )}
                        </div>
                    )}

                    {/* Delivery history */}
                    <div className="bg-white shadow-sm sm:rounded-2xl border border-gray-100 overflow-hidden">
                        <div className="px-4 py-3 sm:p-6 border-b border-gray-100">
                            <h4 className="text-sm sm:text-lg font-black text-gray-800 uppercase tracking-tighter">Historique des Réceptions</h4>
                        </div>
                        {movements.length === 0 ? (
                            <p className="px-6 py-16 text-center text-gray-500 italic">Aucune réception enregistrée pour ce fournisseur.</p>
                        ) : (
                            <div className="overflow-x-auto"><table className="table-cartes w-full text-sm">
                                <thead>
                                    <tr className="text-left text-gray-500 uppercase text-xs tracking-wider bg-gray-50">
                                        <th className="px-6 py-3 font-semibold">Date</th>
                                        <th className="px-6 py-3 font-semibold">Produit</th>
                                        <th className="px-6 py-3 font-semibold">N° B.L</th>
                                        <th className="px-6 py-3 font-semibold text-right">Quantité</th>
                                        {prix && <th className="px-6 py-3 font-semibold text-right">Coût Unitaire</th>}
                                        {prix && <th className="px-6 py-3 font-semibold text-right">Coût Total</th>}
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-gray-100">
                                    {movements.map((movement) => (
                                        <tr key={movement.id} className={movement.annulation_id ? 'text-gray-400 line-through decoration-gray-300' : ''}>
                                            <td className="px-6 py-3 text-gray-600">
                                                <div className="flex items-start justify-between gap-2">
                                                    <span className="max-sm:font-medium max-sm:text-gray-900">
                                                        {formatDate(movement.date)}
                                                        <span className="sm:hidden"> · {movement.product?.name ?? '—'}</span>
                                                        {movement.annulation_id && <span className="sm:hidden ml-2 no-underline inline-block text-xs font-semibold text-red-700 bg-red-50 px-2 py-0.5 rounded-full">Annulée</span>}
                                                    </span>
                                                    {prix && <span className="sm:hidden shrink-0 whitespace-nowrap font-semibold text-gray-900">{movement.total_cost ? formatMAD(movement.total_cost) : '—'}</span>}
                                                </div>
                                                <div className="sm:hidden mt-0.5 text-xs text-gray-500">
                                                    {formatNumber(movement.quantity)} {UNIT_TYPE_LABELS[movement.product?.unit_type] || movement.product?.unit_type}
                                                    {prix && movement.unit_cost ? ` × ${formatMAD(movement.unit_cost)}` : ''}
                                                    {movement.numero_bl ? ` · B.L ${movement.numero_bl}` : ''}
                                                </div>
                                            </td>
                                            <td className="px-6 py-3 font-medium text-gray-800 max-sm:!hidden">
                                                {movement.product?.name ?? '—'}
                                                {movement.annulation_id && <span className="ml-2 no-underline inline-block text-xs font-semibold text-red-700 bg-red-50 px-2 py-0.5 rounded-full">Annulée</span>}
                                            </td>
                                            <td className="px-6 py-3 text-gray-600 max-sm:!hidden">{movement.numero_bl || '—'}</td>
                                            <td className="px-6 py-3 text-right max-sm:!hidden">
                                                {formatNumber(movement.quantity)} {UNIT_TYPE_LABELS[movement.product?.unit_type] || movement.product?.unit_type}
                                            </td>
                                            {prix && <td className="px-6 py-3 text-right max-sm:!hidden">{movement.unit_cost ? formatMAD(movement.unit_cost) : '—'}</td>}
                                            {prix && <td className="px-6 py-3 text-right font-semibold text-gray-800 max-sm:!hidden">{movement.total_cost ? formatMAD(movement.total_cost) : '—'}</td>}
                                        </tr>
                                    ))}
                                </tbody>
                            </table></div>
                        )}
                    </div>
                </div>
            </div>

            {/* Rename modal */}
            <Modal show={isRenaming} onClose={() => setIsRenaming(false)}>
                <form onSubmit={submitRename} className="p-4 sm:p-8">
                    <h3 className="text-xl font-black text-gray-800 uppercase tracking-tighter mb-6">Renommer le Fournisseur</h3>
                    <InputLabel htmlFor="rename_supplier_name" value="Nom" />
                    <TextInput
                        id="rename_supplier_name"
                        className="block w-full mt-1"
                        value={renameForm.data.name}
                        onChange={(e) => renameForm.setData('name', e.target.value)}
                        required
                        autoFocus
                    />
                    <InputError message={renameForm.errors.name} className="mt-2" />
                    <div className="flex justify-end gap-3 mt-6">
                        <SecondaryButton type="button" onClick={() => setIsRenaming(false)}>Annuler</SecondaryButton>
                        <PrimaryButton disabled={renameForm.processing}>Enregistrer</PrimaryButton>
                    </div>
                </form>
            </Modal>

            {/* Delete confirmation */}
            <Modal show={confirmingDeletion} onClose={() => setConfirmingDeletion(false)}>
                <div className="p-4 sm:p-8">
                    <div className="flex items-center gap-4 mb-4">
                        <div className="h-12 w-12 bg-red-100 rounded-full flex items-center justify-center">
                            <svg className="h-6 w-6 text-red-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
                            </svg>
                        </div>
                        <h2 className="text-xl font-black text-gray-900 uppercase tracking-tighter">Supprimer le fournisseur</h2>
                    </div>
                    <p className="text-gray-600 mb-2">
                        Êtes-vous sûr de vouloir supprimer <strong>{supplier.name}</strong> ?
                    </p>
                    <InputError message={deleteForm.errors.supplier} className="mb-4" />
                    <div className="flex justify-end gap-3">
                        <SecondaryButton type="button" onClick={() => setConfirmingDeletion(false)}>Annuler</SecondaryButton>
                        <DangerButton className="rounded-xl" disabled={deleteForm.processing} onClick={confirmDelete}>
                            {deleteForm.processing ? 'Suppression...' : 'Supprimer'}
                        </DangerButton>
                    </div>
                </div>
            </Modal>
        </AuthenticatedLayout>
    );
}
