// What the user typed and hasn't saved yet, without each form having to say so: a field changed
// by the user (a trusted input/change event, or an option picked in a SearchSelect) marks the
// <form> it is in — or, outside a form, the modal it is in (Modal.jsx sets data-garde) — with
// data-modifie. A successful save (any visit other than GET) forgets every mark; a form or modal
// that closes takes its mark with it. Filter bars and search fields don't count: type="search",
// or a form marked data-sans-garde.
//
// GardeSaisie (in the layout) asks before a visit to another page, and the browser before the tab
// closes; Modal.jsx asks before its backdrop or Escape closes it.

let installe = false;
let methodeEnCours = 'get';

const marquer = (el) => {
    if (!(el instanceof Element)) return;
    if (el.closest('[data-sans-garde]')) return;
    if (el.matches?.('input[type="search"], input[type="hidden"]')) return;
    const zone = el.closest('form, [data-garde]');
    if (zone) zone.setAttribute('data-modifie', '');
};

export function installerSuiviSaisie(router) {
    if (installe || typeof document === 'undefined') return;
    installe = true;
    const surChamp = (e) => {
        if (!e.isTrusted) return;
        marquer(e.target);
    };
    document.addEventListener('input', surChamp, true);
    document.addEventListener('change', surChamp, true);
    // A SearchSelect option picked with the mouse fires no input event.
    document.addEventListener('click', (e) => {
        if (!e.isTrusted || !(e.target instanceof Element)) return;
        const option = e.target.closest('[role="option"]');
        if (option) marquer(option);
    }, true);
    router.on('start', (e) => { methodeEnCours = e.detail.visit.method; });
    router.on('success', () => {
        if (methodeEnCours !== 'get') oublierSaisie();
    });
    window.addEventListener('beforeunload', (e) => {
        if (!saisieEnCours()) return;
        e.preventDefault();
        e.returnValue = '';
    });
}

export const saisieEnCours = (racine = document) =>
    !!(racine.matches?.('[data-modifie]') || racine.querySelector?.('[data-modifie]'));

export function oublierSaisie(racine = document) {
    racine.removeAttribute?.('data-modifie');
    racine.querySelectorAll?.('[data-modifie]').forEach((el) => el.removeAttribute('data-modifie'));
}
