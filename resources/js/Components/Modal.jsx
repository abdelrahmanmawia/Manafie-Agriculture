import { Fragment, useEffect, useRef, useState } from 'react';
import { Dialog, Transition } from '@headlessui/react';
import { saisieEnCours } from '@/utils/saisieEnCours';
import { ouvrirFenetre } from '@/utils/retourFenetre';

export default function Modal({ children, show = false, maxWidth = '2xl', closeable = true, onClose = () => {} }) {
    const panneau = useRef(null);
    // The backdrop or Escape closing a form the user has typed in asks first (utils/saisieEnCours);
    // the modal's own Annuler/close buttons call onClose themselves and don't.
    const [demande, setDemande] = useState(false);
    useEffect(() => { if (!show) setDemande(false); }, [show]);

    const close = () => {
        if (!closeable) return;
        if (demande) {
            setDemande(false);
            return;
        }
        if (panneau.current && saisieEnCours(panneau.current)) {
            setDemande(true);
            return;
        }
        onClose();
    };

    // The phone's back button closes it the same way (utils/retourFenetre).
    const surRetour = useRef(null);
    surRetour.current = () => {
        if (!closeable) return false;
        if (panneau.current && saisieEnCours(panneau.current)) {
            setDemande(true);
            return false;
        }
        onClose();
        return true;
    };
    useEffect(() => {
        if (!show) return undefined;
        return ouvrirFenetre(() => surRetour.current());
    }, [show]);

    const maxWidthClass = {
        sm: 'sm:max-w-sm',
        md: 'sm:max-w-md',
        lg: 'sm:max-w-lg',
        xl: 'sm:max-w-xl',
        '2xl': 'sm:max-w-2xl',
        '3xl': 'sm:max-w-3xl',
    }[maxWidth];

    return (
        <Transition show={show} as={Fragment} leave="duration-200">
            <Dialog as="div" id="modal" className="relative z-50" onClose={close}>
                <Transition.Child
                    as={Fragment}
                    enter="ease-out duration-300"
                    enterFrom="opacity-0"
                    enterTo="opacity-100"
                    leave="ease-in duration-200"
                    leaveFrom="opacity-100"
                    leaveTo="opacity-0"
                >
                    <div className="fixed inset-0 bg-gray-500/75" />
                </Transition.Child>

                {/* This scroll wrapper is a SIBLING of the backdrop above, not its parent —
                    both are independently "fixed inset-0". Nesting the backdrop inside the
                    scrolling container (as a previous version of this component did) let the
                    two drift out of sync: the backdrop stopped covering the viewport partway
                    down once the panel content made this container scroll, leaving a plain
                    white strip with the page showing through, undimmed, below that point. This
                    two-sibling structure is Headless UI's own documented pattern specifically
                    to avoid that. The inner flex div (not this one) centers the panel — putting
                    items-center directly on the overflow-y-auto container instead clips and
                    hard-locks out any content above the vertical midpoint once the panel is
                    taller than the viewport, with no way to scroll up to it. */}
                <div className="fixed inset-0 overflow-y-auto">
                    <div className="flex min-h-full items-center justify-center px-3 py-4 sm:px-0 sm:py-6">
                        <Transition.Child
                            as={Fragment}
                            enter="ease-out duration-300"
                            enterFrom="opacity-0 translate-y-4 sm:translate-y-0 sm:scale-95"
                            enterTo="opacity-100 translate-y-0 sm:scale-100"
                            leave="ease-in duration-200"
                            leaveFrom="opacity-100 translate-y-0 sm:scale-100"
                            leaveTo="opacity-0 translate-y-4 sm:translate-y-0 sm:scale-95"
                        >
                            <Dialog.Panel
                                ref={panneau}
                                data-garde=""
                                className={`relative w-full bg-white rounded-2xl sm:rounded-lg overflow-hidden shadow-xl transform transition-all sm:mx-auto ${maxWidthClass}`}
                            >
                                {children}
                                {demande && (
                                    <div className="absolute inset-0 z-10 bg-white/90 backdrop-blur-[1px] p-4">
                                        <div role="alertdialog" aria-labelledby="fermer-sans-enregistrer" className="sticky top-4 mx-auto max-w-sm rounded-2xl border border-amber-200 bg-white shadow-lg p-5">
                                            <p id="fermer-sans-enregistrer" className="font-black text-gray-900">Fermer sans enregistrer ?</p>
                                            <p className="mt-1 text-sm text-gray-600">Ce que vous avez saisi n'est pas enregistré et sera perdu.</p>
                                            <div className="mt-4 flex flex-wrap justify-end gap-2">
                                                <button type="button" onClick={() => setDemande(false)}
                                                    className="px-4 py-2.5 rounded-xl border border-gray-300 bg-white text-sm font-bold text-gray-700 hover:bg-gray-50">
                                                    Continuer la saisie
                                                </button>
                                                <button type="button" onClick={() => { setDemande(false); onClose(); }}
                                                    className="px-4 py-2.5 rounded-xl bg-red-600 text-sm font-bold text-white hover:bg-red-700">
                                                    Fermer sans enregistrer
                                                </button>
                                            </div>
                                        </div>
                                    </div>
                                )}
                            </Dialog.Panel>
                        </Transition.Child>
                    </div>
                </div>
            </Dialog>
        </Transition>
    );
}
