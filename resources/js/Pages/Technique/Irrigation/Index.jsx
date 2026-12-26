import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { useEffect, useMemo, useState } from 'react';
import axios from 'axios';
import Modal from '@/Components/Modal';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import Pagination from '@/Components/Pagination';
import { useConfirm } from '@/Components/ConfirmDialog';
import { formatNumber } from '@/Helpers/formatNumber';
import { peutSaisir } from '@/utils/acces';
import useListFilters from '@/utils/useListFilters';

const champ = 'w-full rounded-lg border-gray-300 text-sm';
const Label = ({ htmlFor, children }) => <label htmlFor={htmlFor} className="block text-xs font-bold text-gray-600 uppercase mb-1">{children}</label>;
const Err = ({ children }) => (children ? <div className="text-red-600 text-xs mt-1">{children}</div> : null);
const jourFr = (d) => new Date(`${d}T12:00:00`).toLocaleDateString('fr-FR', { weekday: 'long', day: '2-digit', month: 'long', year: 'numeric' });
const num = (v) => (v === '' || v === null || v === undefined ? null : Number(v));

// The day's m³ shown while typing: what's left after the typed lines, by hours × area (the
// server splits it to the centime, IrrigationService::repartir()).
function repartition(total, lignes, surfaces) {
    const out = {};
    if (total === null) return out;
    const saisis = lignes.filter((l) => num(l.volume) !== null);
    const reste = total - saisis.reduce((t, l) => t + num(l.volume), 0);
    const autres = lignes.filter((l) => num(l.volume) === null);
    const connues = autres.map((l) => surfaces[l.sector_id]).filter((a) => a > 0);
    const moyenne = connues.length ? connues.reduce((a, b) => a + b, 0) / connues.length : 1;
    const poids = autres.map((l) => Number(l.heures) * (surfaces[l.sector_id] > 0 ? surfaces[l.sector_id] : moyenne));
    const somme = poids.reduce((a, b) => a + b, 0);
    autres.forEach((l, i) => { out[l.sector_id] = somme > 0 && reste > 0 ? (reste * poids[i]) / somme : 0; });
    return out;
}

function FeuilleForm({ show, onClose, journal, blocs, secteurs, employees, fertigations, today, dateMin, compteurDuJour, onOuvrir }) {
    const vide = { date: today, compteur_debut: compteurDuJour ?? '', compteur_fin: '', pluie_mm: '', t_min: '', t_max: '', observations: '', irrigateurs: [], lignes: {} };
    const { data, setData, post, put, transform, processing, errors, clearErrors } = useForm(vide);
    const [existe, setExiste] = useState(null);
    const [recherche, setRecherche] = useState('');
    const [blocHeures, setBlocHeures] = useState({});

    useEffect(() => {
        if (!show) return;
        clearErrors();
        setExiste(null);
        setRecherche('');
        setBlocHeures({});
        setData(journal ? {
            date: journal.date,
            compteur_debut: journal.compteur_debut ?? '', compteur_fin: journal.compteur_fin ?? '',
            pluie_mm: journal.pluie_mm ?? '', t_min: journal.t_min ?? '', t_max: journal.t_max ?? '',
            observations: journal.observations || '',
            irrigateurs: journal.irrigateurs.map((e) => e.id),
            lignes: Object.fromEntries(journal.secteurs.map((l) => [l.sector_id, { heures: String(l.heures), volume: l.volume_saisi ? String(l.volume_m3) : '' }])),
        } : vide);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [show, journal?.id]);

    // A new sheet starts where the meter stopped before its date; and one per day.
    const changerDate = async (date) => {
        setData('date', date);
        if (journal || !date) return;
        try {
            const { data: r } = await axios.get(route('technique.irrigation.compteur', { date }));
            setExiste(r.existe);
            setData((d) => ({ ...d, date, compteur_debut: r.compteur ?? '' }));
        } catch { /* the server checks again on save */ }
    };

    const surfaces = useMemo(() => Object.fromEntries(secteurs.map((s) => [s.id, Number(s.area_ha) || 0])), [secteurs]);
    // In the order shown, so a server error "secteurs.N" lands on its line.
    const envoyes = secteurs.filter((s) => Number(data.lignes[s.id]?.heures) > 0);
    const volume = num(data.compteur_debut) !== null && num(data.compteur_fin) !== null ? num(data.compteur_fin) - num(data.compteur_debut) : null;
    const parts = repartition(volume, envoyes.map((s) => ({ sector_id: s.id, ...data.lignes[s.id] })), surfaces);
    const totalHeures = envoyes.reduce((t, s) => t + Number(data.lignes[s.id].heures), 0);

    const setLigne = (id, champs) => setData('lignes', { ...data.lignes, [id]: { heures: '', volume: '', ...data.lignes[id], ...champs } });
    const toutLeBloc = (blocId) => {
        const h = blocHeures[blocId];
        const lignes = { ...data.lignes };
        secteurs.filter((s) => s.bloc_id === blocId).forEach((s) => { lignes[s.id] = { heures: h ?? '', volume: lignes[s.id]?.volume ?? '' }; });
        setData('lignes', lignes);
    };

    const choisis = employees.filter((e) => data.irrigateurs.includes(e.id));
    const proposes = employees
        .filter((e) => !data.irrigateurs.includes(e.id))
        .filter((e) => (recherche.trim() ? e.full_name.toLowerCase().includes(recherche.trim().toLowerCase()) : e.irrigateur))
        .slice(0, 8);
    const fertigationsDuJour = fertigations.filter((f) => f.date === data.date);

    const submit = (e) => {
        e.preventDefault();
        transform((d) => ({
            date: d.date, compteur_debut: d.compteur_debut, compteur_fin: d.compteur_fin,
            pluie_mm: d.pluie_mm, t_min: d.t_min, t_max: d.t_max, observations: d.observations, irrigateurs: d.irrigateurs,
            secteurs: envoyes.map((s) => ({ sector_id: s.id, heures: d.lignes[s.id].heures, volume_m3: d.lignes[s.id].volume })),
        }));
        const options = { preserveScroll: true, preserveState: 'errors', onSuccess: onClose };
        journal ? put(route('technique.irrigation.update', journal.id), options) : post(route('technique.irrigation.store'), options);
    };

    return (
        <Modal show={show} onClose={onClose} maxWidth="3xl">
            <form onSubmit={submit} className="p-4 sm:p-6 space-y-5">
                <h3 className="text-lg font-black text-gray-900">{journal ? 'Modifier la feuille d\'irrigation' : 'Feuille d\'irrigation'}</h3>

                <div className="grid grid-cols-2 sm:grid-cols-4 gap-3">
                    <div className="col-span-2 sm:col-span-1">
                        <Label htmlFor="ir_date">Date</Label>
                        <input id="ir_date" type="date" className={champ} value={data.date} min={dateMin || undefined} max={today} onChange={(e) => changerDate(e.target.value)} />
                        <Err>{errors.date}</Err>
                    </div>
                    <div>
                        <Label htmlFor="ir_debut">Compteur début</Label>
                        <input id="ir_debut" type="number" step="0.01" min="0" inputMode="decimal" className={champ} value={data.compteur_debut} onChange={(e) => setData('compteur_debut', e.target.value)} />
                        <Err>{errors.compteur_debut}</Err>
                    </div>
                    <div>
                        <Label htmlFor="ir_fin">Compteur fin</Label>
                        <input id="ir_fin" type="number" step="0.01" min="0" inputMode="decimal" className={champ} value={data.compteur_fin} onChange={(e) => setData('compteur_fin', e.target.value)} />
                        <Err>{errors.compteur_fin}</Err>
                    </div>
                    <div className="col-span-2 sm:col-span-1 rounded-lg bg-sky-50 px-3 py-2">
                        <div className="text-xs font-bold text-sky-700 uppercase">Volume du jour</div>
                        <div className={`text-lg font-black ${volume !== null && volume < 0 ? 'text-red-700' : 'text-sky-900'}`}>{volume !== null ? `${formatNumber(volume)} m³` : '—'}</div>
                    </div>
                </div>
                {existe && !journal && (
                    <div className="rounded-lg bg-amber-50 border border-amber-200 px-3 py-2 text-sm text-amber-900 flex flex-wrap items-center justify-between gap-2">
                        La feuille de ce jour existe déjà.
                        <button type="button" onClick={() => onOuvrir(existe, data.date)} className="font-bold underline">L'ouvrir</button>
                    </div>
                )}

                <div className="grid grid-cols-3 gap-3">
                    <div>
                        <Label htmlFor="ir_pluie">Pluie (mm)</Label>
                        <input id="ir_pluie" type="number" step="0.1" min="0" inputMode="decimal" className={champ} value={data.pluie_mm} onChange={(e) => setData('pluie_mm', e.target.value)} />
                        <Err>{errors.pluie_mm}</Err>
                    </div>
                    <div>
                        <Label htmlFor="ir_tmin">T min (°C)</Label>
                        <input id="ir_tmin" type="number" step="0.1" inputMode="decimal" className={champ} value={data.t_min} onChange={(e) => setData('t_min', e.target.value)} />
                        <Err>{errors.t_min}</Err>
                    </div>
                    <div>
                        <Label htmlFor="ir_tmax">T max (°C)</Label>
                        <input id="ir_tmax" type="number" step="0.1" inputMode="decimal" className={champ} value={data.t_max} onChange={(e) => setData('t_max', e.target.value)} />
                        <Err>{errors.t_max}</Err>
                    </div>
                </div>

                <div>
                    <div className="flex flex-wrap items-baseline justify-between gap-2 mb-2">
                        <span className="text-sm font-bold text-gray-700">Secteurs arrosés</span>
                        <span className="text-xs text-gray-500">{envoyes.length} secteur(s) · {formatNumber(totalHeures)} h — m³ vide : réparti selon heures × surface</span>
                    </div>
                    <Err>{errors.secteurs}</Err>
                    <div className="space-y-3">
                        {blocs.map((b) => {
                            const liste = secteurs.filter((s) => s.bloc_id === b.id);
                            if (liste.length === 0) return null;
                            return (
                                <div key={b.id} className="rounded-xl border border-gray-200">
                                    <div className="flex flex-wrap items-center justify-between gap-2 px-3 py-2 bg-gray-50 rounded-t-xl">
                                        <span className="font-black text-gray-800">{b.name}</span>
                                        <span className="flex items-center gap-1">
                                            <input aria-label={`Heures pour tout ${b.name}`} type="number" step="0.25" min="0" max="24" inputMode="decimal" placeholder="h" className="w-20 rounded-lg border-gray-300 text-sm py-1" value={blocHeures[b.id] ?? ''} onChange={(e) => setBlocHeures({ ...blocHeures, [b.id]: e.target.value })} />
                                            <button type="button" onClick={() => toutLeBloc(b.id)} className="px-2 py-1 rounded-lg bg-white border border-gray-200 text-xs font-bold text-gray-700 hover:bg-gray-100">Tout le bloc</button>
                                        </span>
                                    </div>
                                    <div className="divide-y divide-gray-100">
                                        {liste.map((s) => {
                                            const l = data.lignes[s.id] || {};
                                            const i = envoyes.findIndex((e) => e.id === s.id);
                                            const actif = i >= 0;
                                            return (
                                                <div key={s.id} className={`grid grid-cols-12 gap-2 items-center px-3 py-2 ${actif ? 'bg-sky-50/50' : ''}`}>
                                                    <div className="col-span-4 sm:col-span-5 text-sm">
                                                        <span className="font-bold text-gray-900">{s.name}</span>
                                                        <span className="text-xs text-gray-500"> · {formatNumber(s.area_ha)} ha</span>
                                                    </div>
                                                    <div className="col-span-4 sm:col-span-3">
                                                        <input aria-label={`Heures ${b.name} ${s.name}`} type="number" step="0.25" min="0" max="24" inputMode="decimal" placeholder="Heures" className={`${champ} py-1.5`} value={l.heures ?? ''} onChange={(e) => setLigne(s.id, { heures: e.target.value })} />
                                                        {actif && <Err>{errors[`secteurs.${i}.heures`]}</Err>}
                                                    </div>
                                                    <div className="col-span-4">
                                                        <input aria-label={`m³ ${b.name} ${s.name}`} type="number" step="0.01" min="0" inputMode="decimal" disabled={!actif} placeholder={actif && parts[s.id] !== undefined ? `≈ ${formatNumber(parts[s.id], 1)} m³` : 'm³'} className={`${champ} py-1.5 disabled:bg-gray-50`} value={l.volume ?? ''} onChange={(e) => setLigne(s.id, { volume: e.target.value })} />
                                                        {actif && <Err>{errors[`secteurs.${i}.volume_m3`]}</Err>}
                                                    </div>
                                                </div>
                                            );
                                        })}
                                    </div>
                                </div>
                            );
                        })}
                    </div>
                </div>

                {fertigationsDuJour.length > 0 && (
                    <div className="rounded-lg bg-lime-50 border border-lime-200 px-3 py-2 text-sm text-lime-900">
                        Fertigation ce jour : {fertigationsDuJour.map((f) => `${f.numero} (${f.zone})`).join(', ')}
                    </div>
                )}

                <div>
                    <span className="block text-xs font-bold text-gray-600 uppercase mb-1">Irrigateurs</span>
                    <div className="flex flex-wrap gap-2 mb-2">
                        {choisis.map((e) => (
                            <button key={e.id} type="button" onClick={() => setData('irrigateurs', data.irrigateurs.filter((id) => id !== e.id))} className="px-2.5 py-1 rounded-full bg-sky-600 text-white text-xs font-bold" title="Retirer">
                                {e.full_name} ✕
                            </button>
                        ))}
                    </div>
                    <input aria-label="Rechercher un irrigateur" className={champ} placeholder="Rechercher un ouvrier…" value={recherche} onChange={(e) => setRecherche(e.target.value)} />
                    <div className="flex flex-wrap gap-2 mt-2">
                        {proposes.map((e) => (
                            <button key={e.id} type="button" onClick={() => { setData('irrigateurs', [...data.irrigateurs, e.id]); setRecherche(''); }} className="px-2.5 py-1 rounded-full border border-gray-200 text-xs font-semibold text-gray-700 hover:bg-gray-50">
                                + {e.full_name}
                            </button>
                        ))}
                    </div>
                </div>

                <div>
                    <Label htmlFor="ir_obs">Observations</Label>
                    <textarea id="ir_obs" rows="2" className={champ} value={data.observations} onChange={(e) => setData('observations', e.target.value)} placeholder="Fuite, panne de la pompe, coupure…" />
                </div>

                <div className="flex justify-end gap-2">
                    <SecondaryButton type="button" onClick={onClose}>Annuler</SecondaryButton>
                    <PrimaryButton disabled={processing}>Enregistrer</PrimaryButton>
                </div>
            </form>
        </Modal>
    );
}

export default function Irrigation({ auth, journaux, filters, blocs, secteurs, employees, fertigations, today, dateMin, compteurDuJour, feuilleDuJour }) {
    const peutEcrire = peutSaisir(auth.user, 'technique') || peutSaisir(auth.user, 'irrigation');
    const technicien = peutSaisir(auth.user, 'technique');
    const { values, set, reset, active } = useListFilters('technique.irrigation.index', filters);
    const [form, setForm] = useState(null); // { journal } — null journal: a new sheet
    const [confirmer, confirmDialog] = useConfirm();

    // The day's existing sheet: opened if listed here, else the list goes to that day.
    const ouvrir = (id, date) => {
        const j = journaux.data.find((x) => x.id === id);
        if (j) {
            setForm({ journal: j });
            return;
        }
        setForm(null);
        router.get(route('technique.irrigation.index'), { from: date, to: date });
    };

    const supprimer = async (j) => {
        if (!(await confirmer({ titre: 'Supprimer la feuille', message: `Supprimer la feuille d'irrigation du ${jourFr(j.date)} ?`, bouton: 'Supprimer', danger: true }))) return;
        router.delete(route('technique.irrigation.destroy', j.id), { preserveScroll: true });
    };

    const duJour = feuilleDuJour ? journaux.data.find((j) => j.id === feuilleDuJour) : null;

    return (
        <AuthenticatedLayout
            user={auth.user}
            header={
                <div className="flex flex-wrap justify-between items-center gap-3">
                    <h2 className="font-bold text-2xl text-gray-900 tracking-tight leading-tight">Irrigation</h2>
                    <div className="flex flex-wrap gap-2">
                        <Link href={route('technique.irrigation.rapport')} className="px-4 py-2 rounded-xl border border-gray-200 bg-white text-sm font-bold text-gray-700 hover:bg-gray-50">Rapport</Link>
                        {peutEcrire && (
                            <button type="button" onClick={() => setForm({ journal: duJour })} className="bg-primary-600 hover:bg-primary-700 text-white px-5 py-2 rounded-xl font-black text-sm uppercase tracking-widest shadow-md">
                                {duJour ? 'Feuille du jour' : '+ Feuille du jour'}
                            </button>
                        )}
                    </div>
                </div>
            }
        >
            <Head title="Irrigation" />
            {confirmDialog}

            <div className="py-6 sm:py-8">
                <div className="max-w-5xl mx-auto px-3 sm:px-6 lg:px-8 space-y-4">
                    {!technicien && peutEcrire && (
                        <p className="text-xs text-gray-500">Vous pouvez saisir et corriger les feuilles d'aujourd'hui et d'hier. Pour un jour plus ancien, voyez le technicien.</p>
                    )}

                    <div className="bg-white rounded-2xl border border-gray-100 shadow-sm p-3 sm:p-4 flex flex-wrap items-end gap-3 barre-filtres">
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

                    {journaux.data.length === 0 && (
                        <div className="bg-white rounded-2xl border border-gray-100 shadow-sm p-10 text-center text-sm text-gray-500">
                            {active ? 'Aucune feuille sur ces dates.' : 'Aucune feuille d\'irrigation pour le moment.'}
                        </div>
                    )}

                    {journaux.data.map((j) => {
                        const ferti = fertigations.filter((f) => f.date === j.date);
                        return (
                            <div key={j.id} className="bg-white rounded-2xl border border-gray-100 shadow-sm overflow-hidden">
                                <div className="flex flex-wrap items-start justify-between gap-3 px-4 py-3 border-b border-gray-100">
                                    <div>
                                        <div className="font-black text-gray-900 capitalize">{jourFr(j.date)}</div>
                                        <div className="text-sm text-gray-600 mt-0.5">
                                            {j.volume_m3 !== null
                                                ? <>Compteur {formatNumber(j.compteur_debut)} → {formatNumber(j.compteur_fin)} : <b className="text-sky-800">{formatNumber(j.volume_m3)} m³</b></>
                                                : 'Pas de relevé du compteur'}
                                            {j.heures > 0 && <> · {formatNumber(j.heures)} h</>}
                                        </div>
                                        {j.ecart_compteur !== null && Math.abs(j.ecart_compteur) >= 0.01 && (
                                            <div className="text-xs font-semibold text-amber-700 mt-0.5">
                                                Le compteur ne repart pas de la fin de la feuille précédente ({j.ecart_compteur > 0 ? '+' : ''}{formatNumber(j.ecart_compteur)} m³).
                                            </div>
                                        )}
                                    </div>
                                    <div className="flex flex-wrap items-center gap-2 text-xs">
                                        {j.pluie_mm !== null && <span className="px-2 py-0.5 rounded-full bg-sky-50 text-sky-700 font-bold">Pluie {formatNumber(j.pluie_mm, 1)} mm</span>}
                                        {(j.t_min !== null || j.t_max !== null) && (
                                            <span className="px-2 py-0.5 rounded-full bg-orange-50 text-orange-700 font-bold">{j.t_min !== null ? `${formatNumber(j.t_min, 1)}°` : '—'} / {j.t_max !== null ? `${formatNumber(j.t_max, 1)}°` : '—'}</span>
                                        )}
                                        {j.modifiable && <button type="button" onClick={() => setForm({ journal: j })} className="font-bold text-primary-600 hover:text-primary-800">Modifier</button>}
                                        {technicien && <button type="button" onClick={() => supprimer(j)} className="font-bold text-red-600 hover:text-red-800">Supprimer</button>}
                                    </div>
                                </div>
                                {j.secteurs.length > 0 && (
                                    <div className="overflow-x-auto">
                                        <table className="min-w-full text-sm">
                                            <thead>
                                                <tr className="text-left text-xs font-semibold text-gray-500 uppercase bg-gray-50">
                                                    <th className="px-4 py-2">Bloc</th>
                                                    <th className="px-4 py-2">Secteur</th>
                                                    <th className="px-4 py-2 text-right">Heures</th>
                                                    <th className="px-4 py-2 text-right">m³</th>
                                                </tr>
                                            </thead>
                                            <tbody className="divide-y divide-gray-100">
                                                {j.secteurs.map((l) => (
                                                    <tr key={l.sector_id}>
                                                        <td className="px-4 py-1.5 font-semibold text-gray-800">{l.bloc}</td>
                                                        <td className="px-4 py-1.5 text-gray-800">{l.secteur}</td>
                                                        <td className="px-4 py-1.5 text-right tabular-nums">{formatNumber(l.heures)}</td>
                                                        <td className="px-4 py-1.5 text-right tabular-nums">
                                                            {l.volume_m3 !== null ? formatNumber(l.volume_m3) : '—'}
                                                            {l.volume_saisi && <span className="ml-1 text-[10px] font-bold text-gray-400" title="Saisi à la main">saisi</span>}
                                                        </td>
                                                    </tr>
                                                ))}
                                            </tbody>
                                        </table>
                                    </div>
                                )}
                                <div className="px-4 py-2 text-xs text-gray-500 flex flex-wrap gap-x-4 gap-y-1 border-t border-gray-50">
                                    {j.irrigateurs.length > 0 && <span>Irrigateurs : <b className="text-gray-700">{j.irrigateurs.map((e) => e.full_name).join(', ')}</b></span>}
                                    {ferti.length > 0 && <span className="text-lime-700">Fertigation : {ferti.map((f) => `${f.numero} (${f.zone})`).join(', ')}</span>}
                                    {j.observations && <span>{j.observations}</span>}
                                    {j.saisi_par && <span>Saisi par {j.saisi_par}</span>}
                                </div>
                            </div>
                        );
                    })}

                    <div className="bg-white rounded-2xl border border-gray-100 shadow-sm">
                        <Pagination paginator={journaux} />
                    </div>
                </div>
            </div>

            <FeuilleForm
                show={form !== null}
                journal={form?.journal}
                onClose={() => setForm(null)}
                onOuvrir={ouvrir}
                blocs={blocs}
                secteurs={secteurs}
                employees={employees}
                fertigations={fertigations}
                today={today}
                dateMin={dateMin}
                compteurDuJour={compteurDuJour}
            />
        </AuthenticatedLayout>
    );
}
