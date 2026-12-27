import { useState } from 'react';
import { router, useForm } from '@inertiajs/react';
import { useConfirm } from '@/Components/ConfirmDialog';

const VIDE = { parcelle_id: '', culture_id: '', variete_id: '', nombre: '', surface_ha: '', annee_plantation: '' };
const nf = (n) => Number(n || 0).toLocaleString('fr-FR');

/**
 * What grows on a secteur (Paramètres → Structure): one line per culture/variety, on the whole
 * secteur or one of its parcelles. The secteur's and parcelles' tree counts follow from it.
 */
export default function PlantationsSecteur({ sector, parcelles, cultures, canWrite }) {
    const plantations = sector.plantations || [];
    const [edition, setEdition] = useState(null); // null | 'new' | plantation
    const form = useForm(VIDE);
    const [confirmer, confirmDialog] = useConfirm();

    const cultureDe = (id) => cultures.find(c => c.id === Number(id));
    const culture = cultureDe(form.data.culture_id);
    const actives = cultures.filter(c => c.is_active || c.id === Number(form.data.culture_id));

    const ouvrir = (p) => {
        form.clearErrors();
        setEdition(p ?? 'new');
        form.setData(p ? {
            parcelle_id: p.parcelle_id ?? '', culture_id: p.culture_id, variete_id: p.variete_id ?? '',
            nombre: p.nombre ?? '', surface_ha: p.surface_ha ?? '', annee_plantation: p.annee_plantation ?? '',
        } : { ...VIDE, culture_id: actives[0]?.id ?? '' });
    };
    const enregistrer = (e) => {
        e.preventDefault();
        const options = { preserveScroll: true, preserveState: true, onSuccess: () => setEdition(null) };
        if (edition === 'new') form.post(route('farms.plantations.store', sector.id), options);
        else form.put(route('farms.plantations.update', edition.id), options);
    };
    const retirer = async (p) => {
        if (!(await confirmer({ titre: 'Retirer la plantation', message: 'Retirer cette ligne de ce qui est planté ?', bouton: 'Retirer', danger: true }))) return;
        router.delete(route('farms.plantations.destroy', p.id), { preserveScroll: true, preserveState: true });
    };

    const libelle = (p) => {
        const c = cultureDe(p.culture_id);
        const v = c?.varietes.find(x => x.id === p.variete_id);
        // One culture on the farm: its name adds nothing to each line.
        if (v && cultures.length === 1) return v.name;
        return `${c?.name ?? '?'}${v ? ` · ${v.name}` : ''}`;
    };
    const quantite = (p) => {
        const c = cultureDe(p.culture_id);
        const parts = [];
        if (p.nombre) parts.push(`${nf(p.nombre)} ${c?.comptage === 'pieds' ? 'pied' : 'arbre'}${p.nombre > 1 ? 's' : ''}`);
        if (p.surface_ha) parts.push(`${Number(p.surface_ha)} ha`);
        if (p.annee_plantation) parts.push(`planté ${p.annee_plantation}`);
        return parts.join(' · ');
    };
    const groupes = [
        { id: null, nom: 'Secteur entier' },
        ...parcelles.map(p => ({ id: p.id, nom: p.name })),
    ].map(g => ({ ...g, lignes: plantations.filter(p => (p.parcelle_id ?? null) === g.id) })).filter(g => g.lignes.length > 0);

    return (
        <div className="mb-3 rounded-lg border border-emerald-200 bg-emerald-50/50 p-3">
            <div className="flex items-center justify-between gap-2 mb-2">
                <h5 className="text-xs font-bold text-emerald-900">Ce qui est planté</h5>
                {canWrite && edition === null && cultures.length > 0 && (
                    <button type="button" onClick={() => ouvrir(null)} className="text-xs font-bold text-emerald-700 hover:underline">+ Ajouter</button>
                )}
            </div>
            {cultures.length === 0 && <p className="text-xs text-gray-500 italic">Ajoutez d'abord une culture (onglet Cultures).</p>}
            {cultures.length > 0 && groupes.length === 0 && edition === null && <p className="text-xs text-gray-400 italic">Rien de saisi.</p>}
            <div className="space-y-1.5">
                {groupes.map(g => (
                    <div key={g.id ?? 'secteur'} className="flex flex-wrap items-baseline gap-x-2 gap-y-1 text-xs">
                        <span className="w-24 shrink-0 text-[10px] font-black uppercase text-emerald-700 tracking-wide">{g.nom}</span>
                        {g.lignes.map(p => (
                            <span key={p.id} className={`inline-flex items-center gap-1 rounded-full border px-2 py-0.5 ${edition?.id === p.id ? 'border-emerald-500 bg-emerald-100' : 'border-emerald-200 bg-white'}`}>
                                {canWrite ? (
                                    <button type="button" onClick={() => ouvrir(p)} title="Modifier" className="text-left">
                                        <span className="font-bold text-gray-800">{libelle(p)}</span> <span className="text-gray-500">{quantite(p)}</span>
                                    </button>
                                ) : (
                                    <span><span className="font-bold text-gray-800">{libelle(p)}</span> <span className="text-gray-500">{quantite(p)}</span></span>
                                )}
                                {canWrite && <button type="button" onClick={() => retirer(p)} title="Supprimer la plantation" className="text-gray-400 hover:text-red-600 leading-none px-0.5 max-sm:px-2 max-sm:py-1 max-sm:-my-1">×</button>}
                            </span>
                        ))}
                    </div>
                ))}
            </div>
            {canWrite && groupes.length > 0 && edition === null && <p className="mt-2 text-[10px] text-gray-400">Cliquez une ligne pour la modifier.</p>}

            {edition !== null && (
                <form onSubmit={enregistrer} className="mt-3 grid grid-cols-2 sm:grid-cols-3 gap-2 border-t border-emerald-200 pt-3">
                    <select aria-label="Culture" className="rounded-lg border-gray-300 text-xs" value={form.data.culture_id} required
                        onChange={e => form.setData(d => ({ ...d, culture_id: e.target.value, variete_id: '' }))}>
                        {actives.map(c => <option key={c.id} value={c.id}>{c.name}</option>)}
                    </select>
                    <select aria-label="Variété" className="rounded-lg border-gray-300 text-xs" value={form.data.variete_id}
                        onChange={e => form.setData('variete_id', e.target.value)} disabled={!culture?.varietes.length}>
                        <option value="">{culture?.varietes.length ? 'Variété : non précisée' : 'Aucune variété'}</option>
                        {culture?.varietes.map(v => <option key={v.id} value={v.id}>{v.name}</option>)}
                    </select>
                    <select aria-label="Parcelle" className="rounded-lg border-gray-300 text-xs" value={form.data.parcelle_id} onChange={e => form.setData('parcelle_id', e.target.value)}>
                        <option value="">Tout le secteur</option>
                        {parcelles.map(p => <option key={p.id} value={p.id}>{p.name}</option>)}
                    </select>
                    {culture?.comptage !== 'surface' && (
                        <input type="number" inputMode="numeric" min="1" required aria-label="Nombre" className="rounded-lg border-gray-300 text-xs"
                            placeholder={culture?.comptage === 'pieds' ? 'Nombre de pieds' : "Nombre d'arbres"} value={form.data.nombre} onChange={e => form.setData('nombre', e.target.value)} />
                    )}
                    <input type="number" inputMode="decimal" step="0.0001" min="0" required={culture?.comptage === 'surface'} aria-label="Surface (ha)" className="rounded-lg border-gray-300 text-xs"
                        placeholder={culture?.comptage === 'surface' ? 'Surface (ha) *' : 'Surface (ha)'} value={form.data.surface_ha} onChange={e => form.setData('surface_ha', e.target.value)} />
                    <input type="number" inputMode="numeric" min="1900" aria-label="Année de plantation" className="rounded-lg border-gray-300 text-xs"
                        placeholder="Année de plantation" value={form.data.annee_plantation} onChange={e => form.setData('annee_plantation', e.target.value)} />
                    {Object.keys(form.errors).length > 0 && <div className="col-span-full text-red-500 text-[10px]">{Object.values(form.errors).join(' ')}</div>}
                    <div className="col-span-full flex justify-end gap-2">
                        <button type="button" onClick={() => setEdition(null)} className="text-xs font-bold text-gray-500 px-3 py-1.5">Annuler</button>
                        <button type="submit" disabled={form.processing} className="bg-emerald-600 hover:bg-emerald-700 text-white px-3 py-1.5 rounded-lg font-bold text-xs">Enregistrer</button>
                    </div>
                </form>
            )}
            {confirmDialog}
        </div>
    );
}
