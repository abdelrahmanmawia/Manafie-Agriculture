import { useForm } from '@inertiajs/react';
import { useEffect, useRef } from 'react';
import Modal from '@/Components/Modal';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import { formatNumber } from '@/Helpers/formatNumber';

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
    document: null, remove_document: false,
};

const EFFET = {
    ajoutee: "S'ajoute au coût de la période de pointage (Quinzaines) : des personnes que la ferme ne pointe pas.",
    controlee: "Comparée au calcul du pointage pour la même période : le calcul reste le coût, la facture n'ajoute rien (sinon elle compterait deux fois).",
};

// One form for every bill. A bill tied to the pointage (typesPointage) bills a period of it; a
// labour one carries the days the company sent and may take its amount from the contract.
export default function FactureForm({ show, onClose, ligne, initial, fournisseurs, derniersTypes, types, typesPointage, statuts, periodes }) {
    const { data, setData, post, transform, processing, errors, clearErrors, reset } = useForm(vide);
    // A type picked by hand isn't replaced by the supplier's usual one.
    const typeChoisi = useRef(false);

    useEffect(() => {
        if (!show) return;
        clearErrors();
        typeChoisi.current = !!(ligne || initial?.type);
        if (ligne) {
            setData({ ...vide, ...Object.fromEntries(Object.keys(vide).map(k => [k, ligne[k] ?? vide[k]])), supplier_id: String(ligne.supplier_id), nouveau_fournisseur: '', document: null, remove_document: false });
        } else {
            const type = initial?.type || 'electricite';
            setData({ ...vide, date_facture: typesPointage[type] ? '' : new Date().toISOString().slice(0, 10), statut: type === 'main_oeuvre' ? 'non_recue' : 'a_payer', ...(initial || {}) });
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
        transform((d) => ({ ...d, supplier_id: d.supplier_id === NOUVEAU ? '' : d.supplier_id, nouveau_fournisseur: d.supplier_id === NOUVEAU ? d.nouveau_fournisseur : '' }));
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
                        <Label htmlFor="f_designation">Désignation <span className="font-normal text-gray-500">(optionnel — ce que couvre la facture)</span></Label>
                        <input id="f_designation" type="text" maxLength={255} placeholder="ex. Engrais NPK 20-20-20 — 50 sacs" className={champ} value={data.designation} onChange={e => setData('designation', e.target.value)} />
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
