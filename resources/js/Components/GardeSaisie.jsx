import { useEffect, useRef } from 'react';
import { router } from '@inertiajs/react';
import { useConfirm } from '@/Components/ConfirmDialog';
import { installerSuiviSaisie, oublierSaisie, saisieEnCours } from '@/utils/saisieEnCours';

// Asks before leaving a page whose form the user has typed in and not saved (utils/saisieEnCours):
// a link, the sidebar or the bottom bar; the browser itself asks before the tab closes. Only page
// visits ask — saves, partial reloads (the bell) and the page's own filters on the same page don't.
export default function GardeSaisie() {
    const [confirmer, confirmDialog] = useConfirm();
    const passer = useRef(false);

    useEffect(() => {
        installerSuiviSaisie(router);
        return router.on('before', (event) => {
            const visite = event.detail.visit;
            if (passer.current) {
                passer.current = false;
                return undefined;
            }
            if (visite.method !== 'get' || visite.only?.length || visite.except?.length) return undefined;
            if (visite.url.pathname === window.location.pathname) return undefined;
            if (!saisieEnCours()) return undefined;
            confirmer({
                titre: 'Quitter sans enregistrer ?',
                message: "Ce que vous avez saisi sur cette page n'est pas enregistré et sera perdu.",
                bouton: 'Quitter sans enregistrer',
                danger: true,
            }).then((ok) => {
                if (!ok) return;
                oublierSaisie();
                passer.current = true;
                router.visit(visite.url.href, {
                    method: visite.method,
                    data: visite.data,
                    replace: visite.replace,
                    preserveScroll: visite.preserveScroll,
                    preserveState: visite.preserveState,
                    headers: visite.headers,
                });
            });
            return false;
        });
    }, [confirmer]);

    return confirmDialog;
}
