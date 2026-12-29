import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, router, useForm, usePage } from '@inertiajs/react';
import { useEffect, useMemo, useState } from 'react';
import Modal from '@/Components/Modal';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import DangerButton from '@/Components/DangerButton';
import Pagination from '@/Components/Pagination';
import { useConfirm } from '@/Components/ConfirmDialog';
import { formatNumber } from '@/Helpers/formatNumber';
import { UNIT_TYPE_LABELS } from '@/utils/stockLabels';
import { peutSaisir, voitPrix } from '@/utils/acces';
import useListFilters from '@/utils/useListFilters';

import { dateFr } from '@/utils/date';
import { formatMAD as dh } from '@/utils/number';
import SearchSelect from '@/Components/SearchSelect';
import { ELEMENTS } from '@/Components/EngraisFields';
const today = () => new Date().toISOString().slice(0, 10);
const unite = (u) => UNIT_TYPE_LABELS[u] || u || '';
const STATUT_CLASSES = { prevu: 'bg-amber-100 text-amber-800', execute: 'bg-green-100 text-green-800', annule: 'bg-gray-200 text-gray-600' };
const TYPE_CLASSES = { fertigation: 'bg-sky-50 text-sky-700', foliaire: 'bg-lime-50 text-lime-700', phyto: 'bg-red-50 text-red-700', epandage: 'bg-amber-50 text-amber-800' };

const champ = 'w-full rounded-lg border-gray-300 text-sm';
const Label = ({ htmlFor, children }) => <label htmlFor={htmlFor} className="block text-sm font-bold text-gray-700 mb-1">{children}</label>;
const Err = ({ children }) => (children ? <div className="text-red-600 text-xs mt-1">{children}</div> : null);

// Same rule as OrdreTraitementService::quantite().
const quantite = (dose, doseUnite, surface, bouillie) => {
    const d = Number(dose) || 0;
    const q = doseUnite === 'ha' ? d * surface : doseUnite === 'hl' ? d * (Number(bouillie) || 0) * surface / 100 : d;
    return Math.round(q * 100) / 100;
};

// Same rule as CompositionEngraisService::poidsKg(): kg, tonnes, or litres × density.
const poidsKg = (p, q) => (p.unit_type === 'kg' ? q : p.unit_type === 'tonnes' ? q * 1000 : p.unit_type === 'liters' && p.densite > 0 ? q * p.densite : null);

/** kg/ha of each element the order's engrais bring, and the engrais that can't be counted. */
const unitesPrevues = (lignes, produit, surface, bouillie) => {
    const kg = {};
    const manquants = [];
    for (const l of lignes) {
        const p = produit(l.product_id);
        if (!p?.is_engrais || !(Number(l.dose) > 0) || !(surface > 0)) continue;
        const poids = poidsKg(p, quantite(l.dose, l.dose_unite, surface, bouillie));
        const composition = p.composition ?? {};
        if (poids === null || !Object.keys(composition).length) { manquants.push(p.name); continue; }
        for (const [code, pct] of Object.entries(composition)) kg[code] = (kg[code] ?? 0) + poids * pct / 100 / surface;
    }
    return { elements: ELEMENTS.filter(([code]) => kg[code] > 0).map(([code, label]) => [label, kg[code]]), manquants };
};

const LIGNE_VIDE = { product_id: '', dose: '', dose_unite: 'ha', dar_jours: '' };

// The dose unit as the narrow select shows it (unites has the full label).
const UNITE_COURTE = { ha: '/ ha', hl: '/ hl bouillie', total: 'au total' };

// Phyto and engrais first: an order rarely takes anything else.
const GROUPES = [
    ['Phytosanitaires', (p) => p.is_phyto],
    ['Engrais', (p) => p.is_engrais],
    ['Autres produits', (p) => !p.is_phyto && !p.is_engrais],
];

/** Writing or changing an order: where, what, how much per ha; the quantities follow. */
function OrdreForm({ show, onClose, ordre, blocs, sectors, products, employees, types, unites }) {
    const { data, setData, post, put, processing, errors, clearErrors } = useForm({
        type: 'fertigation', date_prevue: today(), bloc_id: '', secteurs: [], surface_ha: '',
        cible: '', stade: '', methode: '', bouillie_l_ha: '', operateur_id: '', observations: '', produits: [{ ...LIGNE_VIDE }],
    });

    useEffect(() => {
        if (!show) return;
        clearErrors();
        setData(ordre ? {
            type: ordre.type, date_prevue: ordre.date_prevue, bloc_id: ordre.bloc_id, secteurs: ordre.secteur_ids,
            surface_ha: String(ordre.surface_ha), cible: ordre.cible || '', stade: ordre.stade || '', methode: ordre.methode || '',
            bouillie_l_ha: ordre.bouillie_l_ha ?? '', operateur_id: ordre.operateur_id || '', observations: ordre.observations || '',
            produits: ordre.produits.map((l) => ({ product_id: l.product_id, dose: l.dose, dose_unite: l.dose_unite, dar_jours: l.dar_jours ?? '' })),
        } : {
            type: 'fertigation', date_prevue: today(), bloc_id: blocs[0]?.id || '', secteurs: [], surface_ha: '',
            cible: '', stade: '', methode: '', bouillie_l_ha: '', operateur_id: '', observations: '', produits: [{ ...LIGNE_VIDE }],
        });
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [show, ordre?.id]);

    const secteursBloc = sectors.filter((s) => String(s.bloc_id) === String(data.bloc_id));
    const bloc = blocs.find((b) => String(b.id) === String(data.bloc_id));
    // The secteurs ticked, or the whole bloc.
    const surfaceAuto = data.secteurs.length
        ? secteursBloc.filter((s) => data.secteurs.includes(s.id)).reduce((t, s) => t + Number(s.area_ha || 0), 0)
        : Number(bloc?.area_ha || 0);
    const surface = Number(data.surface_ha) || surfaceAuto;
    const pulverise = ['phyto', 'foliaire'].includes(data.type);
    const produit = (id) => products.find((p) => String(p.id) === String(id));

    const setLigne = (i, champs) => setData('produits', data.produits.map((l, j) => (j === i ? { ...l, ...champs } : l)));
    const toggleSecteur = (id) => setData((d) => ({ ...d, surface_ha: '', secteurs: d.secteurs.includes(id) ? d.secteurs.filter((s) => s !== id) : [...d.secteurs, id] }));

    // The estimate only for whoever sees prices (the CUMP isn't sent to the others: MasquerPrix).
    const prix = voitPrix(usePage().props.auth.user);
    const cout = data.produits.reduce((t, l) => {
        const p = produit(l.product_id);
        return t + (p ? quantite(l.dose, l.dose_unite, surface, data.bouillie_l_ha) * (p.cump ?? 0) : 0);
    }, 0);

    const submit = (e) => {
        e.preventDefault();
        const options = { preserveScroll: true, preserveState: 'errors', onSuccess: onClose };
        ordre ? put(route('technique.traitements.update', ordre.id), options) : post(route('technique.traitements.store'), options);
    };

    return (
        <Modal show={show} onClose={onClose} maxWidth="3xl">
            <form onSubmit={submit} className="p-6 space-y-5">
                <h3 className="text-lg font-black text-gray-900">{ordre ? `Modifier ${ordre.numero}` : 'Nouvel ordre de traitement'}</h3>

                <div className="grid grid-cols-1 sm:grid-cols-3 gap-4">
                    <div>
                        <Label htmlFor="ot_type">Type</Label>
                        <select id="ot_type" className={champ} value={data.type} onChange={(e) => setData('type', e.target.value)}>
                            {Object.entries(types).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
                        </select>
                        <Err>{errors.type}</Err>
                    </div>
                    <div>
                        <Label htmlFor="ot_date">Date prévue</Label>
                        <input id="ot_date" type="date" className={champ} value={data.date_prevue} onChange={(e) => setData('date_prevue', e.target.value)} />
                        <Err>{errors.date_prevue}</Err>
                    </div>
                    <div>
                        <Label htmlFor="ot_operateur">Opérateur (optionnel)</Label>
                        <SearchSelect
                            id="ot_operateur"
                            className={champ}
                            value={data.operateur_id}
                            onChange={(v) => setData('operateur_id', v)}
                            placeholder="— Aucun —"
                            emptyLabel="— Aucun —"
                            options={employees.map((e) => ({ value: e.id, label: e.full_name }))}
                        />
                    </div>
                </div>

                <div className="rounded-xl border border-gray-200 p-4 space-y-3">
                    <div className="grid grid-cols-1 sm:grid-cols-3 gap-4">
                        <div>
                            <Label htmlFor="ot_bloc">Bloc</Label>
                            <select id="ot_bloc" className={champ} value={data.bloc_id} onChange={(e) => setData((d) => ({ ...d, bloc_id: e.target.value, secteurs: [], surface_ha: '' }))}>
                                {blocs.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
                            </select>
                            <Err>{errors.bloc_id}</Err>
                        </div>
                        <div className="sm:col-span-2">
                            <span className="block text-sm font-bold text-gray-700 mb-1">Secteurs <span className="font-normal text-gray-500">(aucun coché = tout le bloc)</span></span>
                            <div className="flex flex-wrap gap-2">
                                {secteursBloc.map((s) => (
                                    <label key={s.id} className={`px-2.5 py-1 rounded-lg border text-xs font-semibold cursor-pointer ${data.secteurs.includes(s.id) ? 'bg-primary-600 border-primary-600 text-white' : 'border-gray-200 text-gray-700 hover:bg-gray-50'}`}>
                                        <input type="checkbox" className="sr-only" checked={data.secteurs.includes(s.id)} onChange={() => toggleSecteur(s.id)} />
                                        {s.name} · {formatNumber(s.area_ha)} ha
                                    </label>
                                ))}
                                {secteursBloc.length === 0 && <span className="text-xs text-gray-500">Ce bloc n'a pas de secteurs.</span>}
                            </div>
                            <Err>{errors.secteurs}</Err>
                        </div>
                    </div>
                    <div className="grid grid-cols-1 sm:grid-cols-3 gap-4">
                        <div>
                            <Label htmlFor="ot_surface">Surface à traiter (ha)</Label>
                            <input id="ot_surface" type="number" inputMode="decimal" step="0.01" min="0" className={champ} value={data.surface_ha} placeholder={formatNumber(surfaceAuto)} onChange={(e) => setData('surface_ha', e.target.value)} />
                            <p className="text-[11px] text-gray-500 mt-1">Vide : {formatNumber(surfaceAuto)} ha, la surface {data.secteurs.length ? 'des secteurs cochés' : 'du bloc'}.</p>
                            <Err>{errors.surface_ha}</Err>
                        </div>
                        {pulverise && (
                            <div>
                                <Label htmlFor="ot_bouillie">Bouillie (L/ha)</Label>
                                <input id="ot_bouillie" type="number" inputMode="numeric" step="1" min="0" className={champ} value={data.bouillie_l_ha} onChange={(e) => setData('bouillie_l_ha', e.target.value)} />
                                {Number(data.bouillie_l_ha) > 0 && <p className="text-[11px] text-gray-500 mt-1">{formatNumber(Number(data.bouillie_l_ha) * surface, 0)} L au total</p>}
                                <Err>{errors.bouillie_l_ha}</Err>
                            </div>
                        )}
                        {data.type === 'phyto' && (
                            <div>
                                <Label htmlFor="ot_methode">Méthode</Label>
                                <input id="ot_methode" list="ot_methodes" className={champ} value={data.methode} onChange={(e) => setData('methode', e.target.value)} placeholder="Pulvérisation, injection…" />
                                <datalist id="ot_methodes">
                                    {['Pulvérisation', 'Atomiseur', 'Injection', 'Goutte-à-goutte', 'Poudrage', 'Badigeonnage'].map((m) => <option key={m} value={m} />)}
                                </datalist>
                            </div>
                        )}
                    </div>
                    {data.type === 'phyto' && (
                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                            <div>
                                <Label htmlFor="ot_cible">Cible (maladie, ravageur, adventices)</Label>
                                <input id="ot_cible" className={champ} value={data.cible} onChange={(e) => setData('cible', e.target.value)} />
                            </div>
                            <div>
                                <Label htmlFor="ot_stade">Stade de la culture</Label>
                                <input id="ot_stade" className={champ} value={data.stade} onChange={(e) => setData('stade', e.target.value)} placeholder="Floraison, nouaison…" />
                            </div>
                        </div>
                    )}
                </div>

                <div>
                    <div className="flex items-center justify-between mb-2">
                        <span className="text-sm font-bold text-gray-700">Produits</span>
                        <button type="button" onClick={() => setData('produits', [...data.produits, { ...LIGNE_VIDE }])} className="text-xs font-bold text-primary-600 hover:text-primary-800">+ Ajouter un produit</button>
                    </div>
                    <Err>{errors.produits}</Err>
                    <div className="space-y-2">
                        {data.produits.map((l, i) => {
                            const p = produit(l.product_id);
                            const q = quantite(l.dose, l.dose_unite, surface, data.bouillie_l_ha);
                            return (
                                <div key={i} className="rounded-xl bg-gray-50 p-3">
                                    <div className="grid grid-cols-12 gap-2 items-start">
                                        <div className="col-span-12 sm:col-span-4">
                                            <select aria-label="Produit" className={champ} value={l.product_id} onChange={(e) => {
                                                const np = produit(e.target.value);
                                                setLigne(i, { product_id: e.target.value, dar_jours: np?.dar_jours ?? '' });
                                            }}>
                                                <option value="">— Produit —</option>
                                                {GROUPES.map(([label, garde]) => {
                                                    const liste = products.filter(garde);
                                                    return liste.length > 0 && (
                                                        <optgroup key={label} label={label}>
                                                            {liste.map((pr) => <option key={pr.id} value={pr.id}>{pr.name}{pr.stock > 0 ? '' : ' (stock 0)'}</option>)}
                                                        </optgroup>
                                                    );
                                                })}
                                            </select>
                                            <Err>{errors[`produits.${i}.product_id`]}</Err>
                                            {p?.matiere_active && <p className="text-[11px] text-gray-500 mt-1">M.A. : {p.matiere_active}</p>}
                                        </div>
                                        <div className="col-span-5 sm:col-span-2">
                                            <input aria-label="Dose" type="number" inputMode="decimal" step="0.001" min="0" className={champ} value={l.dose} placeholder={`Dose ${unite(p?.unit_type)}`} onChange={(e) => setLigne(i, { dose: e.target.value })} />
                                            <Err>{errors[`produits.${i}.dose`]}</Err>
                                        </div>
                                        <div className="col-span-7 sm:col-span-3">
                                            <select aria-label="Unité de dose" className={champ} value={l.dose_unite} onChange={(e) => setLigne(i, { dose_unite: e.target.value })}>
                                                {Object.keys(unites).filter((k) => k !== 'hl' || pulverise || l.dose_unite === 'hl').map((k) => <option key={k} value={k} title={unites[k]}>{UNITE_COURTE[k]}</option>)}
                                            </select>
                                        </div>
                                        <div className="col-span-5 sm:col-span-2">
                                            <input aria-label="DAR (jours)" type="number" inputMode="numeric" min="0" max="365" className={champ} value={l.dar_jours} placeholder="DAR (j)" onChange={(e) => setLigne(i, { dar_jours: e.target.value })} />
                                            <Err>{errors[`produits.${i}.dar_jours`]}</Err>
                                        </div>
                                        <div className="col-span-7 sm:col-span-1 flex justify-end">
                                            {data.produits.length > 1 && (
                                                <button type="button" title="Retirer" onClick={() => setData('produits', data.produits.filter((_, j) => j !== i))} className="p-2 text-gray-400 hover:text-red-600">✕</button>
                                            )}
                                        </div>
                                    </div>
                                    {p && q > 0 && (
                                        <p className={`text-xs mt-2 ${q > p.stock ? 'text-red-700 font-bold' : 'text-gray-600'}`}>
                                            Quantité : <b>{formatNumber(q)} {unite(p.unit_type)}</b> · au magasin : {formatNumber(p.stock)} {unite(p.unit_type)}
                                            {q > p.stock && ' — stock insuffisant'}{prix && <> · ≈ {dh(q * p.cump)}</>}
                                        </p>
                                    )}
                                </div>
                            );
                        })}
                    </div>
                    {(() => {
                        const u = unitesPrevues(data.produits, produit, surface, data.bouillie_l_ha);
                        if (!u.elements.length && !u.manquants.length) return null;
                        return (
                            <div className="mt-2 rounded-lg bg-emerald-50 px-3 py-2 text-sm text-emerald-900">
                                {u.elements.length > 0 && <p>Unités prévues / ha : <b>{u.elements.map(([label, v]) => `${label} ${formatNumber(v, 1)}`).join(' · ')}</b></p>}
                                {u.manquants.length > 0 && <p className="text-xs text-amber-800 mt-0.5">Sans composition (ou densité) : {u.manquants.join(', ')}</p>}
                            </div>
                        );
                    })()}
                    {prix && cout > 0 && <p className="text-sm text-gray-700 mt-2 text-right">Coût estimé : <b>{dh(cout)}</b> ({dh(surface ? cout / surface : 0)} / ha)</p>}
                </div>

                <div>
                    <Label htmlFor="ot_obs">Observations</Label>
                    <textarea id="ot_obs" rows="2" className={champ} value={data.observations} onChange={(e) => setData('observations', e.target.value)} />
                </div>
                <Err>{errors.ordre}</Err>

                <div className="flex justify-end gap-2">
                    <SecondaryButton type="button" onClick={onClose}>Annuler</SecondaryButton>
                    <PrimaryButton disabled={processing}>{ordre ? 'Enregistrer' : 'Créer l\'ordre'}</PrimaryButton>
                </div>
            </form>
        </Modal>
    );
}

/** The magasinier's side: the quantities really used go out of the magasin. */
function ExecuterForm({ ordre, onClose, products, employees }) {
    const { data, setData, post, processing, errors, clearErrors } = useForm({ date_execution: today(), operateur_id: '', quantites: {} });

    useEffect(() => {
        if (!ordre) return;
        clearErrors();
        setData({
            date_execution: ordre.date_prevue <= today() ? ordre.date_prevue : today(),
            operateur_id: ordre.operateur_id || '',
            quantites: Object.fromEntries(ordre.produits.map((l) => [l.id, String(l.quantite_prevue)])),
        });
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [ordre?.id]);

    if (!ordre) return <Modal show={false} onClose={onClose} />;

    const submit = (e) => {
        e.preventDefault();
        post(route('technique.traitements.executer', ordre.id), { preserveScroll: true, preserveState: 'errors', onSuccess: onClose });
    };

    return (
        <Modal show={!!ordre} onClose={onClose} maxWidth="2xl">
            <form onSubmit={submit} className="p-6 space-y-4">
                <div>
                    <h3 className="text-lg font-black text-gray-900">Exécuter {ordre.numero}</h3>
                    <p className="text-sm text-gray-600">{ordre.zone} · {formatNumber(ordre.surface_ha)} ha. Les quantités utilisées sortent du magasin.</p>
                </div>
                <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div>
                        <Label htmlFor="ex_date">Date d'exécution</Label>
                        <input id="ex_date" type="date" max={today()} className={champ} value={data.date_execution} onChange={(e) => setData('date_execution', e.target.value)} />
                        <Err>{errors.date_execution}</Err>
                    </div>
                    <div>
                        <Label htmlFor="ex_operateur">Opérateur</Label>
                        <SearchSelect
                            id="ex_operateur"
                            className={champ}
                            value={data.operateur_id}
                            onChange={(v) => setData('operateur_id', v)}
                            placeholder="— Aucun —"
                            emptyLabel="— Aucun —"
                            options={employees.map((e) => ({ value: e.id, label: e.full_name }))}
                        />
                    </div>
                </div>
                <table className="w-full text-sm">
                    <thead>
                        <tr className="text-left text-xs font-bold uppercase text-gray-500">
                            <th className="py-2">Produit</th>
                            <th className="py-2 text-right">Prévu</th>
                            <th className="py-2 text-right">Au magasin</th>
                            <th className="py-2 text-right w-36">Utilisé</th>
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-gray-100">
                        {ordre.produits.map((l) => {
                            const stock = products.find((p) => p.id === l.product_id)?.stock ?? 0;
                            return (
                                <tr key={l.id}>
                                    <td className="py-2 font-medium text-gray-900">{l.name}</td>
                                    <td className="py-2 text-right tabular-nums">{formatNumber(l.quantite_prevue)} {unite(l.unit_type)}</td>
                                    <td className={`py-2 text-right tabular-nums ${stock < Number(data.quantites[l.id] || 0) ? 'text-red-700 font-bold' : 'text-gray-600'}`}>{formatNumber(stock)}</td>
                                    <td className="py-2 text-right">
                                        <input aria-label={`Quantité utilisée — ${l.name}`} type="number" inputMode="decimal" step="0.01" min="0" className={`${champ} text-right`} value={data.quantites[l.id] ?? ''} onChange={(e) => setData('quantites', { ...data.quantites, [l.id]: e.target.value })} />
                                        <Err>{errors[`quantites.${l.id}`]}</Err>
                                    </td>
                                </tr>
                            );
                        })}
                    </tbody>
                </table>
                <Err>{errors.quantites}</Err>
                <Err>{errors.ordre}</Err>
                <div className="flex justify-end gap-2">
                    <SecondaryButton type="button" onClick={onClose}>Annuler</SecondaryButton>
                    <PrimaryButton disabled={processing}>Sortir les produits</PrimaryButton>
                </div>
            </form>
        </Modal>
    );
}

function AnnulerForm({ ordre, onClose }) {
    const { data, setData, post, processing, errors, reset } = useForm({ motif_annulation: '' });
    useEffect(() => { reset(); }, [ordre?.id]); // eslint-disable-line react-hooks/exhaustive-deps
    const submit = (e) => {
        e.preventDefault();
        post(route('technique.traitements.annuler', ordre.id), { preserveScroll: true, preserveState: 'errors', onSuccess: onClose });
    };
    return (
        <Modal show={!!ordre} onClose={onClose} maxWidth="md">
            {ordre && (
                <form onSubmit={submit} className="p-6 space-y-4">
                    <h3 className="text-lg font-black text-gray-900">Annuler {ordre.numero}</h3>
                    <p className="text-sm text-gray-600">L'ordre reste dans la liste, marqué annulé. Rien ne sort du magasin.</p>
                    <div>
                        <Label htmlFor="an_motif">Motif (optionnel)</Label>
                        <input id="an_motif" className={champ} value={data.motif_annulation} onChange={(e) => setData('motif_annulation', e.target.value)} placeholder="Pluie, traitement reporté…" />
                    </div>
                    <Err>{errors.ordre}</Err>
                    <div className="flex justify-end gap-2">
                        <SecondaryButton type="button" onClick={onClose}>Retour</SecondaryButton>
                        <DangerButton disabled={processing}>Annuler l'ordre</DangerButton>
                    </div>
                </form>
            )}
        </Modal>
    );
}

export default function Traitements({ auth, ordres, filters, blocs, sectors, products, employees, types, unites, statuts, darEnCours, aServir }) {
    const technicien = peutSaisir(auth.user, 'technique');
    const magasinier = peutSaisir(auth.user, 'stock');
    const prix = voitPrix(auth.user); // the cost column: MasquerPrix sends no cost to the others
    const { errors } = usePage().props;
    const { values, set, reset, active } = useListFilters('technique.traitements.index', filters);
    const [form, setForm] = useState(null); // { ordre } — null ordre: a new one
    const [aExecuter, setAExecuter] = useState(null);
    const [aAnnuler, setAAnnuler] = useState(null);
    const [confirmer, confirmDialog] = useConfirm();

    const registreUrl = useMemo(() => route('technique.traitements.registre', Object.fromEntries(Object.entries({ from: values.from, to: values.to, type: values.type }).filter(([, v]) => v))), [values.from, values.to, values.type]);

    const annulerExecution = async (o) => {
        if (!(await confirmer({ titre: `Annuler l'exécution de ${o.numero}`, message: 'Ses sorties sont supprimées et les produits reviennent au magasin. L\'ordre redevient « prévu ».', bouton: 'Annuler l\'exécution', danger: true }))) return;
        router.post(route('technique.traitements.annuler-execution', o.id), {}, { preserveScroll: true });
    };

    return (
        <AuthenticatedLayout
            user={auth.user}
            header={
                <div className="flex flex-wrap justify-between items-center gap-3">
                    <h2 className="font-bold text-2xl text-gray-900 tracking-tight leading-tight">Ordres de traitement</h2>
                    <div className="flex flex-wrap gap-2">
                        <a href={registreUrl} className="px-4 py-2 rounded-xl border border-gray-200 bg-white text-sm font-bold text-gray-700 hover:bg-gray-50">Registre des traitements (Excel)</a>
                        {technicien && (
                            <button data-raccourci="n" type="button" onClick={() => setForm({ ordre: null })} className="bg-primary-600 hover:bg-primary-700 text-white px-5 py-2 rounded-xl font-black text-sm uppercase tracking-widest shadow-md">+ Nouvel ordre</button>
                        )}
                    </div>
                </div>
            }
        >
            <Head title="Ordres de traitement" />
            {confirmDialog}

            <div className="py-8">
                <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 space-y-5">
                    {errors.ordre && <div className="rounded-xl bg-red-50 border border-red-200 px-4 py-3 text-sm font-semibold text-red-800">{errors.ordre}</div>}

                    {darEnCours.length > 0 && (
                        <div className="rounded-2xl bg-red-50 border border-red-200 p-4">
                            <h3 className="text-sm font-black text-red-800 uppercase tracking-wide mb-2">Délai avant récolte en cours</h3>
                            <ul className="space-y-1 text-sm text-red-900">
                                {darEnCours.map((d) => (
                                    <li key={d.ordre_id}>
                                        <b>{d.zone}</b> : récolte autorisée à partir du <b>{dateFr(d.jusquau)}</b>
                                        <span className="text-red-700"> · {d.numero}{d.produits ? ` (${d.produits})` : ''}</span>
                                    </li>
                                ))}
                            </ul>
                        </div>
                    )}

                    {magasinier && aServir > 0 && (
                        <div className="rounded-xl bg-amber-50 border border-amber-200 px-4 py-3 text-sm text-amber-900">
                            <b>{aServir}</b> ordre(s) prévu(s) : sortez leurs produits avec « Exécuter » une fois le traitement fait.
                        </div>
                    )}

                    <div className="bg-white rounded-2xl border border-gray-100 shadow-sm p-4 flex flex-wrap items-end gap-3 barre-filtres">
                        <div>
                            <label htmlFor="f_type" className="block text-xs font-bold text-gray-500 uppercase mb-1">Type</label>
                            <select id="f_type" className="rounded-lg border-gray-300 text-sm" value={values.type || ''} onChange={(e) => set('type', e.target.value)}>
                                <option value="">Tous</option>
                                {Object.entries(types).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
                            </select>
                        </div>
                        <div>
                            <label htmlFor="f_statut" className="block text-xs font-bold text-gray-500 uppercase mb-1">Statut</label>
                            <select id="f_statut" className="rounded-lg border-gray-300 text-sm" value={values.statut || ''} onChange={(e) => set('statut', e.target.value)}>
                                <option value="">Tous</option>
                                {Object.entries(statuts).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
                            </select>
                        </div>
                        <div>
                            <label htmlFor="f_bloc" className="block text-xs font-bold text-gray-500 uppercase mb-1">Bloc</label>
                            <select id="f_bloc" className="rounded-lg border-gray-300 text-sm" value={values.bloc_id || ''} onChange={(e) => set('bloc_id', e.target.value)}>
                                <option value="">Tous</option>
                                {blocs.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
                            </select>
                        </div>
                        <div>
                            <label htmlFor="f_from" className="block text-xs font-bold text-gray-500 uppercase mb-1">Du</label>
                            <input id="f_from" type="date" className="rounded-lg border-gray-300 text-sm" value={values.from || ''} onChange={(e) => set('from', e.target.value)} />
                        </div>
                        <div>
                            <label htmlFor="f_to" className="block text-xs font-bold text-gray-500 uppercase mb-1">Au</label>
                            <input id="f_to" type="date" className="rounded-lg border-gray-300 text-sm" value={values.to || ''} onChange={(e) => set('to', e.target.value)} />
                        </div>
                        {active && <button type="button" onClick={reset} className="text-xs font-medium text-gray-500 hover:text-green-700 pb-2">Effacer les filtres</button>}
                    </div>

                    <div className="bg-white rounded-2xl border border-gray-100 shadow-sm overflow-hidden">
                        {ordres.data.length === 0 ? (
                            <p className="p-10 text-center text-sm text-gray-500">
                                {active ? 'Aucun ordre pour ces filtres.' : technicien ? 'Aucun ordre pour le moment : créez le premier avec « Nouvel ordre ».' : 'Aucun ordre de traitement pour le moment.'}
                            </p>
                        ) : (
                            <div className="overflow-x-auto">
                                <table className="table-cartes min-w-full text-sm">
                                    <thead>
                                        <tr className="text-left text-xs font-semibold text-gray-500 uppercase tracking-wider bg-gray-50">
                                            <th className="px-4 py-3">Ordre</th>
                                            <th className="px-4 py-3">Zone</th>
                                            <th className="px-4 py-3">Produits</th>
                                            <th className="px-4 py-3">Statut</th>
                                            {prix && <th className="px-4 py-3 text-right">Coût</th>}
                                            <th className="px-4 py-3 text-right">Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-gray-100">
                                        {ordres.data.map((o) => (
                                            <tr key={o.id} className={o.statut === 'annule' ? 'opacity-60' : ''}>
                                                <td className="px-4 py-3 align-top whitespace-nowrap">
                                                    <div className="font-bold text-gray-900">{o.numero}</div>
                                                    <span className={`inline-block mt-1 px-2 py-0.5 rounded-full text-[11px] font-bold ${TYPE_CLASSES[o.type] || ''}`}>{types[o.type]}</span>
                                                    <div className="text-xs text-gray-500 mt-1">
                                                        {o.date_execution ? `Fait le ${dateFr(o.date_execution)}` : `Prévu le ${dateFr(o.date_prevue)}`}
                                                    </div>
                                                </td>
                                                <td className="px-4 py-3 align-top">
                                                    <div className="font-medium text-gray-900">{o.zone}</div>
                                                    <div className="text-xs text-gray-500">{formatNumber(o.surface_ha)} ha{o.cible ? ` · ${o.cible}` : ''}</div>
                                                    {o.operateur && <div className="text-xs text-gray-500">Opérateur : {o.operateur}</div>}
                                                </td>
                                                <td className="px-4 py-3 align-top">
                                                    <ul className="space-y-0.5">
                                                        {o.produits.map((l) => (
                                                            <li key={l.id} className="text-gray-800">
                                                                {l.name} <span className="text-gray-500">— {formatNumber(l.quantite_reelle ?? l.quantite_prevue)} {unite(l.unit_type)}</span>
                                                                <span className="text-[11px] text-gray-400"> ({formatNumber(l.dose, 3)} {unites[l.dose_unite]})</span>
                                                            </li>
                                                        ))}
                                                    </ul>
                                                </td>
                                                <td className="px-4 py-3 align-top whitespace-nowrap">
                                                    <span className={`px-2 py-0.5 rounded-full text-[11px] font-bold ${STATUT_CLASSES[o.statut]}`}>{statuts[o.statut]}</span>
                                                    {o.recolte_autorisee && (
                                                        <div className={`text-xs mt-1 font-semibold ${o.dar_en_cours ? 'text-red-700' : 'text-gray-500'}`}>
                                                            Récolte dès le {dateFr(o.recolte_autorisee)}
                                                        </div>
                                                    )}
                                                    {o.statut === 'prevu' && o.dar > 0 && <div className="text-xs mt-1 text-gray-500">DAR {o.dar} j</div>}
                                                    {o.motif_annulation && <div className="text-xs mt-1 text-gray-500">{o.motif_annulation}</div>}
                                                </td>
                                                {prix && <td className="px-4 py-3 align-top text-right whitespace-nowrap tabular-nums">
                                                    {o.statut !== 'annule' && (
                                                        <>
                                                            <div className="font-semibold text-gray-900">{dh(o.cout)}</div>
                                                            {o.statut === 'prevu' && <div className="text-[11px] text-gray-400">estimé</div>}
                                                        </>
                                                    )}
                                                </td>}
                                                <td className="px-4 py-3 align-top text-right">
                                                    <div className="flex flex-wrap justify-end gap-x-3 gap-y-1 text-xs font-bold">
                                                        <a href={route('technique.traitements.pdf', o.id)} className="text-gray-600 hover:text-gray-900">PDF</a>
                                                        {o.statut === 'prevu' && magasinier && (
                                                            <button type="button" onClick={() => setAExecuter(o)} className="text-green-700 hover:text-green-900">Exécuter</button>
                                                        )}
                                                        {o.statut === 'prevu' && technicien && (
                                                            <>
                                                                <button type="button" onClick={() => setForm({ ordre: o })} className="text-primary-600 hover:text-primary-800">Modifier</button>
                                                                <button type="button" onClick={() => setAAnnuler(o)} className="text-red-600 hover:text-red-800">Annuler</button>
                                                            </>
                                                        )}
                                                        {o.statut === 'execute' && magasinier && (
                                                            <button type="button" onClick={() => annulerExecution(o)} className="text-red-600 hover:text-red-800">Annuler l'exécution</button>
                                                        )}
                                                    </div>
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        )}
                        <Pagination paginator={ordres} />
                    </div>
                </div>
            </div>

            <OrdreForm show={form !== null} ordre={form?.ordre} onClose={() => setForm(null)} blocs={blocs} sectors={sectors} products={products} employees={employees} types={types} unites={unites} />
            <ExecuterForm ordre={aExecuter} onClose={() => setAExecuter(null)} products={products} employees={employees} />
            <AnnulerForm ordre={aAnnuler} onClose={() => setAAnnuler(null)} />
        </AuthenticatedLayout>
    );
}
