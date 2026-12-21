import { useEffect, useState } from 'react';
import { Head, Link, router, useForm } from '@inertiajs/react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import Pagination from '@/Components/Pagination';
import ToggleSwitch from '@/Components/ToggleSwitch';
import { ouvrirNotification, quand } from '@/Components/NotificationBell';
import { activerPush, desactiverPush, estInstallee, estIOS, etatPush, installer, onPwaChange, peutInstaller } from '@/utils/pwa';

// Every notification of the account (NotificationService), and its settings: the app installed
// on this device, phone notifications on this device, and the kinds it wants on its phone.
export default function Index({ auth, notifications, types, push }) {
    const nonLues = notifications.data.some((n) => !n.lue);

    return (
        <AuthenticatedLayout user={auth.user} header={<h2 className="font-bold text-2xl text-gray-900 tracking-tight leading-tight">Notifications</h2>}>
            <Head title="Notifications" />
            <div className="py-6 sm:py-8">
                <div className="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8 grid gap-6 lg:grid-cols-[1fr_22rem] items-start">
                    <section className="bg-white rounded-2xl shadow-sm border border-gray-100 overflow-hidden">
                        <div className="flex items-center justify-between px-5 py-4 border-b border-gray-100">
                            <span className="text-sm font-black text-gray-800">Reçues</span>
                            {nonLues && (
                                <Link href={route('notifications.tout-lu')} method="post" as="button" preserveScroll className="text-xs font-bold text-primary-700 hover:underline">
                                    Tout marquer comme lu
                                </Link>
                            )}
                        </div>
                        {notifications.data.length === 0 && (
                            <p className="px-5 py-12 text-center text-sm text-gray-400">
                                Aucune notification pour l'instant. Elles arrivent ici, et sur votre téléphone si vous les activez.
                            </p>
                        )}
                        {notifications.data.map((n) => (
                            <button
                                key={n.id}
                                type="button"
                                onClick={() => ouvrirNotification(n)}
                                className={`w-full text-left px-5 py-4 border-b border-gray-50 hover:bg-primary-50 flex gap-3 ${n.lue ? '' : 'bg-primary-50/50'}`}
                            >
                                <span className={`mt-1.5 shrink-0 w-2 h-2 rounded-full ${n.lue ? 'bg-transparent' : 'bg-primary-600'}`} />
                                <span className="min-w-0 flex-1">
                                    <span className={`block text-sm ${n.lue ? 'font-semibold text-gray-600' : 'font-black text-gray-800'}`}>{n.titre}</span>
                                    <span className="block text-sm text-gray-500 mt-0.5">{n.texte}</span>
                                    <span className="block text-[11px] text-gray-400 mt-1">{quand(n.date)}</span>
                                </span>
                            </button>
                        ))}
                        <Pagination paginator={notifications} />
                    </section>

                    <aside className="space-y-6">
                        <Appareil push={push} />
                        <Preferences types={types} pushActif={!!push.cle_publique} />
                    </aside>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}

// This device: install the app, turn its phone notifications on or off, send a test.
function Appareil({ push }) {
    const [installable, setInstallable] = useState(peutInstaller());
    const [installee, setInstallee] = useState(false);
    const [etat, setEtat] = useState(null);
    const [occupe, setOccupe] = useState(false);
    const [erreur, setErreur] = useState(null);

    useEffect(() => {
        setInstallee(estInstallee());
        etatPush().then(setEtat);
        return onPwaChange(() => setInstallable(peutInstaller()));
    }, []);

    const basculer = async () => {
        setOccupe(true);
        setErreur(null);
        try {
            const nouvel = etat === 'actif' ? await desactiverPush() : await activerPush(push.cle_publique);
            setEtat(nouvel);
            router.reload({ only: ['push'] });
        } catch (e) {
            setErreur("Ce navigateur n'a pas pu activer les notifications.");
        } finally {
            setOccupe(false);
        }
    };

    const ios = estIOS();

    return (
        <section className="bg-white rounded-2xl shadow-sm border border-gray-100 p-5 space-y-4">
            <div>
                <div className="text-sm font-black text-gray-800">Application</div>
                {installee ? (
                    <p className="text-sm text-green-700 mt-1">L'application est installée sur cet appareil.</p>
                ) : installable ? (
                    <>
                        <p className="text-sm text-gray-500 mt-1">Installez Manafie Agriculture : elle s'ouvre depuis l'écran d'accueil, sans la barre du navigateur.</p>
                        <button type="button" onClick={() => installer().then(() => setInstallee(estInstallee()))} className="mt-3 w-full px-4 py-2.5 rounded-xl bg-primary-600 text-white text-sm font-bold hover:bg-primary-700">
                            Installer l'application
                        </button>
                    </>
                ) : ios ? (
                    <p className="text-sm text-gray-500 mt-1">Sur iPhone : touchez <b>Partager</b> (le carré avec la flèche) dans Safari, puis <b>« Sur l'écran d'accueil »</b>. Les notifications ne marchent sur iPhone qu'une fois l'application installée ainsi.</p>
                ) : (
                    <p className="text-sm text-gray-500 mt-1">Pour l'installer, utilisez le menu du navigateur : « Installer l'application » ou « Ajouter à l'écran d'accueil ».</p>
                )}
            </div>

            <div className="pt-4 border-t border-gray-100">
                <div className="text-sm font-black text-gray-800">Notifications sur cet appareil</div>
                {!push.cle_publique ? (
                    <p className="text-sm text-gray-500 mt-1">Les notifications téléphone ne sont pas encore configurées sur ce serveur. Elles restent dans la cloche.</p>
                ) : etat === 'non_supporte' ? (
                    <p className="text-sm text-gray-500 mt-1">{ios ? "Installez d'abord l'application sur l'écran d'accueil (ci-dessus), puis ouvrez-la et revenez ici." : 'Ce navigateur ne reçoit pas de notifications.'}</p>
                ) : etat === 'refuse' ? (
                    <p className="text-sm text-amber-700 mt-1">Les notifications sont bloquées pour ce site. Autorisez-les dans les réglages du navigateur (le cadenas à côté de l'adresse), puis revenez ici.</p>
                ) : (
                    <>
                        <p className="text-sm text-gray-500 mt-1">
                            {etat === 'actif' ? 'Activées : elles arrivent même application fermée.' : 'Recevez les notifications sur ce téléphone ou cet ordinateur, même application fermée.'}
                        </p>
                        <button
                            type="button"
                            disabled={occupe || etat === null}
                            onClick={basculer}
                            className={`mt-3 w-full px-4 py-2.5 rounded-xl text-sm font-bold disabled:opacity-50 ${etat === 'actif' ? 'border-2 border-gray-200 text-gray-600 hover:bg-gray-50' : 'bg-primary-600 text-white hover:bg-primary-700'}`}
                        >
                            {occupe ? '…' : etat === 'actif' ? 'Désactiver sur cet appareil' : 'Activer les notifications'}
                        </button>
                        {etat === 'actif' && (
                            <Link href={route('notifications.test')} method="post" as="button" preserveScroll className="mt-2 w-full px-4 py-2 rounded-xl text-sm font-bold text-primary-700 hover:bg-primary-50">
                                Envoyer une notification de test
                            </Link>
                        )}
                        {erreur && <p className="text-xs text-red-600 mt-2">{erreur}</p>}
                    </>
                )}
                {push.appareils > 0 && <p className="text-xs text-gray-400 mt-2">{push.appareils} appareil(s) reçoivent vos notifications.</p>}
            </div>
        </section>
    );
}

// The kinds this account receives; each can be kept off the phone (the bell keeps them all).
function Preferences({ types, pushActif }) {
    const { data, setData, put, processing, isDirty } = useForm({
        push_off: types.filter((t) => !t.push).map((t) => t.type),
    });
    const basculer = (type) => setData('push_off', data.push_off.includes(type) ? data.push_off.filter((t) => t !== type) : [...data.push_off, type]);

    return (
        <section className="bg-white rounded-2xl shadow-sm border border-gray-100 p-5">
            <div className="text-sm font-black text-gray-800">Ce que vous recevez</div>
            <p className="text-xs text-gray-500 mt-1">
                Selon votre accès. Tout arrive dans la cloche ; décochez ce que vous ne voulez pas sur votre téléphone.
            </p>
            {types.length === 0 && <p className="text-sm text-gray-400 mt-4">Votre compte ne reçoit aucune notification.</p>}
            <ul className="mt-4 space-y-3">
                {types.map((t) => (
                    <li key={t.type} className="flex items-start justify-between gap-3">
                        <span className="min-w-0">
                            <span className="block text-sm font-bold text-gray-700">{t.label}</span>
                            <span className="block text-xs text-gray-400">{t.description}{t.heure ? ` Chaque jour à ${t.heure.replace(':', 'h')}.` : ''}</span>
                        </span>
                        <span className="shrink-0 pt-0.5" title={pushActif ? 'Sur le téléphone' : ''}>
                            <ToggleSwitch checked={!data.push_off.includes(t.type)} onChange={() => basculer(t.type)} disabled={!pushActif} />
                        </span>
                    </li>
                ))}
            </ul>
            {pushActif && types.length > 0 && (
                <button type="button" disabled={!isDirty || processing} onClick={() => put(route('notifications.preferences'), { preserveScroll: true })} className="mt-4 w-full px-4 py-2.5 rounded-xl bg-gray-900 text-white text-sm font-bold disabled:opacity-40">
                    Enregistrer
                </button>
            )}
        </section>
    );
}
