import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head } from '@inertiajs/react';
import { useState } from 'react';
import { peutSaisir } from '@/utils/acces';

export default function Badges({ auth, employees, enterprises }) {
    // Changed by the pointeur (Pointage saisie); everyone else only consults.
    const canWrite = peutSaisir(auth.user, 'pointage');
    const [selected, setSelected] = useState(new Set());
    const [recherche, setRecherche] = useState('');
    const q = recherche.trim().toLowerCase();
    const affiches = q
        ? employees.filter(e => e.full_name.toLowerCase().includes(q) || String(e.matricule ?? '').toLowerCase().includes(q) || (e.cin || '').toLowerCase().includes(q))
        : employees;
    const tousCoches = affiches.length > 0 && affiches.every(e => selected.has(e.id));

    const toggle = (id) => {
        setSelected(prev => {
            const next = new Set(prev);
            next.has(id) ? next.delete(id) : next.add(id);
            return next;
        });
    };

    // Ticks (or unticks) the workers shown — all of them without a search.
    const toggleAll = () => {
        setSelected(prev => {
            const next = new Set(prev);
            affiches.forEach(e => (tousCoches ? next.delete(e.id) : next.add(e.id)));
            return next;
        });
    };

    const printUrl = () => {
        const base = route('badges.print');
        return selected.size > 0 ? `${base}?employee_ids=${[...selected].join(',')}` : base;
    };

    return (
        <AuthenticatedLayout
            user={auth.user}
            header={
                <div className="flex flex-col gap-1">
                    <h2 className="font-bold text-2xl text-gray-900 tracking-tight leading-tight">
                        Badges de pointage
                    </h2>
                    <span className="text-[10px] text-gray-400 font-black uppercase tracking-widest">
                        {employees.length} employés actifs
                    </span>
                </div>
            }
        >
            <Head title="Badges de Pointage" />

            <div className="py-6">
                <div className="max-w-5xl mx-auto sm:px-4 lg:px-8 space-y-4">
                    <div className="flex flex-wrap gap-3 items-center justify-between bg-white shadow-sm sm:rounded-2xl border-t-4 border-primary-600 p-4">
                        <p className="text-xs text-gray-500 font-bold">
                            Sélectionnez des employés pour n'imprimer que leurs badges, ou laissez la sélection vide pour tout imprimer.
                            Un badge déjà imprimé garde le même QR code à vie, même après une réimpression.
                        </p>
                        <div className="flex gap-2">
                            {canWrite && (
                                <a
                                    href={route('pointage.scan-station')}
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    className="bg-gray-100 hover:bg-gray-200 text-gray-700 px-4 py-2 rounded-lg font-bold text-xs uppercase tracking-wide"
                                >
                                    Ouvrir la Station de Scan
                                </a>
                            )}
                            <a
                                href={printUrl()}
                                target="_blank"
                                rel="noopener noreferrer"
                                className="bg-primary-600 hover:bg-primary-700 text-white px-4 py-2 rounded-full font-bold text-xs uppercase tracking-wide"
                            >
                                Imprimer {selected.size > 0 ? `(${selected.size})` : '(Tous)'}
                            </a>
                        </div>
                    </div>

                    <section className="bg-white shadow-2xl sm:rounded-2xl border-t-8 border-primary-600 overflow-hidden">
                        <div className="flex flex-wrap items-center gap-3 p-4 border-b border-gray-100">
                            <input
                                type="search"
                                value={recherche}
                                onChange={(e) => setRecherche(e.target.value)}
                                placeholder="Rechercher (nom, matricule, CIN)..."
                                className="w-full sm:w-72 rounded-lg border-gray-300 text-sm focus:border-primary-500 focus:ring-primary-500"
                            />
                            <label className="sm:hidden flex items-center gap-2 text-sm font-bold text-gray-700">
                                <input type="checkbox" checked={tousCoches} onChange={toggleAll} className="rounded border-gray-300" />
                                Tout cocher ({affiches.length})
                            </label>
                            {q && <span className="text-xs text-gray-500">{affiches.length} affiché(s)</span>}
                        </div>
                        <div className="overflow-x-auto">
                            <table className="table-cartes min-w-full text-sm">
                                <thead className="bg-gray-50">
                                    <tr className="text-left text-xs font-bold uppercase tracking-wider text-gray-500">
                                        <th className="px-4 py-3">
                                            <input type="checkbox" checked={tousCoches} onChange={toggleAll} />
                                        </th>
                                        <th className="px-4 py-3">Matricule</th>
                                        <th className="px-4 py-3">Nom Complet</th>
                                        {auth.user.role === 'super_admin' && <th className="px-4 py-3">Division</th>}
                                        <th className="px-4 py-3">Badge</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-gray-200">
                                    {affiches.map(emp => (
                                        <tr key={emp.id} className="hover:bg-gray-50">
                                            <td className="px-4 py-3">
                                                <label className="flex items-center gap-3">
                                                    <input type="checkbox" checked={selected.has(emp.id)} onChange={() => toggle(emp.id)} />
                                                    {/* On a phone the card's title: who it is. */}
                                                    <span className="sm:hidden font-bold text-gray-800 leading-tight">
                                                        {emp.full_name} <span className="font-medium text-gray-400">({emp.matricule})</span>
                                                    </span>
                                                </label>
                                            </td>
                                            <td className="px-4 py-3 font-medium text-gray-900 max-sm:!hidden">{emp.matricule}</td>
                                            <td className="px-4 py-3 font-bold text-gray-800 max-sm:!hidden">{emp.full_name}</td>
                                            {auth.user.role === 'super_admin' && (
                                                <td className="px-4 py-3 text-xs text-primary-600 font-bold">{emp.enterprise?.name || '-'}</td>
                                            )}
                                            <td className="px-4 py-3 text-xs">
                                                {emp.badge_uuid
                                                    ? <span className="text-green-700 font-bold">✓ Déjà imprimé</span>
                                                    : <span className="text-gray-400 italic">Pas encore imprimé</span>}
                                            </td>
                                        </tr>
                                    ))}
                                    {affiches.length === 0 && (
                                        <tr>
                                            <td colSpan={5} className="px-4 py-12 text-center text-gray-400 italic">
                                                {employees.length === 0 ? 'Aucun employé actif.' : 'Aucun employé ne correspond à cette recherche.'}
                                            </td>
                                        </tr>
                                    )}
                                </tbody>
                            </table>
                        </div>
                    </section>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
