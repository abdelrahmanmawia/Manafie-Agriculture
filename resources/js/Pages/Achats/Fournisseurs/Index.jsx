import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, useForm, router } from '@inertiajs/react';
import { useState } from 'react';
import Modal from '@/Components/Modal';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import DangerButton from '@/Components/DangerButton';
import TextInput from '@/Components/TextInput';
import InputLabel from '@/Components/InputLabel';
import InputError from '@/Components/InputError';
import { peutSaisir } from '@/utils/acces';

// The farm's one supplier list, kept by the responsable d'achat (Achats saisie): picked on a
// réception by the magasinier (who reads it here) and on a bill. Each with its bills and réceptions.
export default function Index({ auth, suppliers, voitFactures = false }) {
    const [searchTerm, setSearchTerm] = useState('');
    const [isCreating, setIsCreating] = useState(false);
    const [renamingSupplier, setRenamingSupplier] = useState(null);
    const [confirmingDeleteId, setConfirmingDeleteId] = useState(null);

    const createForm = useForm({ name: '' });
    const renameForm = useForm({ name: '' });
    const deleteForm = useForm();

    const filtered = suppliers.filter((s) => s.name.toLowerCase().includes(searchTerm.toLowerCase()));

    const submitCreate = (e) => {
        e.preventDefault();
        createForm.post(route('achats.fournisseurs.store'), {
            preserveScroll: true,
            onSuccess: () => { createForm.reset(); setIsCreating(false); },
        });
    };

    const startRename = (supplier) => {
        renameForm.clearErrors();
        renameForm.setData({ name: supplier.name });
        setRenamingSupplier(supplier);
    };

    const submitRename = (e) => {
        e.preventDefault();
        renameForm.put(route('achats.fournisseurs.update', renamingSupplier.id), {
            preserveScroll: true,
            onSuccess: () => setRenamingSupplier(null),
        });
    };

    const toggleActive = (supplier) => {
        router.put(route('achats.fournisseurs.update', supplier.id), {
            is_active: !supplier.is_active,
        }, { preserveScroll: true });
    };

    const confirmDelete = (supplierId) => {
        deleteForm.delete(route('achats.fournisseurs.destroy', supplierId), {
            preserveScroll: true,
            onSuccess: () => setConfirmingDeleteId(null),
        });
    };

    return (
        <AuthenticatedLayout
            user={auth.user}
            header={
                <div className="flex flex-wrap justify-between items-center gap-4">
                    <div>
                        <h2 className="font-bold text-lg sm:text-2xl text-gray-900 tracking-tight leading-tight">Fournisseurs</h2>
                        <p className="hidden sm:block text-sm text-gray-500 mt-1">Une seule liste pour les factures et les réceptions de stock</p>
                    </div>
                    {peutSaisir(auth.user, 'achats') && (
                        <button data-raccourci="n"
                            onClick={() => { createForm.reset(); createForm.clearErrors(); setIsCreating(true); }}
                            className="bg-primary-600 hover:bg-primary-700 text-white px-3 py-2.5 sm:px-6 sm:py-3 rounded-xl font-black uppercase tracking-wider sm:tracking-widest text-xs sm:text-sm shadow-md transition-all flex items-center gap-2"
                        >
                            <svg className="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M12 6v6m0 0v6m0-6h6m-6 0H6" />
                            </svg>
                            Nouveau Fournisseur
                        </button>
                    )}
                </div>
            }
        >
            <Head title="Fournisseurs" />

            <div className="py-4 sm:py-8">
                <div className="max-w-5xl mx-auto sm:px-6 lg:px-8 space-y-4 sm:space-y-6">
                    <div className="bg-white shadow-sm sm:rounded-2xl border border-gray-100 p-3 sm:p-6">
                        <label className="hidden sm:block text-sm font-medium text-gray-700 mb-2">Rechercher</label>
                        <div className="relative max-w-md">
                            <input
                                type="text"
                                placeholder="Rechercher un fournisseur..."
                                value={searchTerm}
                                onChange={(e) => setSearchTerm(e.target.value)}
                                className="w-full pl-10 pr-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-primary-500 focus:border-primary-500"
                            />
                            <svg className="absolute left-3 top-2.5 h-5 w-5 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                            </svg>
                        </div>
                    </div>

                    <div className="bg-white shadow-sm sm:rounded-2xl border border-gray-100 overflow-hidden">
                        <div className="px-4 py-3 sm:p-6 border-b border-gray-100 flex justify-between items-center">
                            <h3 className="text-sm sm:text-lg font-black text-gray-800 uppercase tracking-tighter">Liste des Fournisseurs</h3>
                            <span className="text-sm text-gray-500">{filtered.length} fournisseur(s)</span>
                        </div>

                        {filtered.length === 0 ? (
                            <p className="px-6 py-16 text-center text-gray-500 italic">Aucun fournisseur trouvé.</p>
                        ) : (
                            <div className="overflow-x-auto liste-longue"><table className="table-cartes w-full text-sm">
                                <thead>
                                    <tr className="text-left text-gray-500 uppercase text-xs tracking-wider bg-gray-50">
                                        <th className="px-6 py-3 font-semibold">Nom</th>
                                        <th className="px-6 py-3 font-semibold text-right">Réceptions</th>
                                        {voitFactures && <th className="px-6 py-3 font-semibold text-right">Factures</th>}
                                        {voitFactures && <th className="px-6 py-3 font-semibold text-right">Total facturé</th>}
                                        <th className="px-6 py-3 font-semibold text-center">Statut</th>
                                        <th className="px-6 py-3 font-semibold text-right">Actions</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-gray-100">
                                    {filtered.map((supplier) => {
                                        const total = Number(supplier.factures_sum_montant_ttc) > 0
                                            ? `${Number(supplier.factures_sum_montant_ttc).toLocaleString('fr-FR', { minimumFractionDigits: 2, maximumFractionDigits: 2 })} DH`
                                            : null;
                                        const statut = (
                                            <button
                                                type="button"
                                                onClick={() => toggleActive(supplier)}
                                                disabled={!peutSaisir(auth.user, 'achats')}
                                                className={`text-[10px] font-black uppercase px-2 py-1 rounded ${supplier.is_active ? 'bg-green-100 text-green-700' : 'bg-gray-200 text-gray-600'}`}
                                            >
                                                {supplier.is_active ? 'Actif' : 'Inactif'}
                                            </button>
                                        );
                                        const resume = [
                                            supplier.receptions_count ? `${supplier.receptions_count} réception(s)` : null,
                                            voitFactures && supplier.factures_count ? `${supplier.factures_count} facture(s)` : null,
                                            voitFactures ? total : null,
                                        ].filter(Boolean).join(' · ');
                                        return (
                                        <tr key={supplier.id} className={supplier.is_active ? '' : 'opacity-60 bg-gray-50'}>
                                            <td className="px-6 py-4 font-medium text-gray-800">
                                                <div className="flex items-center justify-between gap-2">
                                                    <span>{supplier.name}</span>
                                                    <span className="sm:hidden shrink-0">{statut}</span>
                                                </div>
                                                <div className="sm:hidden mt-0.5 text-xs font-normal text-gray-500">{resume || 'Aucune réception ni facture'}</div>
                                            </td>
                                            <td className="px-6 py-4 text-right text-gray-600 max-sm:!hidden">{supplier.receptions_count || '—'}</td>
                                            {voitFactures && <td className="px-6 py-4 text-right text-gray-600 max-sm:!hidden">{supplier.factures_count || '—'}</td>}
                                            {voitFactures && <td className="px-6 py-4 text-right font-semibold text-gray-800 whitespace-nowrap max-sm:!hidden">{total || '—'}</td>}
                                            <td className="px-6 py-4 text-center max-sm:!hidden">{statut}</td>
                                            <td className="px-6 py-4">
                                                <div className="flex items-center justify-end gap-3 max-sm:gap-6 max-sm:[&_svg]:w-5 max-sm:[&_svg]:h-5">
                                                    <Link href={route('achats.fournisseurs.show', supplier.id)} className="text-gray-400 hover:text-gray-700 transition-colors" title="Voir">
                                                        <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                            <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
                                                            <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z" />
                                                        </svg>
                                                    </Link>
                                                    {peutSaisir(auth.user, 'achats') && (
                                                        <>
                                                            <button type="button" onClick={() => startRename(supplier)} className="text-gray-400 hover:text-gray-700 transition-colors" title="Renommer">
                                                                <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z" />
                                                                </svg>
                                                            </button>
                                                            {confirmingDeleteId === supplier.id ? (
                                                                <div className="flex items-center gap-2">
                                                                    <span className="text-xs text-gray-500">Supprimer ?</span>
                                                                    <DangerButton type="button" disabled={deleteForm.processing} onClick={() => confirmDelete(supplier.id)}>Oui</DangerButton>
                                                                    <SecondaryButton type="button" onClick={() => { setConfirmingDeleteId(null); deleteForm.clearErrors(); }}>Non</SecondaryButton>
                                                                </div>
                                                            ) : (
                                                                <button type="button" onClick={() => setConfirmingDeleteId(supplier.id)} className="text-gray-400 hover:text-red-600 transition-colors" title="Supprimer">
                                                                    <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                                                                    </svg>
                                                                </button>
                                                            )}
                                                        </>
                                                    )}
                                                </div>
                                                {confirmingDeleteId === supplier.id && (
                                                    <InputError message={deleteForm.errors.supplier} className="mt-2 text-right" />
                                                )}
                                            </td>
                                        </tr>
                                        );
                                    })}
                                </tbody>
                            </table></div>
                        )}
                    </div>
                </div>
            </div>

            {/* Create modal */}
            <Modal show={isCreating} onClose={() => setIsCreating(false)}>
                <form onSubmit={submitCreate} className="p-4 sm:p-8">
                    <h3 className="text-xl font-black text-gray-800 uppercase tracking-tighter mb-6">Nouveau Fournisseur</h3>
                    <InputLabel htmlFor="new_supplier_name" value="Nom" />
                    <TextInput
                        id="new_supplier_name"
                        className="block w-full mt-1"
                        value={createForm.data.name}
                        onChange={(e) => createForm.setData('name', e.target.value)}
                        placeholder="Ex: GDIRAGRI Sarl"
                        required
                        autoFocus
                    />
                    <InputError message={createForm.errors.name} className="mt-2" />
                    <div className="flex justify-end gap-3 mt-6">
                        <SecondaryButton type="button" onClick={() => setIsCreating(false)}>Annuler</SecondaryButton>
                        <PrimaryButton disabled={createForm.processing}>Ajouter</PrimaryButton>
                    </div>
                </form>
            </Modal>

            {/* Rename modal */}
            <Modal show={renamingSupplier !== null} onClose={() => setRenamingSupplier(null)}>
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
                        <SecondaryButton type="button" onClick={() => setRenamingSupplier(null)}>Annuler</SecondaryButton>
                        <PrimaryButton disabled={renameForm.processing}>Enregistrer</PrimaryButton>
                    </div>
                </form>
            </Modal>
        </AuthenticatedLayout>
    );
}
