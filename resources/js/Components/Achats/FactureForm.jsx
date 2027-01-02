import { useForm } from '@inertiajs/react';
import { useEffect, useRef } from 'react';
import Modal from '@/Components/Modal';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import SearchSelect from '@/Components/SearchSelect';
import { formatNumber } from '@/Helpers/formatNumber';
import { UNIT_TYPE_LABELS } from '@/utils/stockLabels';

const NOUVEAU = '__nouveau';
const champ = 'w-full rounded-lg border-gray-300 text-sm';
const Label = ({ htmlFor, children }) => <label htmlFor={htmlFor} className="block text-sm font-bold text-gray-700 mb-1">{children}</label>;
const Err = ({ children }) => (children ? <div className="text-red-600 text-xs mt-1">{children}</div> : null);

// What a labour bill should cost under these terms; null when they have no price for its days.
export const selonContrat = (termes, nuit, jour) => {
    if (!termes) return null;
    if (termes.forfait !== null && termes.forfait !== undefined && (termes.mode_facturation ?? 'forfait') === 'forfait') return Number(termes.forfait);
    const [n, j] = [Number(nuit) || 0, Number(jour) || 0];
    const [pn, pj] = [termes.prix_nuit ?? null, termes.prix_jour ?? null];
    if (n + j === 0 || (n > 0 && pn === null) || (j > 0 && pj === null)) return null;
    return Math.round((n * (pn || 0) + j * (pj || 0)) * 100) / 100;
};

const vide = {
    supplier_id: '', nouveau_fournisseur: '', type: 'electricite', numero: '', designation: '', date_facture: '', periode_debut: '', periode_fin: '',
    jours_nuit: '', jours_jour: '', montant_ht: '', tva: '', montant_ttc: '', statut: 'a_payer', date_paiement: '', notes: '',
    document: null, remove_document: false, lignes: [], articles: [''],
};

const ligneVide = { product_id: '', quantite: '', prix_unitaire: '' };
// A bill's lines as the form edits them (strings).
const versForm = (lignes = []) => lignes.map((l) => ({ product_id: String(l.product_id ?? ''), quantite: l.quantite == null ? '' : String(l.quantite), prix_unitaire: l.prix_unitaire == null ? '' : String(l.prix_unitaire) }));

const EFFET = {
    ajoutee: "S'ajoute au coût de la période de pointage (Quinzaines) : des personnes que la ferme ne pointe pas.",
    controlee: "Comparée au calcul du pointage pour la même période : le calcul reste le coût, la facture n'ajoute rien (sinon elle compterait deux fois).",
};

// One form for every bill. A bill tied to the pointage (typesPointage) bills a period of it; a
// labour one carries the days the company sent and may take its amount from the contract.
export default function FactureForm({ show, onClose, ligne, initial, fournisseurs, derniersTypes, types, typesPointage, statuts, periodes, typesLignes = [], produits = [] }) {
    const { data, setData, post, transform, processing, errors, clearErrors, reset } = useForm(vide);
    // A type picked by hand isn't replaced by the supplier's usual one.
    const typeChoisi = useRef(false);

    useEffect(() => {
        if (!show) return;
        clearErrors();
        typeChoisi.current = !!(ligne || initial?.type);
        if (ligne) {
            setData({ ...vide, ...Object.fromEntries(Object.keys(vide).map(k => [k, ligne[k] ?? vide[k]])), supplier_id: String(ligne.supplier_id), nouveau_fournisseur: '', document: null, remove_document: false, lignes: versForm(ligne.lignes), articles: ligne.articles_designation?.length ? [...ligne.articles_designation] : [''] });
        } else {
            const type = initial?.type || 'electricite';
            setData({ ...vide, date_facture: typesPointage[type] ? '' : new Date().toISOString().slice(0, 10), statut: type === 'main_oeuvre' ? 'non_recue' : 'a_payer', ...(initial || {}), lignes: versForm(initial?.lignes), articles: initial?.designation ? [initial.designation] : [''] });
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [show, ligne?.id, initial]);

    const effet = typesPointage[data.type] || null;
    const main = data.type === 'main_oeuvre';
    const fournisseur = fournisseurs.find(f => String(f.id) === String(data.supplier_id));
    // An entered bill keeps the terms it was entered under; a new one takes the contract's.
    const termes = ligne && String(ligne.supplier_id) === String(data.supplier_id) && ligne.type === 'main_oeuvre'
        ? { ...ligne, mode_facturation: ligne.forfait !== null && ligne.forfait !== undefined ? 'forfait' : 'par_jour' }
        : (fournisseur?.mode_facturation ? fournisseur : null);
    const contrat = main ? selonContrat(termes, data.jours_nuit, data.jours_jour) : null;
    const periodeKey = `${data.periode_debut}_${data.periode_fin}`;

    // A purchase bill's products: they price the magasinier's réceptions of this supplier and set
    // each product's reference price. A product of a line already entered stays pickable.
    const avecLignes = typesLignes.includes(data.type);
    const optionsProduits = [...produits, ...(ligne?.lignes || []).filter(l => !produits.some(p => p.id === l.product_id)).map(l => ({ id: l.product_id, name: l.produit, unit_type: l.unit_type }))]
        .map(p => ({ value: String(p.id), label: p.unit_type ? `${p.name} (${UNIT_TYPE_LABELS[p.unit_type] || p.unit_type})` : p.name }));
    const totalLignes = Math.round(data.lignes.reduce((t, l) => t + (Number(l.quantite) || 0) * (Number(l.prix_unitaire) || 0), 0) * 100) / 100;
    const base = data.montant_ht !== '' ? Number(data.montant_ht) : (data.montant_ttc !== '' ? Number(data.montant_ttc) : null);
    const depasse = avecLignes && data.lignes.length > 0 && base !== null && totalLignes > base + 0.05;
    const setLigne = (i, cle, valeur) => setData(d => ({ ...d, lignes: d.lignes.map((l, j) => (j === i ? { ...l, [cle]: valeur } : l)) }));

    // The designation's articles, one field each: Entrée or "+ Ajouter un article" opens the next.
    const setArticle = (i, valeur) => setData(d => ({ ...d, articles: d.articles.map((a, j) => (j === i ? valeur : a)) }));
    const ajouterArticle = (i) => {
        setData(d => ({ ...d, articles: [...d.articles.slice(0, i), '', ...d.articles.slice(i)] }));
        setTimeout(() => document.getElementById(`f_article_${i}`)?.focus(), 0);
    };

    // HT + TVA gives the TTC when both are typed.
    const setMontant = (cle, valeur) => setData(d => {
        const n = { ...d, [cle]: valeur };
        if (cle !== 'montant_ttc' && n.montant_ht !== '' && n.tva !== '') {
            n.montant_ttc = (Math.round((Number(n.montant_ht) + Number(n.tva)) * 100) / 100).toString();
        }
        return n;
    });

    const choisirFournisseur = (id) => setData(d => ({ ...d, supplier_id: id, type: !typeChoisi.current && derniersTypes[id] ? derniersTypes[id] : d.type }));
    const choisirType = (type) => { typeChoisi.current = true; setData(d => ({
        ...d, type,
        statut: !typesPointage[type] && d.statut === 'non_recue' ? 'a_payer' : d.statut,
        date_facture: !typesPointage[type] && !d.date_facture ? new Date().toISOString().slice(0, 10) : d.date_facture,
    })); };

    const submit = (e) => {
        e.preventDefault();
        transform((d) => ({
            ...d, supplier_id: d.supplier_id === NOUVEAU ? '' : d.supplier_id, nouveau_fournisseur: d.supplier_id === NOUVEAU ? d.nouveau_fournisseur : '',
            // The designation, one article a line; an empty field isn't one.
            designation: d.articles.map(a => a.trim()).filter(Boolean).join('\n'), articles: undefined,
            // An empty last line isn't one.
            lignes: typesLignes.includes(d.type) ? d.lignes.filter(l => l.product_id || l.quantite || l.prix_unitaire) : [],
        }));
        post(ligne ? route('achats.factures.update', ligne.id) : route('achats.factures.store'), {
            preserveScroll: true, preserveState: 'errors', onSuccess: () => { reset(); onClose(); },
        });
    };

    return (
        <Modal show={show} onClose={onClose} maxWidth="2xl">
            <form onSubmit={submit} className="p-6 sm:p-8 space-y-4">
                <h3 className="text-xl font-bold text-gray-800 border-b pb-4">{ligne ? 'Modifier la facture' : 'Nouvelle facture'}</h3>
                <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div>
                        <Label htmlFor="f_type">Type</Label>
                        <select id="f_type" className={champ} value={data.type} onChange={e => choisirType(e.target.value)}>
                            {Object.entries(types).map(([v, l]) => <option key={v} value={v}>{l}</option>)}
                        </select>
                        <Err>{errors.type}</Err>
                    </div>
                    <div>
                        <Label htmlFor="f_fournisseur">Fournisseur</Label>
                        <select id="f_fournisseur" className={champ} value={data.supplier_id} onChange={e => choisirFournisseur(e.target.value)}>
                            <option value="">Choisir…</option>
                            {fournisseurs.filter(f => f.is_active || String(f.id) === String(data.supplier_id)).map(f => <option key={f.id} value={f.id}>{f.name}</option>)}
                            <option value={NOUVEAU}>+ Nouveau fournisseur…</option>
                        </select>
                        {data.supplier_id === NOUVEAU && (
                            <input type="text" autoFocus maxLength={255} className={`${champ} mt-2`} placeholder="Nom du fournisseur" value={data.nouveau_fournisseur} onChange={e => setData('nouveau_fournisseur', e.target.value)} />
                        )}
                        <Err>{errors.supplier_id || errors.nouveau_fournisseur}</Err>
                    </div>
                    {effet && (
                        <p className={`sm:col-span-2 rounded-lg px-3 py-2 text-xs font-semibold ${effet === 'ajoutee' ? 'bg-blue-50 text-blue-800' : 'bg-violet-50 text-violet-800'}`}>
                            Pointage : {EFFET[effet]}
                        </p>
                    )}
                    {effet ? (
                        <div className="sm:col-span-2">
                            <div className="text-sm font-bold text-gray-700 mb-1">Période facturée</div>
                            {periodes.length > 0 && (
                                <select aria-label="Période de pointage" className={`${champ} mb-2`} value={periodes.some(p => p.key === periodeKey) ? periodeKey : ''}
                                    onChange={e => { const p = periodes.find(x => x.key === e.target.value); if (p) setData(d => ({ ...d, periode_debut: p.start_date, periode_fin: p.end_date })); }}>
                                    <option value="">Autres dates (un mois…)</option>
                                    {periodes.map(p => <option key={p.key} value={p.key}>{p.label}</option>)}
                                </select>
                            )}
                            <div className="grid grid-cols-2 gap-2">
                                <div>
                                    <input aria-label="Période du" type="date" className={champ} value={data.periode_debut} onChange={e => setData('periode_debut', e.target.value)} />
                                    <Err>{errors.periode_debut}</Err>
                                </div>
                                <div>
                                    <input aria-label="Période au" type="date" className={champ} value={data.periode_fin} onChange={e => setData('periode_fin', e.target.value)} />
                                    <Err>{errors.periode_fin}</Err>
                                </div>
                            </div>
                        </div>
                    ) : null}
                    {main && (
                        <>
                            <div>
                                <Label htmlFor="f_nuit">Jours de nuit (total)</Label>
                                <input id="f_nuit" type="number" min="0" step="1" inputMode="numeric" className={champ} value={data.jours_nuit} onChange={e => setData('jours_nuit', e.target.value)} />
                                <Err>{errors.jours_nuit}</Err>
                            </div>
                            <div>
                                <Label htmlFor="f_jour">Jours de jour (total)</Label>
                                <input id="f_jour" type="number" min="0" step="1" inputMode="numeric" className={champ} value={data.jours_jour} onChange={e => setData('jours_jour', e.target.value)} />
                                <Err>{errors.jours_jour}</Err>
                            </div>
                        </>
                    )}
                    <div>
                        <Label htmlFor="f_numero">N° de facture</Label>
                        <input id="f_numero" type="text" maxLength={100} className={champ} value={data.numero} onChange={e => setData('numero', e.target.value)} />
                        <Err>{errors.numero}</Err>
                    </div>
                    <div>
                        <Label htmlFor="f_date">Date de la facture{effet ? ' (si reçue)' : ''}</Label>
                        <input id="f_date" type="date" className={champ} value={data.date_facture} onChange={e => setData('date_facture', e.target.value)} />
                        <Err>{errors.date_facture}</Err>
                    </div>
                    <div className="sm:col-span-2">
                        <Label htmlFor="f_article_0">Désignation <span className="font-normal text-gray-500">(optionnel — ce que couvre la facture, un article par ligne)</span></Label>
                        <div className="space-y-2">
                            {data.articles.map((a, i) => (
                                <div key={i} className="flex gap-2 items-center">
                                    <input id={`f_article_${i}`} type="text" maxLength={255} placeholder={i === 0 ? 'ex. Ammonitrate — 50 sacs' : 'Article suivant'} className={champ} value={a}
                                        onChange={e => setArticle(i, e.target.value)}
                                        onKeyDown={e => { if (e.key === 'Enter') { e.preventDefault(); ajouterArticle(i + 1); } }} />
                                    {data.articles.length > 1 && (
                                        <button type="button" title="Retirer cet article" aria-label="Retirer cet article"
                                            className="shrink-0 w-10 h-10 rounded-lg border border-gray-300 text-gray-500 hover:text-red-600 hover:border-red-300"
                                            onClick={() => setData(d => ({ ...d, articles: d.articles.filter((_, j) => j !== i) }))}>✕</button>
                                    )}
                                </div>
                            ))}
                        </div>
                        <button type="button" className="mt-2 text-sm font-bold text-primary-700 hover:underline" onClick={() => ajouterArticle(data.articles.length)}>+ Ajouter un article</button>
                        <Err>{errors.designation}</Err>
                    </div>
                    {!effet && (
                        <div className="sm:col-span-2">
                            <div className="text-sm font-bold text-gray-700 mb-1">Période facturée <span className="font-normal text-gray-500">(optionnel — ex. la consommation du mois)</span></div>
                            <div className="grid grid-cols-2 gap-2">
                                <div>
                                    <input aria-label="Période du" type="date" className={champ} value={data.periode_debut} onChange={e => setData('periode_debut', e.target.value)} />
                                    <Err>{errors.periode_debut}</Err>
                                </div>
                                <div>
                                    <input aria-label="Période au" type="date" className={champ} value={data.periode_fin} onChange={e => setData('periode_fin', e.target.value)} />
                                    <Err>{errors.periode_fin}</Err>
                                </div>
                            </div>
                        </div>
                    )}
                    {avecLignes && (
                        <div className="sm:col-span-2 rounded-lg border border-gray-200 p-3">
                            <div className="text-sm font-bold text-gray-700">Produits <span className="font-normal text-gray-500">(optionnel — ils valorisent les réceptions du magasinier)</span></div>
                            <p className="text-xs text-gray-500 mb-2">Le prix unitaire HT de chaque produit valorise ses réceptions de ce fournisseur et devient son prix de référence.</p>
                            {data.lignes.length > 0 && (
                                <div className="space-y-2">
                                    {data.lignes.map((l, i) => (
                                        <div key={i} className="grid grid-cols-12 gap-2 items-start">
                                            <div className="col-span-12 sm:col-span-6">
                                                <SearchSelect aria-label={`Produit ${i + 1}`} className={champ} value={l.product_id} onChange={(v) => setLigne(i, 'product_id', v)}
                                                    placeholder="Produit…" options={optionsProduits} />
                                                <Err>{errors[`lignes.${i}.product_id`]}</Err>
                                            </div>
                                            <div className="col-span-4 sm:col-span-2">
                                                <input aria-label={`Quantité ${i + 1}`} type="number" min="0" step="0.01" inputMode="decimal" placeholder="Qté" className={champ} value={l.quantite} onChange={e => setLigne(i, 'quantite', e.target.value)} />
                                                <Err>{errors[`lignes.${i}.quantite`]}</Err>
                                            </div>
                                            <div className="col-span-5 sm:col-span-3">
                                                <input aria-label={`Prix unitaire HT ${i + 1}`} type="number" min="0" step="0.01" inputMode="decimal" placeholder="Prix unit. HT" className={champ} value={l.prix_unitaire} onChange={e => setLigne(i, 'prix_unitaire', e.target.value)} />
                                                <Err>{errors[`lignes.${i}.prix_unitaire`]}</Err>
                                            </div>
                                            <div className="col-span-3 sm:col-span-1 flex justify-end">
                                                <button type="button" title="Supprimer la ligne" aria-label={`Supprimer la ligne ${i + 1}`} className="h-10 w-10 rounded-lg text-red-600 hover:bg-red-50 font-bold"
                                                    onClick={() => setData(d => ({ ...d, lignes: d.lignes.filter((_, j) => j !== i) }))}>✕</button>
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            )}
                            <div className="flex flex-wrap items-center justify-between gap-2 mt-2">
                                <button type="button" className="text-sm font-bold text-primary-700 hover:underline" onClick={() => setData(d => ({ ...d, lignes: [...d.lignes, { ...ligneVide }] }))}>+ Ajouter un produit</button>
                                {data.lignes.length > 0 && <span className="text-sm text-gray-700">Total des produits : <b>{formatNumber(totalLignes)} DH HT</b></span>}
                            </div>
                            {depasse && (
                                <p className="mt-2 rounded-lg bg-amber-50 px-3 py-2 text-xs font-semibold text-amber-800">
                                    Le total des produits ({formatNumber(totalLignes)} DH) dépasse le {data.montant_ht !== '' ? 'HT' : 'TTC'} de la facture ({formatNumber(base)} DH) : vérifiez les quantités et les prix.
                                </p>
                            )}
                            <Err>{errors.lignes}</Err>
                        </div>
                    )}
                    <div className="sm:col-span-2 grid grid-cols-1 sm:grid-cols-3 gap-2">
                        <div>
                            <Label htmlFor="f_ht">HT</Label>
                            <input id="f_ht" type="number" min="0" step="0.01" inputMode="decimal" className={champ} value={data.montant_ht} onChange={e => setMontant('montant_ht', e.target.value)} />
                            <Err>{errors.montant_ht}</Err>
                        </div>
                        <div>
                            <Label htmlFor="f_tva">TVA</Label>
                            <input id="f_tva" type="number" min="0" step="0.01" inputMode="decimal" className={champ} value={data.tva} onChange={e => setMontant('tva', e.target.value)} />
                            <Err>{errors.tva}</Err>
                        </div>
                        <div>
                            <Label htmlFor="f_ttc">TTC (DH)</Label>
                            <input id="f_ttc" type="number" min="0" step="0.01" inputMode="decimal" className={`${champ} font-bold`} value={data.montant_ttc}
                                placeholder={contrat !== null ? formatNumber(contrat) : ''} onChange={e => setMontant('montant_ttc', e.target.value)} />
                        </div>
                        <div className="sm:col-span-3">
                            {main && (
                                <p className="text-xs text-gray-500">
                                    {contrat !== null
                                        ? `Selon le contrat : ${formatNumber(contrat)} DH. Laissez le TTC vide pour le reprendre, ou saisissez celui de la facture.`
                                        : termes ? 'Saisissez les jours pour le calcul selon le contrat, ou le montant de la facture.' : "Ce fournisseur n'a pas de contrat : saisissez le montant de la facture."}
                                </p>
                            )}
                            <Err>{errors.montant_ttc}</Err>
                        </div>
                    </div>
                    <div>
                        <Label htmlFor="f_statut">Statut</Label>
                        <select id="f_statut" className={champ} value={data.statut} onChange={e => setData('statut', e.target.value)}>
                            {Object.entries(statuts).filter(([v]) => v !== 'non_recue' || effet).map(([v, l]) => <option key={v} value={v}>{l}</option>)}
                        </select>
                        <Err>{errors.statut}</Err>
                    </div>
                    {data.statut === 'payee' && (
                        <div>
                            <Label htmlFor="f_paiement">Payée le</Label>
                            <input id="f_paiement" type="date" className={champ} value={data.date_paiement} onChange={e => setData('date_paiement', e.target.value)} />
                        </div>
                    )}
                    <div className="sm:col-span-2">
                        <Label htmlFor="f_document">La facture (PDF ou photo, optionnel)</Label>
                        {ligne?.document_name && !data.remove_document && (
                            <p className="text-xs text-gray-600 mb-1">{ligne.document_name}{' '}
                                <button type="button" className="font-bold text-red-600 underline" onClick={() => setData('remove_document', true)}>Retirer</button>
                            </p>
                        )}
                        <input id="f_document" type="file" accept=".pdf,.jpg,.jpeg,.png,.xlsx,.xls" className="w-full text-xs" onChange={e => setData('document', e.target.files[0] || null)} />
                        <Err>{errors.document}</Err>
                    </div>
                    <div className="sm:col-span-2">
                        <Label htmlFor="f_notes">Note (optionnel)</Label>
                        <input id="f_notes" type="text" maxLength={500} className={champ} value={data.notes} onChange={e => setData('notes', e.target.value)} />
                    </div>
                </div>
                <div className="flex justify-end gap-3 pt-4 border-t">
                    <SecondaryButton type="button" onClick={onClose}>Annuler</SecondaryButton>
                    <PrimaryButton disabled={processing}>Enregistrer</PrimaryButton>
                </div>
            </form>
        </Modal>
    );
}
