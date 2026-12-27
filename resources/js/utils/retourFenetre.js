import { router } from '@inertiajs/react';

// The phone's back button (or the browser's) closes the window on screen — a form, the menu, the
// search — instead of leaving the page behind it and losing what was typed there. Each open
// window adds a history entry of the same address (pushState, tagged with its token); back takes
// it off, and this listener — added before Inertia's own, which would reload
// the page's component — asks the window to close. A window that refuses (a form typed in asks
// "Fermer sans enregistrer ?") gets its entry back. A window closed another way (its ✕, a save)
// takes its own entry off, unseen by Inertia.
// On window, popstate listeners run in the order they were added, capture or not: this one must
// be added before Inertia's, so app.jsx imports this file before the app starts.

let installe = false;
let ignorer = 0;
let pile = [];
let compteur = 0;

const marquer = (entree) => history.pushState({ ...(history.state || {}), __fenetre: entree.token }, '', entree.href);

function installer() {
    if (installe || typeof window === 'undefined') return;
    installe = true;
    window.addEventListener('popstate', (e) => {
        if (ignorer > 0) {
            ignorer -= 1;
            e.stopImmediatePropagation();
            return;
        }
        const entree = pile[pile.length - 1];
        if (!entree) return;
        e.stopImmediatePropagation();
        pile.pop();
        if (entree.fermer() === false) {
            pile.push(entree);
            marquer(entree);
        }
    });
    // A visit while a window is open (a save that comes back to the same page) rewrites the
    // entry: tag it again; one that moves to another page leaves the windows' entries behind.
    const retaguer = () => {
        const entree = pile[pile.length - 1];
        if (!entree) return;
        if (location.href === entree.href) {
            if (history.state?.__fenetre !== entree.token) history.replaceState({ ...(history.state || {}), __fenetre: entree.token }, '', location.href);
        } else {
            pile = [];
        }
    };
    // (Inertia rewrites the current entry at the start of every visit too: a link in the menu.)
    router.on('start', retaguer);
    router.on('finish', retaguer);
    router.on('navigate', retaguer);
}

/**
 * A window opened: `fermer()` is called on back and closes it (returns false to stay open).
 * Returns the function to call when it closes, whatever closed it.
 */
export function ouvrirFenetre(fermer) {
    const entree = { token: ++compteur, href: location.href, fermer };
    marquer(entree);
    pile.push(entree);
    return () => {
        const i = pile.indexOf(entree);
        if (i === -1) return; // closed by back: its entry is already gone
        pile.splice(i, 1);
        if (i === pile.length && history.state?.__fenetre === entree.token) {
            ignorer += 1;
            history.back();
        }
    };
}

installer();
