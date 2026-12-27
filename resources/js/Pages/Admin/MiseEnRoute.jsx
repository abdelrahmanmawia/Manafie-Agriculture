import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, router } from '@inertiajs/react';
import { peutConsulter } from '@/utils/acces';

// What the active farm still lacks before it can be run (NouvelleFermeService::etapes()), in
// the order it is set up; each step opens the page that does it, when this account can open it.
export default function MiseEnRoute({ auth, farm, etapes, faites, total, peutModifier = false }) {
    const peutOuvrir = (domaine) => (domaine === 'admin' ? auth.user.role === 'super_admin' : peutConsulter(auth.user, domaine));
    const pret = faites === total;
    const masquee = !!farm.mise_en_route_masquee_at;
    // A step the farm has no use for is passed (counted as done), and can be taken back.
    const passer = (cle) => router.post(route('farms.mise-en-route.passer', [farm.id, cle]), {}, { preserveScroll: true });

    return (
        <AuthenticatedLayout
            user={auth.user}
            header={
                <div>
                    <h2 className="font-bold text-2xl text-gray-900 tracking-tight leading-tight">Mise en route — {farm.name}</h2>
                    <p className="text-sm font-bold text-gray-500">Ce qu'il faut pour faire tourner la ferme, dans l'ordre.</p>
                </div>
            }
        >
            <Head title="Mise en route" />

            <div className="py-8">
                <div className="max-w-3xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
                    <div className={`rounded-2xl border p-5 ${pret ? 'border-emerald-200 bg-emerald-50' : 'border-amber-200 bg-amber-50'}`}>
                        <div className={`font-black text-lg ${pret ? 'text-emerald-900' : 'text-amber-900'}`}>
                            {pret ? 'La ferme est prête.' : `${faites} étape${faites > 1 ? 's' : ''} sur ${total}`}
                        </div>
                        <div className="mt-2 h-2 rounded-full bg-white overflow-hidden">
                            <div className={`h-full ${pret ? 'bg-emerald-500' : 'bg-amber-500'}`} style={{ width: `${total ? (faites / total) * 100 : 0}%` }} />
                        </div>
                        {!pret && <p className="text-sm text-amber-800 mt-2">Les étapes « facultatives » ne comptent pas ; une étape dont la ferme n'a pas besoin se passe.</p>}
                        {peutModifier && (masquee || !pret) && (
                            <div className="mt-3 flex flex-wrap items-center gap-3 text-sm">
                                <span className="text-gray-600">{masquee ? "Plus rappelée sur l'accueil." : "Rappelée sur l'accueil tant qu'elle n'est pas finie."}</span>
                                <Link href={route('farms.mise-en-route.masquer', farm.id)} method="post" as="button" data={{ masquer: !masquee }} preserveScroll
                                    className="font-bold text-primary-700 hover:text-primary-900">{masquee ? "Réafficher sur l'accueil" : "Ne plus afficher sur l'accueil"}</Link>
                            </div>
                        )}
                    </div>

                    <ol className="space-y-3">
                        {etapes.map((e, i) => {
                            const ouvrable = peutOuvrir(e.domaine);
                            const contenu = (
                                <>
                                    <span className={`shrink-0 h-8 w-8 rounded-full flex items-center justify-center text-sm font-black ${e.fait ? 'bg-emerald-500 text-white' : e.passee ? 'bg-gray-300 text-white' : 'bg-gray-100 text-gray-500'}`}>
                                        {e.fait ? '✓' : e.passee ? '–' : i + 1}
                                    </span>
                                    <span className="flex-1 min-w-0">
                                        <span className="flex flex-wrap items-center gap-2">
                                            <span className="font-black text-gray-900">{e.titre}</span>
                                            {e.optionnel && <span className="text-[10px] font-bold uppercase tracking-wide text-gray-400">facultatif</span>}
                                            {e.passee && <span className="text-[10px] font-bold uppercase tracking-wide text-gray-500">passée</span>}
                                        </span>
                                        <span className={`block text-sm font-semibold ${e.fait ? 'text-emerald-700' : e.passee ? 'text-gray-500' : 'text-amber-700'}`}>{e.etat}</span>
                                        <span className="block text-xs text-gray-500 mt-0.5">{e.aide}</span>
                                    </span>
                                    {ouvrable && <span className="shrink-0 text-sm font-bold text-primary-700">{e.fait ? 'Voir' : 'Faire'} →</span>}
                                </>
                            );
                            const cls = `flex items-start gap-3 rounded-2xl border border-gray-100 p-4 shadow-sm ${e.passee ? 'bg-gray-50' : 'bg-white'}`;
                            return (
                                <li key={e.cle}>
                                    {ouvrable
                                        ? <Link href={route(e.route, e.params)} className={`${cls} hover:border-primary-300 transition-colors`}>{contenu}</Link>
                                        : <div className={cls}>{contenu}</div>}
                                    {peutModifier && !e.fait && (
                                        <div className="text-right mt-1 pr-2">
                                            <button type="button" onClick={() => passer(e.cle)} className="text-xs font-semibold text-gray-500 hover:text-gray-800">
                                                {e.passee ? 'Reprendre cette étape' : "Passer — la ferme n'en a pas besoin"}
                                            </button>
                                        </div>
                                    )}
                                </li>
                            );
                        })}
                    </ol>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
