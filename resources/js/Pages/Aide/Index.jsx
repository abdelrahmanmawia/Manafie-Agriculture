import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head } from '@inertiajs/react';
import EtapeLien from '@/Components/EtapeLien';

// The guide of this account (GuideService): its level on each domain, then one section per
// domain it can open — what it can and can't do, its day's steps (each opening its page) and
// the rules to keep in mind.
const NIVEAU = {
    saisie: { label: 'Saisie', cls: 'bg-primary-100 text-primary-700' },
    consultation: { label: 'Consultation', cls: 'bg-gray-100 text-gray-600' },
    aucun: { label: 'Aucun accès', cls: 'bg-white text-gray-300 border border-gray-100' },
};
const TONS = {
    admin: 'border-gray-300', pointage: 'border-primary-300', stock: 'border-teal-300',
    technique: 'border-lime-300', irrigation: 'border-sky-300', achats: 'border-orange-300',
};

function Liste({ titre, items, tone }) {
    if (!items?.length) return null;
    return (
        <div>
            <div className={`text-[10px] font-black uppercase tracking-widest mb-1.5 ${tone}`}>{titre}</div>
            <ul className="space-y-1 text-sm text-gray-700">
                {items.map((t, i) => <li key={i} className="flex gap-2"><span className="text-gray-300">•</span><span>{t}</span></li>)}
            </ul>
        </div>
    );
}

export default function Aide({ auth, role, niveaux, sections, division, application }) {
    return (
        <AuthenticatedLayout
            user={auth.user}
            header={
                <div>
                    <h2 className="font-bold text-2xl text-gray-900 tracking-tight leading-tight">Guide d'utilisation</h2>
                    <p className="text-sm font-bold text-gray-500">Ce que votre compte permet de faire, et comment.</p>
                </div>
            }
        >
            <Head title="Aide" />
            <div className="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8 py-8 space-y-6">
                <div className="bg-white rounded-2xl border border-gray-100 shadow-sm p-5">
                    <div className="flex flex-wrap items-baseline justify-between gap-2">
                        <div>
                            <div className="text-[10px] font-black uppercase tracking-widest text-gray-400">Votre compte</div>
                            <div className="text-lg font-black text-gray-800">{auth.user.name} · {role}</div>
                            {division && <div className="text-xs font-bold text-amber-600 mt-0.5">Limité à la division {division}</div>}
                        </div>
                        <div className="text-xs text-gray-500">Saisie = tout faire · Consultation = voir et exporter</div>
                    </div>
                    <div className="flex flex-wrap gap-2 mt-4">
                        {niveaux.map((n) => (
                            <span key={n.domaine} className={`px-3 py-1.5 rounded-lg text-xs font-bold ${NIVEAU[n.niveau].cls}`}>
                                {n.label} : {NIVEAU[n.niveau].label}
                            </span>
                        ))}
                    </div>
                    {sections.length > 1 && (
                        <div className="flex flex-wrap gap-2 mt-4 pt-4 border-t border-gray-100">
                            <span className="text-xs font-bold text-gray-400 py-1">Aller à :</span>
                            {sections.map((s) => (
                                <a key={s.id} href={`#${s.id}`} className="px-2.5 py-1 rounded-md bg-gray-50 text-xs font-bold text-gray-600 hover:bg-gray-100">{s.titre}</a>
                            ))}
                        </div>
                    )}
                </div>

                {sections.length === 0 && (
                    <div className="bg-amber-50 border border-amber-200 rounded-2xl p-5 text-sm text-amber-800">
                        Votre compte n'a encore accès à aucun domaine. Demandez à l'administrateur de vous donner un accès.
                    </div>
                )}

                {sections.map((s) => (
                    <section key={s.id} id={s.id} className={`scroll-mt-20 bg-white rounded-2xl border-l-4 ${TONS[s.domaine] || 'border-gray-200'} border-y border-r border-gray-100 shadow-sm p-5 sm:p-6 space-y-5`}>
                        <div className="flex flex-wrap items-center gap-3">
                            <h3 className="text-lg font-black text-gray-800 uppercase tracking-tight">{s.titre}</h3>
                            <span className={`px-2 py-0.5 rounded-md text-[10px] font-black uppercase tracking-wider ${NIVEAU[s.niveau].cls}`}>{NIVEAU[s.niveau].label}</span>
                        </div>
                        <p className="text-sm text-gray-600 -mt-2">{s.resume}</p>

                        <div className="grid sm:grid-cols-2 gap-5">
                            <Liste titre="Vous pouvez" items={s.peut} tone="text-primary-600" />
                            <Liste titre="Vous ne pouvez pas" items={s.nePeutPas} tone="text-red-500" />
                        </div>

                        {s.etapes.length > 0 && (
                            <div>
                                <div className="text-[10px] font-black uppercase tracking-widest text-gray-400 mb-2">Pas à pas</div>
                                <ol className="space-y-2.5">
                                    {s.etapes.map((e, i) => (
                                        <li key={i} className="flex gap-3">
                                            <span className="shrink-0 w-6 h-6 rounded-full bg-gray-100 text-gray-600 text-xs font-black flex items-center justify-center">{i + 1}</span>
                                            <div className="text-sm text-gray-700 pt-0.5">
                                                {e.texte} <EtapeLien lien={e.lien} className="ml-1" />
                                            </div>
                                        </li>
                                    ))}
                                </ol>
                            </div>
                        )}

                        {s.regles.length > 0 && (
                            <div className="bg-amber-50/60 border border-amber-100 rounded-xl p-4">
                                <Liste titre="À retenir" items={s.regles} tone="text-amber-700" />
                            </div>
                        )}
                    </section>
                ))}

                {application && (
                    <section id="application" className="scroll-mt-20 bg-white rounded-2xl border-l-4 border-gray-300 border-y border-r border-gray-100 shadow-sm p-5 sm:p-6 space-y-5">
                        <h3 className="text-lg font-black text-gray-800 uppercase tracking-tight">Sur votre téléphone</h3>
                        <ol className="space-y-2.5">
                            {application.etapes.map((e, i) => (
                                <li key={i} className="flex gap-3">
                                    <span className="shrink-0 w-6 h-6 rounded-full bg-gray-100 text-gray-600 text-xs font-black flex items-center justify-center">{i + 1}</span>
                                    <div className="text-sm text-gray-700 pt-0.5">{e.texte} <EtapeLien lien={e.lien} className="ml-1" /></div>
                                </li>
                            ))}
                        </ol>
                        {application.recoit.length > 0 && <Liste titre="Vos notifications" items={application.recoit} tone="text-primary-600" />}
                    </section>
                )}
            </div>
        </AuthenticatedLayout>
    );
}
