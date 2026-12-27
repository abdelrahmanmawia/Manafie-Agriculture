// After a deploy (or a new `vite build`) the page's files get new names and the old ones are
// gone: a tab or an installed app left open still asks for the old ones, and the next page it
// opens fails ("Failed to fetch dynamically imported module") — nothing happens on the click.
// Reloading takes the new version. Once only: if the file is still missing a moment after a
// reload, the error is a real one and is let through rather than reloading forever.
const CLE = 'rechargement-nouvelle-version';
const DELAI_MS = 10000;
let enCours = false;

export function rechargerPourNouvelleVersion() {
    let dernier = 0;
    try {
        dernier = Number(window.sessionStorage.getItem(CLE) || 0);
    } catch {
        // storage unavailable: setItem below fails too, and no reload is tried
    }
    if (Date.now() - dernier < DELAI_MS) return false;
    try {
        window.sessionStorage.setItem(CLE, String(Date.now()));
    } catch {
        return false; // no way to remember it: don't risk a reload loop
    }
    enCours = true;
    window.location.reload();
    return true;
}

// A page module (or one of its pieces) that can't be loaded: reload if that's the cause.
export async function chargerPage(charger) {
    try {
        const page = await charger();
        // Vite's signal below already started the reload: its load comes back empty.
        if (page === undefined && enCours) return new Promise(() => {});
        return page;
    } catch (erreur) {
        if (rechargerPourNouvelleVersion()) return new Promise(() => {}); // the reload takes over
        throw erreur;
    }
}

// Vite's own signal when a piece a page needs fails to load.
window.addEventListener('vite:preloadError', (event) => {
    if (rechargerPourNouvelleVersion()) event.preventDefault();
});
