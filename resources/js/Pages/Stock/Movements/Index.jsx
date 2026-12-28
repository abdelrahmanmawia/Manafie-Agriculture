import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import Modal from '@/Components/Modal';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import TextInput from '@/Components/TextInput';
import InputLabel from '@/Components/InputLabel';
import InputError from '@/Components/InputError';
import Pagination from '@/Components/Pagination';
import useListFilters from '@/utils/useListFilters';
import { formatNumber, formatMAD } from '@/utils/number';
import { MOVEMENT_TYPE_LABELS as MOVEMENT_LABELS, UNIT_TYPE_LABELS } from '@/utils/stockLabels';
import { peutSaisir, voitPrix } from '@/utils/acces';
import SearchSelect from '@/Components/SearchSelect';

// A sortie left with no note shows its own type (Consommation/Perte/...) instead of a blank
// cell — same label the "Type de Sortie" dropdown uses for that key.
function destinationOf(movement) {
    const r = movement.reference;
    return [r?.bloc?.name, r?.sector?.name, r?.parcelle?.name].filter(Boolean).join(' / ') || r?.vehicle?.name || '';
}

// A card line with nothing in it ("N/A") is left out on a phone; the table keeps it.
const vide = (valeur) => (valeur ? '' : 'max-sm:!hidden');

function observationsOf(movement, exitTypes) {
    if (movement.notes?.trim()) return movement.notes;
    const entryType = movement.reference?.entry_type;
    if (!entryType) return 'N/A';
    return exitTypes.find((t) => t.key === entryType)?.label || entryType;
}

export default function Index({ auth, stockMovements: paginator, filters = {}, canAnnuler = false, aValoriser = 0, products, suppliers, exitTypes = [] }) {
    // The magasinier records quantities; the price comes from the bill (MasquerPrix).
    const prix = voitPrix(auth.user);
    const [isReceiving, setIsReceiving] = useState(false);
    // Cancelling a wrong réception (manager only): StockMovementController::annuler().
    const [annulant, setAnnulant] = useState(null);
    const annulerForm = useForm({ motif: '' });
    const ouvrirAnnulation = (movement) => {
        annulerForm.reset();
        annulerForm.clearErrors();
        setAnnulant(movement);
    };
    const annuler = (e) => {
        e.preventDefault();
        annulerForm.post(route('stock.movements.annuler', annulant.id), {
            preserveScroll: true,
            onSuccess: () => setAnnulant(null),
        });
    };
    const { values, set, reset: resetFilters, active } = useListFilters('stock.movements.index', filters);
    const stockMovements = paginator.data;

    const { data, setData, post, processing, reset, errors } = useForm({
        product_id: products.length > 0 ? products[0].id : '',
        quantity: '',
        unit_cost: '',
        supplier_id: '',
        numero_bl: '',
        date: new Date().toISOString().slice(0, 10),
        notes: '',
    });

    // Support being deep-linked from the Inventory page with ?action=receive
    useEffect(() => {
        if (new URLSearchParams(window.location.search).get('action') === 'receive' && peutSaisir(auth.user, 'stock')) {
            setIsReceiving(true);
        }
    }, []);

    const selectedProduct = products.find((p) => String(p.id) === String(data.product_id));

    const submit = (e) => {
        e.preventDefault();
        post(route('stock.movements.in'), {
            onSuccess: () => {
                reset();
                setIsReceiving(false);
            },
        });
    };

    return (
        <AuthenticatedLayout
            user={auth.user}
            header={
                <div className="flex flex-wrap justify-between items-center gap-4">
                    <div>
                        <h2 className="font-bold text-2xl text-gray-900 tracking-tight leading-tight">Mouvements de stock</h2>
                        <p className="text-sm text-gray-500 mt-1">Historique des entrées et sorties du magasin</p>
                    </div>
                    {peutSaisir(auth.user, 'stock') && (
                        <button data-raccourci="n"
                            onClick={() => setIsReceiving(true)}
                            className="bg-green-600 hover:bg-green-700 text-white px-3 py-2.5 sm:px-6 sm:py-3 rounded-xl font-black uppercase tracking-wider sm:tracking-widest text-xs sm:text-sm shadow-md transition-all flex items-center gap-2"
                        >
                            <svg className="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M12 6v6m0 0v6m0-6h6m-6 0H6" />
                            </svg>
                            Nouvelle Réception
                        </button>
                    )}
                </div>
            }
        >
            <Head title="Mouvements de Stock" />

            <div className="py-8">
                <div className="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
                    {/* Réceptions no bill line prices yet (ValorisationStockService), for whoever sees prices. */}
                    {prix && (aValoriser > 0 || values.a_valoriser) && (
                        <div className="mx-4 sm:mx-0 rounded-2xl border border-sky-200 bg-sky-50 px-4 py-3 flex flex-wrap items-center justify-between gap-2 text-sm text-sky-900">
                            <span><b>{aValoriser} réception{aValoriser > 1 ? 's' : ''} à valoriser</b> : sans facture saisie, au prix de référence en attendant.</span>
                            <button type="button" onClick={() => set('a_valoriser', values.a_valoriser ? '' : '1')} className="px-3 py-1 rounded-lg bg-white border border-sky-300 text-xs font-bold hover:bg-sky-100">
                                {values.a_valoriser ? 'Tous les mouvements' : 'Voir seulement celles-ci'}
                            </button>
                        </div>
                    )}
                    <div className="bg-white shadow-sm sm:rounded-2xl border border-gray-100 p-6">
                        <div className="grid grid-cols-2 md:grid-cols-6 gap-3 md:gap-4">
                            <div className="col-span-2">
                                <label className="block text-sm font-medium text-gray-700 mb-2">Rechercher</label>
                                <input
                                    type="text"
                                    placeholder="Produit, N° BL, note..."
                                    value={values.search || ''}
                                    onChange={(e) => set('search', e.target.value)}
                                    className="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-green-500 focus:border-green-500"
                                />
                            </div>
                            <div className="col-span-1">
                                <label className="block text-sm font-medium text-gray-700 mb-2">Type</label>
                                <select value={values.movement_type || ''} onChange={(e) => set('movement_type', e.target.value)} className="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-green-500 focus:border-green-500">
                                    <option value="">Tous</option>
                                    <option value="in">Entrées</option>
                                    <option value="out">Sorties</option>
                                    <option value="adjustment">Ajustements</option>
                                </select>
                            </div>
                            <div className="col-span-1">
                                <label className="block text-sm font-medium text-gray-700 mb-2">Produit</label>
                                <SearchSelect
                                    className="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-green-500 focus:border-green-500"
                                    value={values.product_id || ''}
                                    onChange={(v) => set('product_id', v)}
                                    placeholder="Tous les produits"
                                    emptyLabel="Tous"
                                    options={products.map((p) => ({ value: p.id, label: p.name }))}
                                />
                            </div>
                            <div>
                                <label className="block text-sm font-medium text-gray-700 mb-2">Du</label>
                                <input type="date" value={values.from || ''} onChange={(e) => set('from', e.target.value)} className="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-green-500 focus:border-green-500" />
                            </div>
                            <div>
                                <label className="block text-sm font-medium text-gray-700 mb-2">Au</label>
                                <input type="date" value={values.to || ''} onChange={(e) => set('to', e.target.value)} className="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-green-500 focus:border-green-500" />
                            </div>
                        </div>
                        {active && (
                            <button type="button" onClick={resetFilters} className="mt-3 text-xs font-medium text-gray-500 hover:text-green-700">
                                Effacer les filtres
                            </button>
                        )}
                    </div>

                    <div className="bg-white shadow-sm sm:rounded-2xl border border-gray-100 overflow-hidden">
                        <div className="p-4 sm:p-6 border-b border-gray-100 flex justify-between items-center gap-3">
                            <h3 className="text-base sm:text-lg font-black text-gray-800 uppercase tracking-tighter">Tous les Mouvements<span className="hidden sm:inline"> de Stock</span></h3>
                            <span className="text-sm text-gray-500 whitespace-nowrap">{paginator.total} mouvement(s)</span>
                        </div>

                        {stockMovements.length === 0 ? (
                            <div className="text-center py-16">
                                <svg className="mx-auto h-12 w-12 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M8 7h12m0 0l-4-4m4 4l-4 4m0 6H4m0 0l4 4m-4-4l4-4" />
                                </svg>
                                <p className="mt-4 text-gray-500">{active ? 'Aucun mouvement pour ces filtres.' : 'Aucun mouvement de stock enregistré pour le moment.'}</p>
                                <button onClick={() => setIsReceiving(true)} className="mt-4 text-green-600 hover:text-green-700 font-medium">
                                    Enregistrer une réception
                                </button>
                            </div>
                        ) : (
                            <div className="overflow-x-auto liste-longue">
                                <table className="table-cartes min-w-full divide-y divide-gray-200">
                                    <thead className="bg-gray-50">
                                        <tr>
                                            <th className="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Date</th>
                                            <th className="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Produit</th>
                                            <th className="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Type</th>
                                            <th className="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Quantité</th>
                                            {prix && <th className="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Coût Total</th>}
                                            <th className="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Effectué par</th>
                                            <th className="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Pris par</th>
                                            <th className="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Destination</th>
                                            <th className="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Notes</th>
                                            {canAnnuler && <th className="px-6 py-3"><span className="sr-only">Actions</span></th>}
                                        </tr>
                                    </thead>
                                    <tbody className="bg-white divide-y divide-gray-200">
                                        {stockMovements.map((movement) => {
                                            const meta = MOVEMENT_LABELS[movement.movement_type] ?? { label: movement.movement_type, className: 'bg-gray-100 text-gray-700' };
                                            return (
                                                <tr key={movement.id} className={`hover:bg-gray-50 transition-colors ${movement.annulation_id ? 'opacity-60' : ''}`}>
                                                    <td className="px-6 py-4 whitespace-nowrap text-sm text-gray-500">
                                                        {new Date(movement.date).toLocaleDateString('fr-FR')}
                                                        {/* On a phone the card's title: the date and the product. */}
                                                        <span className="sm:hidden font-bold text-gray-900"> · {movement.product?.name ?? 'Produit supprimé'}</span>
                                                    </td>
                                                    <td className="px-6 py-4 whitespace-nowrap text-sm font-medium text-gray-900 max-sm:!hidden">{movement.product?.name ?? 'Produit supprimé'}</td>
                                                    <td className="px-6 py-4 whitespace-nowrap">
                                                        <span className={`text-xs font-medium px-2.5 py-1 rounded-full ${meta.className}`}>{meta.label}</span>
                                                        {movement.annulation_id && <span className="ml-1.5 text-xs font-semibold px-2 py-1 rounded-full bg-red-50 text-red-700">Annulée</span>}
                                                        {prix && movement.movement_type === 'in' && !movement.reference_type && !movement.annulation_id && !movement.facture_ligne_id && (
                                                            <span title="Aucune facture saisie ne la valorise encore : au prix de référence" className="ml-1.5 text-xs font-semibold px-2 py-1 rounded-full bg-sky-50 text-sky-700">À valoriser</span>
                                                        )}
                                                    </td>
                                                    <td className="px-6 py-4 whitespace-nowrap text-sm text-gray-500">{formatNumber(movement.quantity)} {UNIT_TYPE_LABELS[movement.product?.unit_type] || movement.product?.unit_type}</td>
                                                    {prix && <td className={`px-6 py-4 whitespace-nowrap text-sm text-gray-500 ${vide(movement.total_cost)}`}>{movement.total_cost ? formatMAD(movement.total_cost) : 'N/A'}</td>}
                                                    <td className={`px-6 py-4 whitespace-nowrap text-sm text-gray-500 ${vide(movement.performed_by?.name)}`}>{movement.performed_by?.name || 'N/A'}</td>
                                                    <td className={`px-6 py-4 whitespace-nowrap text-sm text-gray-500 ${vide(movement.reference?.employee?.full_name)}`}>{movement.reference?.employee?.full_name || 'N/A'}</td>
                                                    <td className={`px-6 py-4 whitespace-nowrap text-sm text-gray-500 ${vide(destinationOf(movement))}`}>
                                                        {destinationOf(movement) || 'N/A'}
                                                    </td>
                                                    <td className={`px-6 py-4 whitespace-nowrap text-sm text-gray-500 ${vide(observationsOf(movement, exitTypes) !== 'N/A')}`}>{observationsOf(movement, exitTypes)}</td>
                                                    {canAnnuler && (
                                                        <td className="px-6 py-4 whitespace-nowrap text-right text-sm">
                                                            {movement.movement_type === 'in' && !movement.reference_type && !movement.annulation_id && (
                                                                <button type="button" onClick={() => ouvrirAnnulation(movement)} className="text-xs font-medium text-gray-400 hover:text-red-600">
                                                                    Annuler
                                                                </button>
                                                            )}
                                                        </td>
                                                    )}
                                                </tr>
                                            );
                                        })}
                                    </tbody>
                                </table>
                            </div>
                        )}
                        <Pagination paginator={paginator} />
                    </div>
                </div>
            </div>

            <Modal show={Boolean(annulant)} onClose={() => setAnnulant(null)} maxWidth="md">
                {annulant && (
                    <form onSubmit={annuler} className="p-6">
                        <h3 className="text-lg font-black text-gray-800">Annuler cette réception ?</h3>
                        <p className="mt-2 text-sm text-gray-600">
                            {annulant.product?.name} : {formatNumber(annulant.quantity)} {UNIT_TYPE_LABELS[annulant.product?.unit_type] || annulant.product?.unit_type}
                            {' '}reçus le {new Date(annulant.date).toLocaleDateString('fr-FR')}{annulant.numero_bl ? ` (BL ${annulant.numero_bl})` : ''}{prix ? `, ${formatMAD(annulant.total_cost)}` : ''}.
                            La quantité sort du stock par un ajustement et le CUMP est recalculé sans elle. La réception reste visible, marquée « Annulée ».
                        </p>
                        <div className="mt-4">
                            <InputLabel htmlFor="motif" value="Motif *" />
                            <TextInput
                                id="motif"
                                className="mt-1 block w-full"
                                value={annulerForm.data.motif}
                                onChange={(e) => annulerForm.setData('motif', e.target.value)}
                                placeholder="Ex : quantité saisie deux fois"
                                autoFocus
                            />
                            <InputError message={annulerForm.errors.motif} className="mt-2" />
                        </div>
                        <div className="mt-6 flex justify-end gap-3">
                            <SecondaryButton type="button" onClick={() => setAnnulant(null)}>Retour</SecondaryButton>
                            <PrimaryButton disabled={annulerForm.processing} className="bg-red-600 hover:bg-red-700">Annuler la réception</PrimaryButton>
                        </div>
                    </form>
                )}
            </Modal>

            {/* RECEPTION MODAL */}
            <Modal show={isReceiving} onClose={() => setIsReceiving(false)}>
                <div className="p-8">
                    <div className="flex justify-between items-center mb-6">
                        <div className="flex items-center gap-3">
                            <div className="h-10 w-10 bg-green-100 rounded-xl flex items-center justify-center">
                                <svg className="h-6 w-6 text-green-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M8 7h12m0 0l-4-4m4 4l-4 4m0 6H4m0 0l4 4m-4-4l4-4" />
                                </svg>
                            </div>
                            <h3 className="text-xl font-black text-gray-800 uppercase tracking-tighter">Nouvelle Réception de Stock</h3>
                        </div>
                        <button onClick={() => setIsReceiving(false)} className="text-gray-400 hover:text-gray-600 transition-colors">
                            <svg className="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M6 18L18 6M6 6l12 12" />
                            </svg>
                        </button>
                    </div>

                    {products.length === 0 ? (
                        <p className="text-sm text-gray-500">
                            Aucun produit actif. <Link href={route('stock.products.index')} className="text-primary-600 hover:underline">Créez d'abord un produit</Link>.
                        </p>
                    ) : (
                        <form onSubmit={submit} className="space-y-6">
                            <div className="bg-gray-50 rounded-xl p-4">
                                <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                                    <div className="md:col-span-2">
                                        <InputLabel htmlFor="product_id" value="Produit *" />
                                        <SearchSelect
                                            id="product_id"
                                            className="mt-1 block w-full border-gray-300 focus:border-green-500 focus:ring-green-500 rounded-lg shadow-sm"
                                            value={data.product_id}
                                            onChange={(v) => setData('product_id', v)}
                                            placeholder="-- Produit --"
                                            required
                                            options={products.map((p) => ({ value: p.id, label: p.name }))}
                                        />
                                        <InputError message={errors.product_id} className="mt-2" />
                                    </div>

                                    <div>
                                        <InputLabel htmlFor="quantity" value={`Quantité reçue${selectedProduct ? ` (${UNIT_TYPE_LABELS[selectedProduct.unit_type] || selectedProduct.unit_type})` : ''} *`} />
                                        <TextInput
                                            id="quantity"
                                            type="number" inputMode="decimal"
                                            step="0.01"
                                            min="0.01"
                                            className="mt-1 block w-full"
                                            value={data.quantity}
                                            onChange={(e) => setData('quantity', e.target.value)}
                                            required
                                            autoFocus
                                        />
                                        <InputError message={errors.quantity} className="mt-2" />
                                    </div>

                                    {prix && <div>
                                        <InputLabel htmlFor="unit_cost" value="Coût Unitaire (MAD)" />
                                        <TextInput
                                            id="unit_cost"
                                            type="number" inputMode="decimal"
                                            step="0.01"
                                            min="0"
                                            className="mt-1 block w-full"
                                            value={data.unit_cost}
                                            onChange={(e) => setData('unit_cost', e.target.value)}
                                            placeholder={selectedProduct?.unit_cost ?? 'Ex: 15.50'}
                                        />
                                        <InputError message={errors.unit_cost} className="mt-2" />
                                    </div>}

                                    <div>
                                        <InputLabel htmlFor="date" value="Date de Réception *" />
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
                                        <InputLabel htmlFor="supplier_id" value="Fournisseur" />
                                        <SearchSelect
                                            id="supplier_id"
                                            className="mt-1 block w-full border-gray-300 focus:border-green-500 focus:ring-green-500 rounded-lg shadow-sm"
                                            value={data.supplier_id}
                                            onChange={(v) => setData('supplier_id', v)}
                                            placeholder="-- Aucun --"
                                            emptyLabel="— Aucun —"
                                            options={suppliers.filter((s) => s.is_active || String(s.id) === String(data.supplier_id)).map((s) => ({ value: s.id, label: s.name }))}
                                        />
                                        <InputError message={errors.supplier_id} className="mt-2" />
                                    </div>

                                    <div>
                                        <InputLabel htmlFor="numero_bl" value="N° B.L" />
                                        <TextInput
                                            id="numero_bl"
                                            type="text"
                                            className="mt-1 block w-full"
                                            value={data.numero_bl}
                                            onChange={(e) => setData('numero_bl', e.target.value)}
                                            placeholder="Optionnel"
                                        />
                                        <InputError message={errors.numero_bl} className="mt-2" />
                                    </div>

                                    <div className="md:col-span-2">
                                        <InputLabel htmlFor="notes" value="Notes" />
                                        <textarea
                                            id="notes"
                                            rows={2}
                                            className="mt-1 block w-full border-gray-300 focus:border-green-500 focus:ring-green-500 rounded-lg shadow-sm"
                                            value={data.notes}
                                            onChange={(e) => setData('notes', e.target.value)}
                                            placeholder="Optionnel"
                                        />
                                        <InputError message={errors.notes} className="mt-2" />
                                    </div>
                                </div>
                            </div>

                            <div className="flex justify-end gap-4 pt-6 border-t mt-6">
                                <SecondaryButton onClick={() => setIsReceiving(false)}>Annuler</SecondaryButton>
                                <PrimaryButton disabled={processing} className="bg-green-600 hover:bg-green-700">
                                    {processing ? 'Enregistrement...' : 'Enregistrer la Réception'}
                                </PrimaryButton>
                            </div>
                        </form>
                    )}
                </div>
            </Modal>
        </AuthenticatedLayout>
    );
}
