// Keyboard shortcuts on a computer. "N" presses the page's main "new" button — the one marked
// data-raccourci="n" (Nouvelle sortie, Nouvelle facture, Nouveau produit…), which shows a small
// "N" from 1024px (app.css). Ctrl+K / ⌘K and "/" open the search (RechercheGlobale), Escape
// closes a window. None of them while typing in a field or with a window open.

const enSaisie = () => {
    const el = document.activeElement;
    return !!el && (el.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(el.tagName));
};

// A window on screen (the phone menu stays in the page, hidden or slid away, when closed).
const fenetreOuverte = () => [...document.querySelectorAll('[role="dialog"], [role="alertdialog"]')].some((d) => {
    const r = d.getBoundingClientRect();
    return r.width > 0 && r.height > 0 && r.right > 0 && r.left < window.innerWidth && getComputedStyle(d).visibility !== 'hidden';
});

let installe = false;

export function installerRaccourcis() {
    if (installe || typeof window === 'undefined') return;
    installe = true;
    window.addEventListener('keydown', (e) => {
        if (e.defaultPrevented || e.ctrlKey || e.metaKey || e.altKey || e.repeat) return;
        if (e.key !== 'n' && e.key !== 'N') return;
        if (enSaisie() || fenetreOuverte()) return;
        const bouton = [...document.querySelectorAll('[data-raccourci="n"]')]
            .find((b) => b.offsetParent !== null && !b.disabled);
        if (!bouton) return;
        e.preventDefault();
        bouton.click();
    });
}
