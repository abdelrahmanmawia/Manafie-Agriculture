import { Link } from '@inertiajs/react';
import { peutConsulter } from '@/utils/acces';

// The two faces of Factures: every bill, and those that touch the pointage. Someone reading them
// from Pointage only (the pointeur) has the second.
export default function Onglets({ user, actif }) {
    const onglets = [
        ...(peutConsulter(user, 'achats') ? [['factures', 'Toutes les factures', 'achats.factures.index']] : []),
        ['main_oeuvre', "Main-d'œuvre & pointage", 'achats.main-oeuvre.index'],
    ];
    if (onglets.length < 2) return null;

    return (
        <div className="flex gap-1 border-b border-gray-200 overflow-x-auto overflow-y-hidden">
            {onglets.map(([cle, label, href]) => (
                <Link key={cle} href={route(href)}
                    className={`px-3 sm:px-4 py-2 text-[13px] sm:text-sm font-bold whitespace-nowrap border-b-2 -mb-px ${actif === cle ? 'border-primary-600 text-primary-700' : 'border-transparent text-gray-500 hover:text-gray-800'}`}>
                    {label}
                </Link>
            ))}
        </div>
    );
}
