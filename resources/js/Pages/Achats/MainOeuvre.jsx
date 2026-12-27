import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, router, useForm, usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import Modal from '@/Components/Modal';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import DangerButton from '@/Components/DangerButton';
import FactureForm from '@/Components/Achats/FactureForm';
import Onglets from '@/Components/Achats/Onglets';
import FactureFichier from '@/Components/Achats/FactureFichier';
import { formatNumber } from '@/Helpers/formatNumber';
import { peutSaisir } from '@/utils/acces';

import { dateFr } from '@/utils/date';
import { formatMAD as dh } from '@/utils/number';
import SearchSelect from '@/Components/SearchSelect';
const STATUT_CLASSES = { non_recue: 'bg-gray-200 text-gray-700', a_payer: 'bg-amber-100 text-amber-800', payee: 'bg-green-100 text-green-800' };

const champ = 'w-full rounded-lg border-gray-300 text-sm';
const Label = ({ htmlFor, children }) => <label htmlFor={htmlFor} className="block text-sm font-bold text-gray-700 mb-1">{children}</label>;
const Err = ({ children }) => (children ? <div className="text-red-600 text-xs mt-1">{children}</div> : null);

function Carte({ label, value, hint }) {
    return (
        <div className="bg-white rounded-2xl border border-gray-100 shadow-sm p-4">
            <div className="text-[11px] font-bold uppercase tracking-wide text-gray-500">{label}</div>
            <div className="text-xl sm:text-2xl font-black text-gray-900 mt-1">{value}</div>
            {hint && <div className="text-xs font-semibold text-gray-500 mt-1">{hint}</div>}
        </div>
    );
}

// Days sent against the contract's headcount × the period's days: figures the company itself
// sends, so this tells a gap in the numbers, not who really came.
function Jours({ jours, attendu, ecart }) {
    return (
        <div className="whitespace-nowrap">
            <div className="font-bold text-gray-900">{jours}</div>
            {attendu !== null && (
                <div className={`text-[11px] font-bold ${ecart === 0 ? 'text-green-700' : ecart < 0 ? 'text-amber-700' : 'text-red-700'}`}>
                    {ecart === 0 ? 'conforme' : `${ecart > 0 ? '+' : ''}${ecart} sur ${attendu}`}
                </div>
            )}
        </div>
    );
}

// The same, as a few words for a phone card's line.
const joursTexte = (label, jours, attendu, ecart) => `${label} ${jours ?? 0}${attendu === null ? '' : ecart === 0 ? ' (conforme)' : ` (${ecart > 0 ? '+' : ''}${ecart} sur ${attendu})`}`;

// A bill against the app's figure: close enough reads as conforming.
function Ecart({ ecart }) {
    if (ecart === null) return <span className="text-xs font-bold text-amber-700">Hors des périodes</span>;
    if (Math.abs(ecart) < 1) return <span className="text-xs font-bold text-green-700">conforme</span>;
    return <span className={`font-black ${ecart > 0 ? 'text-red-700' : 'text-amber-700'}`}>{ecart > 0 ? '+' : ''}{dh(ecart)}</span>;
}

const contratVide = { supplier_id: '', name: '', service: 'Gardiennage', mode_facturation: 'par_jour', prix_nuit: '', prix_jour: '', forfait: '', effectif_nuit: '', effectif_jour: '', contrat_debut: '', contrat_fin: '', is_active: true };

// A labour contract held by a supplier: on one of the list, or on one typed here.
function ContratForm({ show, onClose, fournisseur, fournisseurs }) {
    const { data, setData, post, put, processing, errors, clearErrors } = useForm(contratVide);

    useEffect(() => {
        if (!show) return;
        clearErrors();
        setData(fournisseur ? { ...Object.fromEntries(Object.keys(contratVide).map(k => [k, fournisseur[k] ?? contratVide[k]])), supplier_id: fournisseur.id } : contratVide);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [show, fournisseur?.id]);

    const submit = (e) => {
        e.preventDefault();
        const options = { preserveScroll: true, preserveState: 'errors', onSuccess: onClose };
        if (fournisseur) put(route('achats.contrats.update', fournisseur.id), options);
        else post(route('achats.contrats.store'), options);
    };
    const nombre = (id, label, key, step = '0.01') => (
        <div>
            <Label htmlFor={id}>{label}</Label>
            <input id={id} type="number" inputMode={step && String(step) !== '1' ? 'decimal' : 'numeric'} min="0" step={step} className={champ} value={data[key]} onChange={e => setData(key, e.target.value)} />
            <Err>{errors[key]}</Err>
        </div>
    );

    return (
        <Modal show={show} onClose={onClose} maxWidth="2xl">
            <form onSubmit={submit} className="p-6 sm:p-8 space-y-4">
                <h3 className="text-xl font-bold text-gray-800 border-b pb-4">{fournisseur ? `Contrat — ${fournisseur.name}` : 'Nouveau contrat de main-d\'œuvre'}</h3>
                <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    {!fournisseur && (
                        <div>
                            <Label htmlFor="ct_fournisseur">Fournisseur</Label>
                            <SearchSelect
                                id="ct_fournisseur"
                                className={champ}
                                value={data.supplier_id}
                                onChange={(v) => setData('supplier_id', v)}
                                placeholder="Nouveau : taper son nom…"
                                emptyLabel="Nouveau : taper son nom…"
                                options={fournisseurs.filter((f) => !f.mode_facturation).map((f) => ({ value: f.id, label: f.name }))}
                            />
                            {!data.supplier_id && <input type="text" maxLength={255} className={`${champ} mt-2`} placeholder="Ex : ETOILE GARD" value={data.name} onChange={e => setData('name', e.target.value)} />}
                            <Err>{errors.supplier_id || errors.name}</Err>
                        </div>
                    )}
                    <div>
                        <Label htmlFor="ct_service">Service</Label>
                        <input id="ct_service" type="text" className={champ} value={data.service} onChange={e => setData('service', e.target.value)} />
                        <Err>{errors.service}</Err>
                    </div>
                    <div className="sm:col-span-2">
                        <Label htmlFor="ct_mode">Facturation</Label>
                        <select id="ct_mode" className={champ} value={data.mode_facturation} onChange={e => setData('mode_facturation', e.target.value)}>
                            <option value="par_jour">Par jour de service</option>
                            <option value="forfait">Forfait par période</option>
                        </select>
                    </div>
                    {data.mode_facturation === 'forfait'
                        ? <div className="sm:col-span-2">{nombre('ct_forfait', 'Forfait par période (DH)', 'forfait')}</div>
                        : <>{nombre('ct_prix_nuit', 'Prix par jour de nuit (DH)', 'prix_nuit')}{nombre('ct_prix_jour', 'Prix par jour de jour (DH)', 'prix_jour')}</>}
                    {nombre('ct_eff_nuit', 'Effectif prévu la nuit (personnes)', 'effectif_nuit', '1')}
                    {nombre('ct_eff_jour', 'Effectif prévu le jour (personnes)', 'effectif_jour', '1')}
                    <div>
                        <Label htmlFor="ct_debut">Début du contrat</Label>
                        <input id="ct_debut" type="date" className={champ} value={data.contrat_debut} onChange={e => setData('contrat_debut', e.target.value)} />
                        <Err>{errors.contrat_debut}</Err>
                    </div>
                    <div>
                        <Label htmlFor="ct_fin">Fin du contrat</Label>
                        <input id="ct_fin" type="date" className={champ} value={data.contrat_fin} onChange={e => setData('contrat_fin', e.target.value)} />
                        <Err>{errors.contrat_fin}</Err>
                    </div>
                    <label className="sm:col-span-2 flex items-center gap-2 text-sm font-semibold text-gray-700 cursor-pointer">
                        <input type="checkbox" className="rounded border-gray-300 text-primary-600" checked={!!data.is_active} onChange={e => setData('is_active', e.target.checked)} />
                        Fournisseur actif (décoché : plus de rappel « non saisi », son historique reste)
                    </label>
                </div>
                <p className="text-xs text-gray-500">Un nouveau prix s'applique aux prochaines factures : celles déjà saisies gardent le leur.</p>
                <div className="flex justify-end gap-3 pt-4 border-t">
                    <SecondaryButton type="button" onClick={onClose}>Annuler</SecondaryButton>
                    <PrimaryButton disabled={processing}>Enregistrer</PrimaryButton>
                </div>
            </form>
        </Modal>
    );
}

// The bills that touch the pointage: the labour companies' (in the period's cost, checked
// against their contract), the interim company's and the transporter's (checked against the
// app's figure, which stays the cost), and the labour contracts.
export default function MainOeuvre({ auth, suivi, filtres, controles, controlesManquants, contrats, ajouter = null, fournisseurs, derniersTypes, types, typesPointage, statuts, periodes }) {
    const { props } = usePage();
    const pageErrors = props.errors || {};
    const canManage = peutSaisir(auth.user, 'achats');
    const formProps = { fournisseurs, derniersTypes, types, typesPointage, statuts, periodes };

    const periodeInitiale = ajouter ? periodes.find(p => p.key === ajouter) : null;
    const nouvelle = (extra = {}) => ({ initial: { type: 'main_oeuvre', ...extra } });
    const [form, setForm] = useState(periodeInitiale && canManage ? nouvelle({ periode_debut: periodeInitiale.start_date, periode_fin: periodeInitiale.end_date }) : null);
    const [contrat, setContrat] = useState(null);
    const [supprimer, setSupprimer] = useState(null);
    const [busy, setBusy] = useState(false);

    const actifs = Object.fromEntries(Object.entries({ annee: suivi.annee, ...filtres }).filter(([, v]) => v));
    const filtrer = (changes) => router.get(route('achats.main-oeuvre.index'), Object.fromEntries(Object.entries({ ...actifs, ...changes }).filter(([, v]) => v)), { preserveState: true, preserveScroll: true });
    const { totaux, precedente } = suivi;
    const ecartAnnee = precedente && precedente.montant > 0 ? ((totaux.montant - precedente.montant) / precedente.montant) * 100 : null;

    const confirmerSuppression = () => {
        setBusy(true);
        router.delete(route('achats.factures.destroy', supprimer.id), { preserveScroll: true, onFinish: () => { setBusy(false); setSupprimer(null); } });
    };
    const saisirPeriode = (cle, extra) => {
        const p = periodes.find(x => x.key === cle);
        setForm(nouvelle({ ...extra, ...(p ? { periode_debut: p.start_date, periode_fin: p.end_date } : {}) }));
    };

    return (
        <AuthenticatedLayout user={auth.user} header={
            <div className="flex flex-wrap justify-between items-center gap-3">
                <div>
                    <h2 className="font-bold text-lg sm:text-2xl text-gray-900 tracking-tight leading-tight">Factures</h2>
                    <p className="hidden sm:block text-sm text-gray-500 mt-1">Main-d'œuvre externe, intérim, transport : les factures qui touchent le pointage</p>
                </div>
                <div className="flex flex-wrap gap-2">
                    <a href={route('achats.main-oeuvre.export', actifs)} className="px-4 py-2 rounded-xl border border-gray-300 bg-white text-sm font-bold text-gray-700 hover:bg-gray-50">Exporter en Excel</a>
                    {canManage && <button data-raccourci="n" type="button" onClick={() => setForm(nouvelle())} className="px-4 py-2 rounded-xl bg-primary-600 hover:bg-primary-700 text-white text-sm font-bold shadow">+ Nouvelle facture</button>}
                </div>
            </div>
        }>
            <Head title="Main-d'œuvre & pointage" />

            <div className="py-6 sm:py-8">
                <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
                    <Onglets user={auth.user} actif="main_oeuvre" />
                    {pageErrors.supplier && <div role="alert" className="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm font-semibold text-red-700">{pageErrors.supplier}</div>}

                    <div className="flex flex-wrap gap-2">
                        <select aria-label="Année" className="rounded-lg border-gray-300 text-sm" value={suivi.annee} onChange={e => filtrer({ annee: e.target.value })}>
                            {suivi.annees.map(a => <option key={a} value={a}>{a}</option>)}
                        </select>
                        {contrats.length > 1 && (
                            <select aria-label="Fournisseur" className="rounded-lg border-gray-300 text-sm" value={filtres.supplier_id || ''} onChange={e => filtrer({ supplier_id: e.target.value })}>
                                <option value="">Toutes les sociétés</option>
                                {contrats.map(c => <option key={c.id} value={c.id}>{c.name}</option>)}
                            </select>
                        )}
                    </div>

                    <h3 className="text-base font-black text-gray-800">Main-d'œuvre externe <span className="font-normal text-sm text-gray-500">— ajoutée au coût de la période</span></h3>
                    <div className="grid grid-cols-2 lg:grid-cols-4 gap-3">
                        <Carte label={`Total ${suivi.annee}`} value={dh(totaux.montant)} hint={ecartAnnee !== null
                            ? `${ecartAnnee >= 0 ? '+' : ''}${ecartAnnee.toFixed(1)} % par rapport à ${precedente.annee} à la même date (${dh(precedente.montant)})`
                            : `${totaux.periodes} facture(s)`} />
                        <Carte label="Jours de nuit" value={formatNumber(totaux.jours_nuit, 0)} />
                        <Carte label="Jours de jour" value={formatNumber(totaux.jours_jour, 0)} />
                        <Carte label="Coût moyen / jour" value={totaux.cout_jour !== null ? dh(totaux.cout_jour) : '—'} />
                    </div>

                    {(suivi.manquantes.length > 0 || suivi.contrats.length > 0) && (
                        <div role="status" className="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900 space-y-2">
                            {suivi.contrats.map(c => (
                                <p key={c.prestataire} className="font-semibold">{c.expire ? `Le contrat de ${c.prestataire} a pris fin le ${dateFr(c.contrat_fin)}.` : `Le contrat de ${c.prestataire} prend fin le ${dateFr(c.contrat_fin)}.`}</p>
                            ))}
                            {suivi.manquantes.length > 0 && <p className="font-bold">Non saisi (pas dans le coût) :</p>}
                            <ul className="space-y-1">
                                {suivi.manquantes.map(m => (
                                    <li key={`${m.supplier_id}-${m.periode}`} className="flex flex-wrap items-center gap-2">
                                        <span>{m.prestataire} — {m.label}</span>
                                        {canManage && <button type="button" className="font-bold underline" onClick={() => saisirPeriode(m.periode, { supplier_id: String(m.supplier_id) })}>Saisir</button>}
                                    </li>
                                ))}
                            </ul>
                        </div>
                    )}

                    <div className="bg-white rounded-2xl border border-gray-100 shadow-sm overflow-hidden">
                        <div className="overflow-x-auto">
                            <table className="table-cartes min-w-full text-sm">
                                <thead className="bg-gray-50 text-left text-xs font-bold uppercase tracking-wide text-gray-600">
                                    <tr>
                                        <th className="px-4 py-3">Période</th>
                                        <th className="px-4 py-3">Société</th>
                                        <th className="px-4 py-3">Nuit</th>
                                        <th className="px-4 py-3">Jour</th>
                                        <th className="px-4 py-3 text-right">Montant</th>
                                        <th className="px-4 py-3 text-right">Coût / jour</th>
                                        <th className="px-4 py-3">Facture</th>
                                        <th className="px-4 py-3">Fichier</th>
                                        {canManage && <th className="px-4 py-3" />}
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-gray-100">
                                    {suivi.lignes.map(l => (
                                        <tr key={l.id} className="align-top">
                                            <td className="px-4 py-3 font-bold text-gray-900 whitespace-nowrap">
                                                <div className="flex items-start justify-between gap-2">
                                                    <span>{l.periode}</span>
                                                    <span className="sm:hidden font-black">{dh(l.montant_ttc)}</span>
                                                </div>
                                                {/* Dates matching no pay period: in the year's total, in no period's cost for the farm. */}
                                                {!l.periode_cout && <div className="text-[11px] font-bold text-amber-700 whitespace-normal">Hors des périodes : pas dans le coût d'une période</div>}
                                                <div className="sm:hidden mt-0.5 text-xs font-normal text-gray-500 whitespace-normal">{l.prestataire}{l.service ? ` · ${l.service}` : ''}</div>
                                                <div className="sm:hidden mt-1 flex items-start justify-between gap-2 text-xs font-normal text-gray-600 whitespace-normal">
                                                    <span>
                                                        {joursTexte('Nuit', l.jours_nuit, l.attendu_nuit, l.ecart_nuit)} · {joursTexte('Jour', l.jours_jour, l.attendu_jour, l.ecart_jour)}
                                                        {l.cout_jour !== null && ` · ${formatNumber(l.cout_jour)} / j`}
                                                        {l.ecart_montant !== null && Math.abs(l.ecart_montant) >= 0.01 && (
                                                            <span className={`font-bold ${l.ecart_montant > 0 ? 'text-red-700' : 'text-amber-700'}`}> · {l.ecart_montant > 0 ? '+' : ''}{formatNumber(l.ecart_montant)} / contrat</span>
                                                        )}
                                                    </span>
                                                    <span className={`shrink-0 px-2 py-0.5 rounded text-[10px] font-bold ${STATUT_CLASSES[l.statut]}`}>{statuts[l.statut]}</span>
                                                </div>
                                            </td>
                                            <td className="px-4 py-3 max-sm:!hidden"><div className="font-semibold text-gray-800">{l.prestataire}</div><div className="text-xs text-gray-500">{l.service}</div></td>
                                            <td className="px-4 py-3 max-sm:!hidden"><Jours jours={l.jours_nuit} attendu={l.attendu_nuit} ecart={l.ecart_nuit} /></td>
                                            <td className="px-4 py-3 max-sm:!hidden"><Jours jours={l.jours_jour} attendu={l.attendu_jour} ecart={l.ecart_jour} /></td>
                                            <td className="px-4 py-3 text-right whitespace-nowrap max-sm:!hidden">
                                                <div className="font-black text-gray-900">{dh(l.montant_ttc)}</div>
                                                {l.ecart_montant !== null && Math.abs(l.ecart_montant) >= 0.01 && (
                                                    <div className={`text-[11px] font-bold ${l.ecart_montant > 0 ? 'text-red-700' : 'text-amber-700'}`} title={`Selon le contrat : ${dh(l.montant_contrat)}`}>
                                                        {l.ecart_montant > 0 ? '+' : ''}{formatNumber(l.ecart_montant)} / contrat
                                                    </div>
                                                )}
                                            </td>
                                            <td className="px-4 py-3 text-right whitespace-nowrap max-sm:!hidden">{l.cout_jour !== null ? formatNumber(l.cout_jour) : '—'}</td>
                                            <td className="px-4 py-3 max-sm:!hidden">
                                                <span className={`px-2 py-0.5 rounded text-xs font-bold whitespace-nowrap ${STATUT_CLASSES[l.statut]}`}>{statuts[l.statut]}</span>
                                                {(l.numero || l.date_facture) && <div className="text-xs text-gray-500 mt-1 whitespace-nowrap">{l.numero}{l.numero && l.date_facture ? ' · ' : ''}{dateFr(l.date_facture)}</div>}
                                            </td>
                                            <td className={`px-4 py-3 ${canManage ? 'max-sm:!hidden' : ''}`}>
                                                <FactureFichier facture={l} titre={`${l.prestataire}${l.numero ? ` — n° ${l.numero}` : ''}`} sousTitre={`${l.periode} · ${dh(l.montant_ttc)}`} />
                                            </td>
                                            {canManage && (
                                                <td className="px-4 py-3 whitespace-nowrap text-right max-sm:!flex max-sm:!justify-between max-sm:items-center">
                                                    <span className="sm:hidden"><FactureFichier facture={l} titre={`${l.prestataire}${l.numero ? ` — n° ${l.numero}` : ''}`} sousTitre={`${l.periode} · ${dh(l.montant_ttc)}`} /></span>
                                                    <span>
                                                    <button type="button" onClick={() => setForm({ ligne: l })} className="text-xs font-bold text-primary-700 hover:underline mr-3">Modifier</button>
                                                    <button type="button" onClick={() => setSupprimer({ ...l, libelle: `${l.prestataire} — ${l.periode}` })} className="text-xs font-bold text-red-600 hover:underline">Supprimer</button>
                                                    </span>
                                                </td>
                                            )}
                                        </tr>
                                    ))}
                                    {suivi.lignes.length === 0 && (
                                        <tr><td colSpan={canManage ? 9 : 8} className="px-4 py-10 text-center text-gray-500 italic">Aucune facture de main-d'œuvre pour {suivi.annee}.</td></tr>
                                    )}
                                </tbody>
                                {suivi.lignes.length > 0 && (
                                    <tfoot className="bg-gray-50 font-black text-gray-900">
                                        <tr>
                                            <td className="px-4 py-3" colSpan={2}>Total {suivi.annee}</td>
                                            <td className="px-4 py-3">{formatNumber(totaux.jours_nuit, 0)}</td>
                                            <td className="px-4 py-3">{formatNumber(totaux.jours_jour, 0)}</td>
                                            <td className="px-4 py-3 text-right whitespace-nowrap">{dh(totaux.montant)}</td>
                                            <td className="px-4 py-3 text-right whitespace-nowrap">{totaux.cout_jour !== null ? formatNumber(totaux.cout_jour) : '—'}</td>
                                            <td colSpan={canManage ? 3 : 2} />
                                        </tr>
                                    </tfoot>
                                )}
                            </table>
                        </div>
                    </div>
                    <p className="text-xs text-gray-500 px-1">Le contrôle compare les chiffres envoyés par la société à son contrat : il ne prouve pas qui était présent.</p>

                    <div className="space-y-3">
                        <h3 className="text-base font-black text-gray-800">Intérim et transport <span className="font-normal text-sm text-gray-500">— la facture contre le calcul du pointage, qui reste le coût</span></h3>
                        {controlesManquants.length > 0 && (
                            <div role="status" className="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900 space-y-1">
                                <p className="font-bold">Facture non saisie :</p>
                                {controlesManquants.map(m => (
                                    <p key={m.periode} className="flex flex-wrap items-center gap-2">
                                        <span>{m.label} — {m.types.map(t => `${t.type_label} (calcul : ${dh(t.calcule)})`).join(', ')}</span>
                                        {canManage && <button type="button" className="font-bold underline" onClick={() => saisirPeriode(m.periode, { type: m.types[0].type })}>Saisir</button>}
                                    </p>
                                ))}
                            </div>
                        )}
                        <div className="bg-white rounded-2xl border border-gray-100 shadow-sm overflow-hidden">
                            <div className="overflow-x-auto">
                                <table className="table-cartes min-w-full text-sm">
                                    <thead className="bg-gray-50 text-left text-xs font-bold uppercase tracking-wide text-gray-600">
                                        <tr>
                                            <th className="px-4 py-3">Période</th>
                                            <th className="px-4 py-3">Fournisseur</th>
                                            <th className="px-4 py-3 text-right">Facture</th>
                                            <th className="px-4 py-3 text-right">Calcul pointage</th>
                                            <th className="px-4 py-3 text-right">Écart</th>
                                            <th className="px-4 py-3">Statut</th>
                                            <th className="px-4 py-3">Fichier</th>
                                            {canManage && <th className="px-4 py-3" />}
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-gray-100">
                                        {controles.map(c => (
                                            <tr key={c.id} className="align-top">
                                                <td className="px-4 py-3 whitespace-nowrap">
                                                    <div className="flex items-start justify-between gap-2">
                                                        <span className="font-bold text-gray-900">{c.periode}</span>
                                                        <span className="sm:hidden font-black text-gray-900">{dh(c.montant)}</span>
                                                    </div>
                                                    {c.periodes_labels.length > 1 && <div className="text-[11px] text-gray-500">{c.periodes_labels.join(' + ')}</div>}
                                                    <div className="sm:hidden mt-0.5 text-xs text-gray-500 whitespace-normal">{c.fournisseur} · {c.type_label}</div>
                                                    <div className="sm:hidden mt-1 flex items-center justify-between gap-2 text-xs text-gray-600 whitespace-normal">
                                                        <span>Calcul {c.calcule !== null ? dh(c.calcule) : '—'} · <Ecart ecart={c.ecart} /></span>
                                                        <span className={`shrink-0 px-2 py-0.5 rounded text-[10px] font-bold ${STATUT_CLASSES[c.statut]}`}>{statuts[c.statut]}</span>
                                                    </div>
                                                </td>
                                                <td className="px-4 py-3 max-sm:!hidden"><div className="font-semibold text-gray-800">{c.fournisseur}</div><div className="text-xs text-gray-500">{c.type_label}</div></td>
                                                <td className="px-4 py-3 text-right font-black whitespace-nowrap max-sm:!hidden">{dh(c.montant)}</td>
                                                <td className="px-4 py-3 text-right whitespace-nowrap max-sm:!hidden">{c.calcule !== null ? dh(c.calcule) : '—'}</td>
                                                <td className="px-4 py-3 text-right whitespace-nowrap max-sm:!hidden"><Ecart ecart={c.ecart} /></td>
                                                <td className="px-4 py-3 max-sm:!hidden"><span className={`px-2 py-0.5 rounded text-xs font-bold whitespace-nowrap ${STATUT_CLASSES[c.statut]}`}>{statuts[c.statut]}</span></td>
                                                <td className={`px-4 py-3 ${canManage ? 'max-sm:!hidden' : ''}`}><FactureFichier facture={c.ligne} titre={`${c.fournisseur}${c.numero ? ` — n° ${c.numero}` : ''}`} sousTitre={`${c.type_label} · ${c.periode} · ${dh(c.montant)}`} /></td>
                                                {canManage && (
                                                    <td className="px-4 py-3 whitespace-nowrap text-right max-sm:!flex max-sm:!justify-between max-sm:items-center">
                                                        <span className="sm:hidden"><FactureFichier facture={c.ligne} titre={`${c.fournisseur}${c.numero ? ` — n° ${c.numero}` : ''}`} sousTitre={`${c.type_label} · ${c.periode} · ${dh(c.montant)}`} /></span>
                                                        <span>
                                                        <button type="button" onClick={() => setForm({ ligne: c.ligne })} className="text-xs font-bold text-primary-700 hover:underline mr-3">Modifier</button>
                                                        <button type="button" onClick={() => setSupprimer({ ...c, libelle: `${c.fournisseur} — ${c.periode}`, montant_ttc: c.montant })} className="text-xs font-bold text-red-600 hover:underline">Supprimer</button>
                                                        </span>
                                                    </td>
                                                )}
                                            </tr>
                                        ))}
                                        {controles.length === 0 && (
                                            <tr><td colSpan={canManage ? 8 : 7} className="px-4 py-8 text-center text-gray-500 italic">Aucune facture d'intérim ou de transport pour {suivi.annee}.</td></tr>
                                        )}
                                    </tbody>
                                </table>
                            </div>
                        </div>
                        <p className="text-xs text-gray-500 px-1">Une facture couvre les périodes de pointage dont elle couvre plus de la moitié : celle d'un mois est comparée aux deux quinzaines.</p>
                    </div>

                    <div className="bg-white rounded-2xl border border-gray-100 shadow-sm p-4 sm:p-6">
                        <div className="flex flex-wrap justify-between items-center gap-3 mb-3">
                            <h3 className="text-base font-black text-gray-800">Contrats de main-d'œuvre</h3>
                            {canManage && <button type="button" onClick={() => setContrat({})} className="px-3 py-2 rounded-lg border border-primary-300 text-primary-700 text-sm font-bold hover:bg-primary-50">+ Ajouter un contrat</button>}
                        </div>
                        {contrats.length === 0 && <p className="text-sm text-gray-500 italic py-4 text-center">Aucun contrat. Ajoutez la société et son contrat pour suivre ses jours et ses factures.</p>}
                        <ul className="divide-y divide-gray-100">
                            {contrats.map(p => (
                                <li key={p.id} className="py-3 flex flex-wrap items-center justify-between gap-3">
                                    <div className="min-w-0">
                                        <div className="font-bold text-gray-900">{p.name} <span className="font-normal text-gray-500">· {p.service}</span>{!p.is_active && <span className="ml-2 bg-gray-200 text-gray-700 px-1.5 py-0.5 rounded text-[11px] font-bold">Inactif</span>}</div>
                                        <div className="text-xs text-gray-500 mt-0.5">
                                            {p.mode_facturation === 'forfait'
                                                ? `Forfait : ${p.forfait !== null ? dh(p.forfait) : 'non indiqué'} par période`
                                                : `Prix : nuit ${p.prix_nuit !== null ? dh(p.prix_nuit) : '—'} · jour ${p.prix_jour !== null ? dh(p.prix_jour) : '—'}`}
                                            {' · '}Effectif : nuit {p.effectif_nuit ?? '—'} · jour {p.effectif_jour ?? '—'}
                                            {(p.contrat_debut || p.contrat_fin) && ` · Contrat : ${dateFr(p.contrat_debut) || '…'} → ${dateFr(p.contrat_fin) || '…'}`}
                                        </div>
                                    </div>
                                    {canManage && (
                                        <div className="flex gap-3 shrink-0">
                                            <button type="button" onClick={() => setContrat({ fournisseur: p })} className="text-xs font-bold text-primary-700 hover:underline">Modifier</button>
                                            <button type="button" onClick={() => router.delete(route('achats.contrats.destroy', p.id), { preserveScroll: true })} className="text-xs font-bold text-red-600 hover:underline" title="Le fournisseur reste, sans contrat : ses factures gardent leurs termes">Retirer le contrat</button>
                                        </div>
                                    )}
                                </li>
                            ))}
                        </ul>
                    </div>
                </div>
            </div>

            <FactureForm show={form !== null} onClose={() => setForm(null)} ligne={form?.ligne ?? null} initial={form?.initial ?? null} {...formProps} />
            <ContratForm show={contrat !== null} onClose={() => setContrat(null)} fournisseur={contrat?.fournisseur ?? null} fournisseurs={fournisseurs} />

            <Modal show={supprimer !== null} onClose={() => setSupprimer(null)} maxWidth="md">
                {supprimer && (
                    <div className="p-6 space-y-4">
                        <h3 className="text-lg font-bold text-gray-900">Supprimer cette facture ?</h3>
                        <p className="text-sm text-gray-600">{supprimer.libelle} ({dh(supprimer.montant_ttc)}). Son fichier est supprimé aussi.</p>
                        <div className="flex justify-end gap-3">
                            <SecondaryButton type="button" onClick={() => setSupprimer(null)}>Annuler</SecondaryButton>
                            <DangerButton type="button" disabled={busy} onClick={confirmerSuppression}>Supprimer</DangerButton>
                        </div>
                    </div>
                )}
            </Modal>
        </AuthenticatedLayout>
    );
}
