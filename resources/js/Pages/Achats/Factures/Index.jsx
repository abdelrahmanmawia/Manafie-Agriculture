import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import Modal from '@/Components/Modal';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import DangerButton from '@/Components/DangerButton';
import { formatNumber } from '@/Helpers/formatNumber';
import { peutSaisir } from '@/utils/acces';

const dh = (v) => `${formatNumber(v)} DH`;
const dateFr = (d) => (d ? d.slice(0, 10).split('-').reverse().join('/') : '');
const NOUVEAU = '__nouveau';
const STATUT_CLASSES = { a_payer: 'bg-amber-100 text-amber-800', payee: 'bg-green-100 text-green-800' };

const champ = 'w-full rounded-lg border-gray-300 text-sm';
const Label = ({ htmlFor, children }) => <label htmlFor={htmlFor} className="block text-sm font-bold text-gray-700 mb-1">{children}</label>;
const Err = ({ children }) => (children ? <div className="text-red-600 text-xs mt-1">{children}</div> : null);

function Carte({ label, value, hint, tone = 'text-gray-900' }) {
    return (
        <div className="bg-white rounded-2xl border border-gray-100 shadow-sm p-4">
            <div className="text-[11px] font-bold uppercase tracking-wide text-gray-500">{label}</div>
            <div className={`text-xl sm:text-2xl font-black mt-1 ${tone}`}>{value}</div>
            {hint && <div className="text-xs font-semibold text-gray-500 mt-1">{hint}</div>}
        </div>
    );
}

const vide = {
    supplier_id: '', nouveau_fournisseur: '', type: 'electricite', numero: '', date_facture: '', periode_debut: '', periode_fin: '',
    montant_ht: '', tva: '', montant_ttc: '', statut: 'a_payer', date_paiement: '', notes: '', document: null, remove_document: false,
};

function FactureForm({ show, onClose, ligne, initial, fournisseurs, derniersTypes, types, statuts }) {
    const { data, setData, post, transform, processing, errors, clearErrors, reset } = useForm(vide);

    useEffect(() => {
        if (!show) return;
        clearErrors();
        if (ligne) {
            setData({ ...vide, ...Object.fromEntries(Object.keys(vide).map(k => [k, ligne[k] ?? vide[k]])), nouveau_fournisseur: '', document: null, remove_document: false });
        } else {
            setData({ ...vide, date_facture: new Date().toISOString().slice(0, 10), ...(initial || {}) });
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [show, ligne?.id]);

    // HT + TVA gives the TTC when both are typed.
    const setMontant = (champ, valeur) => setData(d => {
        const n = { ...d, [champ]: valeur };
        if (champ !== 'montant_ttc' && n.montant_ht !== '' && n.tva !== '') {
            n.montant_ttc = (Math.round((Number(n.montant_ht) + Number(n.tva)) * 100) / 100).toString();
        }
        return n;
    });

    const choisirFournisseur = (id) => setData(d => ({ ...d, supplier_id: id, type: !ligne && derniersTypes[id] ? derniersTypes[id] : d.type }));

    const submit = (e) => {
        e.preventDefault();
        const options = { preserveScroll: true, preserveState: 'errors', onSuccess: () => { reset(); onClose(); } };
        transform((d) => ({ ...d, supplier_id: d.supplier_id === NOUVEAU ? '' : d.supplier_id, nouveau_fournisseur: d.supplier_id === NOUVEAU ? d.nouveau_fournisseur : '' }));
        post(ligne ? route('achats.factures.update', ligne.id) : route('achats.factures.store'), options);
    };

    return (
        <Modal show={show} onClose={onClose} maxWidth="2xl">
            <form onSubmit={submit} className="p-6 sm:p-8 space-y-4">
                <h3 className="text-xl font-bold text-gray-800 border-b pb-4">{ligne ? 'Modifier la facture' : 'Nouvelle facture'}</h3>
                <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div>
                        <Label htmlFor="f_fournisseur">Fournisseur</Label>
                        <select id="f_fournisseur" className={champ} value={data.supplier_id} onChange={e => choisirFournisseur(e.target.value)}>
                            <option value="">Choisir…</option>
                            {fournisseurs.filter(f => f.is_active || f.id == data.supplier_id).map(f => <option key={f.id} value={f.id}>{f.name}</option>)}
                            <option value={NOUVEAU}>+ Nouveau fournisseur…</option>
                        </select>
                        {data.supplier_id === NOUVEAU && (
                            <input type="text" autoFocus maxLength={255} className={`${champ} mt-2`} placeholder="Nom du fournisseur" value={data.nouveau_fournisseur} onChange={e => setData('nouveau_fournisseur', e.target.value)} />
                        )}
                        <Err>{errors.supplier_id || errors.nouveau_fournisseur}</Err>
                    </div>
                    <div>
                        <Label htmlFor="f_type">Type</Label>
                        <select id="f_type" className={champ} value={data.type} onChange={e => setData('type', e.target.value)}>
                            {Object.entries(types).map(([v, l]) => <option key={v} value={v}>{l}</option>)}
                        </select>
                        <Err>{errors.type}</Err>
                    </div>
                    <div>
                        <Label htmlFor="f_numero">N° de facture</Label>
                        <input id="f_numero" type="text" maxLength={100} className={champ} value={data.numero} onChange={e => setData('numero', e.target.value)} />
                        <Err>{errors.numero}</Err>
                    </div>
                    <div>
                        <Label htmlFor="f_date">Date de la facture</Label>
                        <input id="f_date" type="date" className={champ} value={data.date_facture} onChange={e => setData('date_facture', e.target.value)} />
                        <Err>{errors.date_facture}</Err>
                    </div>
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
                    <div className="sm:col-span-2 grid grid-cols-3 gap-2">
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
                            <input id="f_ttc" type="number" min="0" step="0.01" inputMode="decimal" className={`${champ} font-bold`} value={data.montant_ttc} onChange={e => setMontant('montant_ttc', e.target.value)} />
                        </div>
                        <div className="col-span-3"><Err>{errors.montant_ttc}</Err></div>
                    </div>
                    <div>
                        <Label htmlFor="f_statut">Statut</Label>
                        <select id="f_statut" className={champ} value={data.statut} onChange={e => setData('statut', e.target.value)}>
                            {Object.entries(statuts).map(([v, l]) => <option key={v} value={v}>{l}</option>)}
                        </select>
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

// Month by month, as bars: what each month's bills came to.
function Mois({ mois }) {
    const max = Math.max(...mois.map(m => m.ttc), 0);
    return (
        <div className="grid grid-cols-12 gap-1 items-end h-36">
            {mois.map(m => (
                <div key={m.mois} className="flex flex-col items-center justify-end h-full" title={`${m.label} : ${dh(m.ttc)}`}>
                    <div className="w-full rounded-t bg-primary-500" style={{ height: max > 0 ? `${Math.max(m.ttc > 0 ? 3 : 0, (m.ttc / max) * 100)}%` : 0 }} />
                    <div className="text-[10px] font-semibold text-gray-500 mt-1"><span className="sm:hidden">{m.label[0]}</span><span className="hidden sm:inline">{m.label}</span></div>
                </div>
            ))}
        </div>
    );
}

export default function Factures({ auth, suivi, filtres, fournisseurs, derniersTypes, types, statuts }) {
    const canManage = peutSaisir(auth.user, 'achats');
    const [form, setForm] = useState(null); // { ligne } or { initial }
    const [supprimer, setSupprimer] = useState(null);
    const [busy, setBusy] = useState(false);

    const actifs = Object.fromEntries(Object.entries({ annee: suivi.annee, ...filtres }).filter(([, v]) => v));
    const filtrer = (changes) => router.get(route('achats.factures.index'), Object.fromEntries(Object.entries({ ...actifs, ...changes }).filter(([, v]) => v)), { preserveScroll: true, preserveState: true });
    const { totaux, precedente } = suivi;

    const basculer = (l) => router.patch(route('achats.factures.statut', l.id), { statut: l.statut === 'payee' ? 'a_payer' : 'payee' }, { preserveScroll: true });
    const confirmerSuppression = () => {
        setBusy(true);
        router.delete(route('achats.factures.destroy', supprimer.id), { preserveScroll: true, onFinish: () => { setBusy(false); setSupprimer(null); } });
    };

    return (
        <AuthenticatedLayout user={auth.user} header={
            <div className="flex flex-wrap justify-between items-center gap-3">
                <div>
                    <h2 className="font-black text-2xl text-gray-800 uppercase tracking-tighter leading-tight">Factures</h2>
                    <p className="text-sm text-gray-500 mt-1">Électricité, eau, téléphone, entretien… : chaque facture et son montant</p>
                </div>
                <div className="flex flex-wrap gap-2">
                    <a href={route('achats.factures.export', actifs)} className="px-4 py-2 rounded-xl border border-gray-300 bg-white text-sm font-bold text-gray-700 hover:bg-gray-50">Exporter en Excel</a>
                    {canManage && <button type="button" onClick={() => setForm({})} className="px-4 py-2 rounded-xl bg-primary-600 hover:bg-primary-700 text-white text-sm font-bold shadow">+ Nouvelle facture</button>}
                </div>
            </div>
        }>
            <Head title="Factures" />

            <div className="py-6 sm:py-8">
                <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
                    <div className="flex flex-wrap gap-2">
                        <select aria-label="Année" className="rounded-lg border-gray-300 text-sm" value={suivi.annee} onChange={e => filtrer({ annee: e.target.value })}>
                            {suivi.annees.map(a => <option key={a} value={a}>{a}</option>)}
                        </select>
                        <select aria-label="Type" className="rounded-lg border-gray-300 text-sm" value={filtres.type || ''} onChange={e => filtrer({ type: e.target.value })}>
                            <option value="">Tous les types</option>
                            {Object.entries(types).map(([v, l]) => <option key={v} value={v}>{l}</option>)}
                        </select>
                        <select aria-label="Fournisseur" className="rounded-lg border-gray-300 text-sm max-w-[14rem]" value={filtres.supplier_id || ''} onChange={e => filtrer({ supplier_id: e.target.value })}>
                            <option value="">Tous les fournisseurs</option>
                            {fournisseurs.map(f => <option key={f.id} value={f.id}>{f.name}</option>)}
                        </select>
                        <select aria-label="Statut" className="rounded-lg border-gray-300 text-sm" value={filtres.statut || ''} onChange={e => filtrer({ statut: e.target.value })}>
                            <option value="">Payées et à payer</option>
                            {Object.entries(statuts).map(([v, l]) => <option key={v} value={v}>{l}</option>)}
                        </select>
                    </div>

                    <div className="grid grid-cols-2 lg:grid-cols-4 gap-3 sm:gap-4">
                        <Carte label={`Total ${suivi.annee} (TTC)`} value={dh(totaux.ttc)} hint={`${totaux.nombre} facture(s)`} />
                        <Carte label="À payer" value={dh(totaux.a_payer)} hint={`${totaux.nombre_a_payer} facture(s)`} tone={totaux.a_payer > 0 ? 'text-amber-700' : 'text-gray-900'} />
                        <Carte label={`${precedente.annee}, mêmes dates`} value={dh(precedente.ttc)}
                            hint={precedente.ecart !== null ? `${precedente.ecart > 0 ? '+' : ''}${formatNumber(precedente.ecart, 1)} % cette année` : `jusqu'au ${dateFr(precedente.jusqu_au)}`} />
                        <Carte label="Dont TVA" value={dh(totaux.tva)} hint={totaux.ht > 0 ? `HT ${dh(totaux.ht)}` : 'si saisie'} />
                    </div>

                    {suivi.manquantes.length > 0 && (
                        <div className="rounded-2xl border border-amber-200 bg-amber-50 p-4 space-y-2">
                            <div className="text-sm font-black text-amber-900">Non saisi : ces factures arrivent chaque mois, il en manque</div>
                            {suivi.manquantes.map(m => (
                                <div key={`${m.supplier_id}-${m.type}`} className="text-sm text-amber-900 flex flex-wrap items-center gap-x-3 gap-y-1">
                                    <span><strong>{m.fournisseur}</strong> — {m.type_label} : {m.mois.map(x => x.label).join(', ')}</span>
                                    {canManage && (
                                        <button type="button" className="font-bold underline" onClick={() => {
                                            const [a, mo] = m.mois[0].mois.split('-').map(Number);
                                            const fin = new Date(Date.UTC(a, mo, 0)).toISOString().slice(0, 10);
                                            setForm({ initial: { supplier_id: String(m.supplier_id), type: m.type, periode_debut: `${m.mois[0].mois}-01`, periode_fin: fin } });
                                        }}>Saisir</button>
                                    )}
                                </div>
                            ))}
                        </div>
                    )}

                    <div className="grid grid-cols-1 lg:grid-cols-3 gap-4">
                        <div className="lg:col-span-2 bg-white rounded-2xl border border-gray-100 shadow-sm p-5">
                            <h3 className="font-black text-gray-800 uppercase tracking-tight text-sm mb-4">Mois par mois ({suivi.annee})</h3>
                            <Mois mois={suivi.mois} />
                        </div>
                        <div className="bg-white rounded-2xl border border-gray-100 shadow-sm p-5">
                            <h3 className="font-black text-gray-800 uppercase tracking-tight text-sm mb-3">Par type</h3>
                            {suivi.par_type.length === 0 ? <p className="text-sm text-gray-500 italic">Aucune facture.</p> : (
                                <ul className="space-y-2">
                                    {suivi.par_type.map(t => (
                                        <li key={t.type}>
                                            <div className="flex justify-between text-sm"><span className="font-semibold text-gray-800">{t.label}</span><span className="font-bold text-gray-900">{dh(t.ttc)}</span></div>
                                            <div className="h-1.5 rounded bg-gray-100 mt-1"><div className="h-1.5 rounded bg-primary-500" style={{ width: `${totaux.ttc > 0 ? (t.ttc / totaux.ttc) * 100 : 0}%` }} /></div>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </div>
                    </div>

                    <div className="bg-white rounded-2xl border border-gray-100 shadow-sm overflow-hidden">
                        <div className="px-5 py-4 border-b border-gray-100 flex justify-between items-center">
                            <h3 className="font-black text-gray-800 uppercase tracking-tight text-sm">Factures {suivi.annee}</h3>
                            <span className="text-xs text-gray-500">{totaux.nombre} facture(s)</span>
                        </div>
                        <div className="overflow-x-auto">
                            <table className="w-full text-sm">
                                <thead>
                                    <tr className="text-left text-gray-500 uppercase text-xs tracking-wider bg-gray-50">
                                        <th className="px-4 py-3">Date</th>
                                        <th className="px-4 py-3">Fournisseur</th>
                                        <th className="px-4 py-3">Type</th>
                                        <th className="px-4 py-3">N°</th>
                                        <th className="px-4 py-3">Période</th>
                                        <th className="px-4 py-3 text-right">TTC</th>
                                        <th className="px-4 py-3 text-center">Statut</th>
                                        <th className="px-4 py-3">Fichier</th>
                                        {canManage && <th className="px-4 py-3" />}
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-gray-100">
                                    {suivi.lignes.map(l => (
                                        <tr key={l.id} className="hover:bg-gray-50">
                                            <td className="px-4 py-3 whitespace-nowrap text-gray-600">{dateFr(l.date_facture)}</td>
                                            <td className="px-4 py-3 font-semibold text-gray-800"><Link href={route('achats.fournisseurs.show', l.supplier_id)} className="hover:underline">{l.fournisseur}</Link></td>
                                            <td className="px-4 py-3 text-gray-700">{l.type_label}</td>
                                            <td className="px-4 py-3 text-gray-600">{l.numero || '—'}</td>
                                            <td className="px-4 py-3 text-gray-600 whitespace-nowrap">{l.periode || '—'}</td>
                                            <td className="px-4 py-3 text-right font-bold text-gray-900 whitespace-nowrap">{dh(l.montant_ttc)}</td>
                                            <td className="px-4 py-3 text-center whitespace-nowrap">
                                                <button type="button" disabled={!canManage} onClick={() => basculer(l)} title={canManage ? (l.statut === 'payee' ? 'Remettre à payer' : 'Marquer payée') : undefined}
                                                    className={`text-[10px] font-black uppercase px-2 py-1 rounded ${STATUT_CLASSES[l.statut]}`}>
                                                    {statuts[l.statut]}{l.statut === 'payee' && l.date_paiement ? ` ${dateFr(l.date_paiement)}` : ''}
                                                </button>
                                            </td>
                                            <td className="px-4 py-3">
                                                {l.document_name ? <a href={route('achats.factures.document', l.id)} title={l.document_name} className="text-xs font-bold text-primary-700 hover:underline">Ouvrir</a> : <span className="text-gray-300">—</span>}
                                            </td>
                                            {canManage && (
                                                <td className="px-4 py-3 whitespace-nowrap text-right">
                                                    <button type="button" className="text-xs font-bold text-gray-600 hover:text-gray-900 mr-3" onClick={() => setForm({ ligne: l })}>Modifier</button>
                                                    <button type="button" className="text-xs font-bold text-red-600 hover:text-red-800" onClick={() => setSupprimer(l)}>Supprimer</button>
                                                </td>
                                            )}
                                        </tr>
                                    ))}
                                    {suivi.lignes.length === 0 && (
                                        <tr><td colSpan={canManage ? 9 : 8} className="px-4 py-10 text-center text-gray-500 italic">Aucune facture pour {suivi.annee}.</td></tr>
                                    )}
                                </tbody>
                            </table>
                        </div>
                    </div>

                    {suivi.par_fournisseur.length > 0 && (
                        <div className="bg-white rounded-2xl border border-gray-100 shadow-sm overflow-hidden">
                            <div className="px-5 py-4 border-b border-gray-100"><h3 className="font-black text-gray-800 uppercase tracking-tight text-sm">Par fournisseur</h3></div>
                            <div className="overflow-x-auto">
                                <table className="w-full text-sm">
                                    <thead>
                                        <tr className="text-left text-gray-500 uppercase text-xs tracking-wider bg-gray-50">
                                            <th className="px-4 py-3">Fournisseur</th>
                                            <th className="px-4 py-3 text-right">Factures</th>
                                            <th className="px-4 py-3 text-right">TTC</th>
                                            <th className="px-4 py-3 text-right">Dont à payer</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-gray-100">
                                        {suivi.par_fournisseur.map(f => (
                                            <tr key={f.supplier_id}>
                                                <td className="px-4 py-3 font-semibold text-gray-800"><Link href={route('achats.fournisseurs.show', f.supplier_id)} className="hover:underline">{f.fournisseur}</Link></td>
                                                <td className="px-4 py-3 text-right text-gray-600">{f.nombre}</td>
                                                <td className="px-4 py-3 text-right font-bold text-gray-900 whitespace-nowrap">{dh(f.ttc)}</td>
                                                <td className="px-4 py-3 text-right whitespace-nowrap text-amber-700 font-semibold">{f.a_payer > 0 ? dh(f.a_payer) : '—'}</td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    )}
                </div>
            </div>

            <FactureForm show={form !== null} onClose={() => setForm(null)} ligne={form?.ligne ?? null} initial={form?.initial ?? null}
                fournisseurs={fournisseurs} derniersTypes={derniersTypes} types={types} statuts={statuts} />

            <Modal show={supprimer !== null} onClose={() => setSupprimer(null)} maxWidth="md">
                <div className="p-6 space-y-4">
                    <h3 className="text-lg font-bold text-gray-900">Supprimer cette facture ?</h3>
                    {supprimer && <p className="text-sm text-gray-600">{supprimer.fournisseur} — {supprimer.type_label}{supprimer.numero ? ` n° ${supprimer.numero}` : ''}, {dh(supprimer.montant_ttc)} du {dateFr(supprimer.date_facture)}. Son fichier est supprimé aussi.</p>}
                    <div className="flex justify-end gap-3">
                        <SecondaryButton type="button" onClick={() => setSupprimer(null)}>Annuler</SecondaryButton>
                        <DangerButton type="button" disabled={busy} onClick={confirmerSuppression}>Supprimer</DangerButton>
                    </div>
                </div>
            </Modal>
        </AuthenticatedLayout>
    );
}
