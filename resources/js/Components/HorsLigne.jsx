import { useEffect, useState } from 'react';
import { router } from '@inertiajs/react';

// Says plainly when the network is gone, instead of a click that does nothing: a band while the
// phone is offline ("nothing is saved until it comes back"), a short "Connexion rétablie" when it
// does, and — when a visit or a save fails for want of network — that it wasn't done and what was
// typed is still there. A page loaded from scratch offline gets public/offline.html (sw.js).
export default function HorsLigne() {
    const [enLigne, setEnLigne] = useState(() => (typeof navigator === 'undefined' ? true : navigator.onLine));
    const [echec, setEchec] = useState(false);
    const [retour, setRetour] = useState(false);

    useEffect(() => {
        let minuteur;
        const horsLigne = () => {
            setEnLigne(false);
            setRetour(false);
        };
        const revenu = () => {
            setEnLigne(true);
            setEchec(false);
            setRetour(true);
            clearTimeout(minuteur);
            minuteur = setTimeout(() => setRetour(false), 3000);
        };
        window.addEventListener('offline', horsLigne);
        window.addEventListener('online', revenu);
        // A visit with no answer at all (axios without a response) is the network, not the server.
        const off = router.on('exception', (event) => {
            if (event.detail.exception?.response) return undefined;
            setEchec(true);
            return false; // handled: no uncaught error behind it
        });
        const offSucces = router.on('success', () => setEchec(false));
        return () => {
            window.removeEventListener('offline', horsLigne);
            window.removeEventListener('online', revenu);
            off();
            offSucces();
            clearTimeout(minuteur);
        };
    }, []);

    if (retour && enLigne) {
        return (
            <div role="status" className="fixed top-16 inset-x-2 sm:left-auto sm:right-4 sm:w-96 z-[60] rounded-xl bg-green-600 text-white text-sm font-semibold px-4 py-2.5 shadow-lg">
                Connexion rétablie.
            </div>
        );
    }
    if (enLigne && !echec) return null;

    return (
        <div role="alert" className="fixed top-16 inset-x-2 sm:left-auto sm:right-4 sm:w-96 z-[60] rounded-xl bg-amber-50 border border-amber-300 text-amber-900 text-sm px-4 py-3 shadow-lg">
            <div className="flex items-start gap-3">
                <svg className="w-5 h-5 shrink-0 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M18.364 5.636a9 9 0 010 12.728M5.636 18.364a9 9 0 010-12.728M15.536 8.464a5 5 0 010 7.072M8.464 15.536a5 5 0 010-7.072M3 3l18 18" />
                </svg>
                <div className="min-w-0 flex-1">
                    <p className="font-bold">Pas de connexion internet</p>
                    <p className="mt-0.5 text-xs">
                        {echec
                            ? "L'action n'a pas été faite. Ce que vous avez saisi est toujours là : réessayez quand le réseau revient."
                            : "Rien n'est enregistré tant qu'elle ne revient pas."}
                    </p>
                </div>
                {echec && enLigne && (
                    <button type="button" onClick={() => setEchec(false)} className="shrink-0 text-xs font-bold underline">OK</button>
                )}
            </div>
        </div>
    );
}
