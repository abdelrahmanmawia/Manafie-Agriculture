// What's wrong with a CIN as it's typed — the same checks as App\Rules\CinMarocain on the server:
// one or two letters then digits (refused otherwise), and 7 or 8 characters with at most 6 digits
// (anything else is asked to be confirmed). Empty is fine.
// Where a worker's card stands, as the office checked it (EmployeeController::STATUTS_CARTE).
export const STATUTS_CARTE = {
    conforme: { label: 'Conforme', classe: 'bg-green-50 text-green-700' },
    a_refaire: { label: 'À refaire', classe: 'bg-amber-50 text-amber-700' },
    absente: { label: 'Pas de carte', classe: 'bg-red-50 text-red-700' },
};

export function cinNormalise(valeur) {
    return (valeur || '').trim().toUpperCase().replace(/[\s.\-/]+/g, '');
}

export function cinEtat(valeur) {
    const cin = cinNormalise(valeur);
    if (cin === '') return null;
    if (!/^[A-Z]{1,2}[0-9]{1,8}$/.test(cin)) {
        return { ok: false, bloquant: true, message: 'Une ou deux lettres, puis des chiffres seulement (ex. Z123456).' };
    }
    const chiffres = cin.replace(/^[A-Z]+/, '').length;
    if (chiffres > 6) {
        return { ok: false, bloquant: false, message: `${chiffres} chiffres après les lettres : une carte en a au plus 6. Vérifiez-le sur la carte.` };
    }
    if (cin.length < 7) {
        return { ok: false, bloquant: false, message: `Court (${cin.length} caractères) : une carte en a en général 7 ou 8. Vérifiez-le sur la carte.` };
    }
    return { ok: true, message: '✓ Format de CIN valide' };
}

export default function CinHint({ value, error }) {
    const etat = cinEtat(value);
    if (error && !etat?.ok) return <div className="text-red-500 text-xs mt-1">{error}</div>;
    if (!etat) return null;
    return <div className={`text-xs mt-1 ${etat.ok ? 'text-green-700' : etat.bloquant ? 'text-red-600' : 'text-amber-700'}`}>{etat.message}</div>;
}
