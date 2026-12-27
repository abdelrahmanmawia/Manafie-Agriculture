import { useState } from 'react';
import { router, useForm } from '@inertiajs/react';
import Modal from '@/Components/Modal';
import SecondaryButton from '@/Components/SecondaryButton';
import { useConfirm } from '@/Components/ConfirmDialog';

const VIDE = { name: '', comptage: 'arbres', unite_recolte: 'caisse', poids_unite_kg: '', grades: '', varietes: '', is_active: true };

/**
 * Paramètres → Cultures: the farm's crops (avocat, banane, légumes…), each with how it's counted
 * where it grows, its harvest unit and weight, its grades and its varieties.
 */
export default function CulturesTab({ farm, cultures, comptages, gradesDefaut, canWrite }) {
    const [edition, setEdition] = useState(null); // null | 'new' | culture
    const form = useForm(VIDE);
    const [confirmer, confirmDialog] = useConfirm();

    const ouvrir = (c) => {
        form.clearErrors();
        setEdition(c ?? 'new');
        form.setData(c ? {
            name: c.name, comptage: c.comptage, unite_recolte: c.unite_recolte || 'caisse',
            poids_unite_kg: c.poids_unite_kg ?? '', grades: (c.grades || []).join(', '), varietes: '', is_active: c.is_active,
        } : { ...VIDE, grades: gradesDefaut.join(', ') });
    };
    const fermer = () => setEdition(null);

    const enregistrer = (e) => {
        e.preventDefault();
        const options = { preserveScroll: true, preserveState: true, onSuccess: fermer };
        if (edition === 'new') form.post(route('farms.cultures.store', farm.id), options);
        else form.put(route('farms.cultures.update', edition.id), options);
    };

    const supprimer = async (c) => {
        if (!(await confirmer({ titre: 'Supprimer la culture', message: `Supprimer « ${c.name} » et ses variétés ? Impossible si elle est plantée ou a des récoltes.`, bouton: 'Supprimer', danger: true }))) return;
        router.delete(route('farms.cultures.destroy', c.id), { preserveScroll: true, preserveState: true });
    };
    const supprimerVariete = async (v) => {
        if (!(await confirmer({ titre: 'Supprimer la variété', message: `Supprimer la variété « ${v.name} » ? Impossible si elle est plantée ou a des récoltes.`, bouton: 'Supprimer', danger: true }))) return;
        router.delete(route('farms.varietes.destroy', v.id), { preserveScroll: true, preserveState: true });
    };

    const nonEnregistree = edition && edition !== 'new' ? edition : null;

    return (
        <div>
            <div className="flex flex-wrap items-center justify-between gap-3 mb-2">
                <h3 className="text-xl font-black text-gray-800 uppercase tracking-tighter">Cultures</h3>
                {canWrite && (
                    <button type="button" onClick={() => ouvrir(null)} data-raccourci="n" className="bg-primary-600 text-white px-4 py-2 rounded-lg font-bold text-sm hover:bg-primary-700">
                        + Nouvelle culture
                    </button>
                )}
            </div>
            <p className="text-xs text-gray-500 mb-5 max-w-3xl">
                Ce que la ferme cultive. Ce qui est planté dans chaque secteur se saisit dans l'onglet Structure ; une récolte choisit sa culture et sa variété.
            </p>

            {cultures.length === 0 ? (
                <div className="bg-gray-50 rounded-lg p-8 text-center text-gray-400 italic">Aucune culture. Ajoutez-en une pour enregistrer ce qui est planté et les récoltes.</div>
            ) : (
                <div className="grid gap-3 md:grid-cols-2">
                    {cultures.map(c => (
                        <div key={c.id} className={`border rounded-xl p-4 ${c.is_active ? 'border-gray-200 bg-white' : 'border-dashed border-gray-300 bg-gray-50'}`}>
                            <div className="flex items-start justify-between gap-2">
                                <div className="min-w-0">
                                    <div className="font-black text-gray-900">{c.name}{!c.is_active && <span className="ml-2 text-[10px] font-bold uppercase text-gray-400">inactive</span>}</div>
                                    <div className="text-xs text-gray-500 mt-0.5">
                                        {comptages[c.comptage]} · récolte en {c.unite_recolte || 'caisse'}{c.poids_unite_kg ? ` de ${Number(c.poids_unite_kg)} kg` : ''}
                                    </div>
                                </div>
                                {canWrite && (
                                    <div className="flex gap-1 shrink-0">
                                        <button type="button" onClick={() => ouvrir(c)} className="text-xs font-bold text-primary-700 hover:underline px-2 py-1">Modifier</button>
                                        <button type="button" onClick={() => supprimer(c)} title="Supprimer la culture" className="text-xs font-bold text-red-600 hover:underline px-2 py-1">Supprimer</button>
                                    </div>
                                )}
                            </div>
                            <div className="mt-3 flex flex-wrap gap-1.5">
                                {c.varietes.length === 0 && <span className="text-xs text-gray-400 italic">Aucune variété</span>}
                                {c.varietes.map(v => (
                                    <span key={v.id} className="inline-flex items-center gap-1 rounded-full bg-primary-50 text-primary-800 text-xs font-bold px-2.5 py-1">
                                        {v.name}
                                        {canWrite && <button type="button" onClick={() => supprimerVariete(v)} title={`Supprimer la variété ${v.name}`} className="text-primary-400 hover:text-red-600 leading-none">×</button>}
                                    </span>
                                ))}
                            </div>
                            {c.grades?.length > 0 && <div className="mt-2 text-[11px] text-gray-500">Grades : {c.grades.join(' · ')}</div>}
                        </div>
                    ))}
                </div>
            )}

            <Modal show={edition !== null} onClose={fermer} maxWidth="lg">
                <form onSubmit={enregistrer} className="p-6 space-y-4">
                    <h2 className="text-lg font-black text-gray-900">{nonEnregistree ? `Modifier ${nonEnregistree.name}` : 'Nouvelle culture'}</h2>
                    <div>
                        <label htmlFor="culture_name" className="block text-xs font-black uppercase text-gray-500 mb-1">Nom *</label>
                        <input id="culture_name" type="text" required className="w-full rounded-lg border-gray-300 text-sm" placeholder="Ex : Banane, Légumes, Palmier dattier"
                            value={form.data.name} onChange={e => form.setData('name', e.target.value)} />
                        {form.errors.name && <div className="text-red-500 text-xs mt-1">{form.errors.name}</div>}
                    </div>
                    <div>
                        <label htmlFor="culture_comptage" className="block text-xs font-black uppercase text-gray-500 mb-1">Se compte en</label>
                        <select id="culture_comptage" className="w-full rounded-lg border-gray-300 text-sm" value={form.data.comptage} onChange={e => form.setData('comptage', e.target.value)}>
                            {Object.entries(comptages).map(([k, l]) => <option key={k} value={k}>{l}</option>)}
                        </select>
                        <p className="text-[10px] text-gray-400 mt-1">Les arbres et les pieds s'ajoutent au nombre d'arbres du secteur (rapports « par arbre ») ; une culture à la surface (légumes) non.</p>
                    </div>
                    <div className="grid grid-cols-2 gap-3">
                        <div>
                            <label htmlFor="culture_unite" className="block text-xs font-black uppercase text-gray-500 mb-1">Unité de récolte</label>
                            <input id="culture_unite" type="text" className="w-full rounded-lg border-gray-300 text-sm" placeholder="caisse, régime, kg…"
                                value={form.data.unite_recolte} onChange={e => form.setData('unite_recolte', e.target.value)} />
                        </div>
                        <div>
                            <label htmlFor="culture_poids" className="block text-xs font-black uppercase text-gray-500 mb-1">Poids d'une unité (kg)</label>
                            <input id="culture_poids" type="number" inputMode="decimal" step="0.01" min="0" className="w-full rounded-lg border-gray-300 text-sm"
                                placeholder={String(farm.box_weight_kg || 50)} value={form.data.poids_unite_kg} onChange={e => form.setData('poids_unite_kg', e.target.value)} />
                            {form.errors.poids_unite_kg && <div className="text-red-500 text-xs mt-1">{form.errors.poids_unite_kg}</div>}
                        </div>
                    </div>
                    <div>
                        <label htmlFor="culture_varietes" className="block text-xs font-black uppercase text-gray-500 mb-1">{nonEnregistree ? 'Ajouter des variétés' : 'Variétés'}</label>
                        <input id="culture_varietes" type="text" className="w-full rounded-lg border-gray-300 text-sm" placeholder="Séparées par des virgules : Grande Naine, Williams"
                            value={form.data.varietes} onChange={e => form.setData('varietes', e.target.value)} />
                        {nonEnregistree?.varietes?.length > 0 && <p className="text-[10px] text-gray-400 mt-1">Déjà : {nonEnregistree.varietes.map(v => v.name).join(', ')} (× sur la carte pour en retirer une)</p>}
                    </div>
                    <div>
                        <label htmlFor="culture_grades" className="block text-xs font-black uppercase text-gray-500 mb-1">Grades</label>
                        <input id="culture_grades" type="text" className="w-full rounded-lg border-gray-300 text-sm"
                            value={form.data.grades} onChange={e => form.setData('grades', e.target.value)} />
                        <p className="text-[10px] text-gray-400 mt-1">Séparés par des virgules ; proposés à la saisie d'une récolte.</p>
                    </div>
                    {nonEnregistree && (
                        <label className="flex items-center gap-2 text-sm text-gray-700">
                            <input type="checkbox" className="rounded border-gray-300" checked={form.data.is_active} onChange={e => form.setData('is_active', e.target.checked)} />
                            Active (proposée à la saisie des récoltes et des plantations)
                        </label>
                    )}
                    <div className="flex justify-end gap-3 pt-2">
                        <SecondaryButton type="button" onClick={fermer}>Annuler</SecondaryButton>
                        <button type="submit" disabled={form.processing} className="bg-primary-600 text-white px-5 py-2 rounded-lg font-bold text-sm hover:bg-primary-700">Enregistrer</button>
                    </div>
                </form>
            </Modal>
            {confirmDialog}
        </div>
    );
}
