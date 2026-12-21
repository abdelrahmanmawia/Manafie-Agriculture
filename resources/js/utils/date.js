// Dates shown in the app, in one place (they were redefined page by page).
// Read from the string's own "YYYY-MM-DD" when it has one, so a date never moves a day
// with the browser's time zone (new Date('2026-12-21') is midnight UTC).
const MOIS_COURTS = ['janv.', 'févr.', 'mars', 'avr.', 'mai', 'juin', 'juil.', 'août', 'sept.', 'oct.', 'nov.', 'déc.'];

function parties(valeur) {
    if (!valeur) return null;
    const m = String(valeur).match(/^(\d{4})-(\d{2})-(\d{2})/);
    if (m) return [Number(m[1]), Number(m[2]), Number(m[3])];
    const d = new Date(valeur);
    return Number.isNaN(d.getTime()) ? null : [d.getFullYear(), d.getMonth() + 1, d.getDate()];
}

/** "21/12/2026" */
export function dateFr(valeur, vide = '') {
    const p = parties(valeur);
    return p ? `${String(p[2]).padStart(2, '0')}/${String(p[1]).padStart(2, '0')}/${p[0]}` : vide;
}

/** "21 déc. 2026" */
export function dateCourte(valeur, vide = '—') {
    const p = parties(valeur);
    return p ? `${String(p[2]).padStart(2, '0')} ${MOIS_COURTS[p[1] - 1]} ${p[0]}` : vide;
}
