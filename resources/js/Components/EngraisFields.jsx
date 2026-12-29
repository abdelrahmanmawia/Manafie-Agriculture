import InputLabel from '@/Components/InputLabel';
import InputError from '@/Components/InputError';

// Same list as CompositionEngraisService::ELEMENTS.
export const ELEMENTS = [
    ['N', 'N'], ['P2O5', 'P₂O₅'], ['K2O', 'K₂O'], ['CaO', 'CaO'], ['MgO', 'MgO'], ['SO3', 'SO₃'],
    ['Fe', 'Fe'], ['Zn', 'Zn'], ['Mn', 'Mn'], ['B', 'B'], ['Cu', 'Cu'], ['Mo', 'Mo'],
];
const MAJEURS = 6;

/** The form's composition: every element as a field ('' when absent), so clearing one is sent. */
export const compositionForm = (composition) => Object.fromEntries(ELEMENTS.map(([code]) => [code, composition?.[code] ?? '']));

/** "N 15,5 · CaO 26" */
export const libelleComposition = (composition) => ELEMENTS
    .filter(([code]) => Number(composition?.[code]) > 0)
    .map(([code, label]) => `${label} ${String(Number(composition[code])).replace('.', ',')}`)
    .join(' · ');

// A fertiliser's content in % by weight (as on its label), and a liquid's density: only for a
// category marked engrais. Suivi des engrais turns its sorties into units per bloc from them.
export default function EngraisFields({ idPrefix, category, form, unitType }) {
    if (!category?.is_engrais) return null;
    const composition = form.data.composition ?? {};
    const total = ELEMENTS.reduce((t, [code]) => t + (Number(composition[code]) || 0), 0);
    const set = (code, valeur) => form.setData('composition', { ...compositionForm(composition), [code]: valeur });
    const champ = (code, label) => (
        <div key={code}>
            <label htmlFor={`${idPrefix}_comp_${code}`} className="block text-xs font-bold text-gray-600">{label} %</label>
            <input
                id={`${idPrefix}_comp_${code}`}
                type="number" inputMode="decimal" step="0.01" min="0" max="100"
                className="mt-1 block w-full rounded-md border-gray-300 text-sm"
                value={composition[code] ?? ''}
                onChange={(e) => set(code, e.target.value)}
            />
        </div>
    );

    return (
        <div className="bg-emerald-50/60 rounded-xl p-4 space-y-3">
            <div>
                <p className="text-sm font-bold text-gray-700">Composition (% du poids, comme sur l'étiquette)</p>
                <p className="text-xs text-gray-500">Ex. N.P.K 10-30-10 : N 10, P₂O₅ 30, K₂O 10. Laissez vide ce qui n'y est pas.</p>
            </div>
            <div className="grid grid-cols-3 sm:grid-cols-6 gap-2">{ELEMENTS.slice(0, MAJEURS).map(([c, l]) => champ(c, l))}</div>
            <details>
                <summary className="text-xs font-bold text-emerald-800 cursor-pointer">Oligo-éléments (Fe, Zn, Mn, B, Cu, Mo)</summary>
                <div className="grid grid-cols-3 sm:grid-cols-6 gap-2 mt-2">{ELEMENTS.slice(MAJEURS).map(([c, l]) => champ(c, l))}</div>
            </details>
            {total > 100 && <p className="text-xs font-bold text-red-700">Total {String(Math.round(total * 100) / 100).replace('.', ',')} % : plus de 100 %, vérifiez l'étiquette.</p>}
            <InputError message={form.errors.composition} />
            {unitType === 'liters' && (
                <div className="max-w-xs">
                    <InputLabel htmlFor={`${idPrefix}_densite`} value="Densité (kg/L)" />
                    <input
                        id={`${idPrefix}_densite`}
                        type="number" inputMode="decimal" step="0.001" min="0.5" max="3"
                        className="mt-1 block w-full rounded-md border-gray-300 text-sm"
                        value={form.data.densite ?? ''}
                        onChange={(e) => form.setData('densite', e.target.value)}
                        placeholder="Ex : 1,38"
                    />
                    <p className="text-[11px] text-gray-500 mt-1">Compté en litres : sans densité, ses unités ne sont pas calculées.</p>
                    <InputError message={form.errors.densite} className="mt-1" />
                </div>
            )}
        </div>
    );
}
