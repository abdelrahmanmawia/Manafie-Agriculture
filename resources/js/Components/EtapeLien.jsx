import { Link } from '@inertiajs/react';

// The link of a guide step (GuideService: {route, params, label}), shared by the Aide page and
// the Bienvenue card. In its own file: a page imported by the layout would lose its own entry in
// the Vite manifest, which @vite() needs to load it.
export default function EtapeLien({ lien, className = '' }) {
    if (!lien) return null;
    return (
        <Link
            href={route(lien.route, lien.params ?? undefined)}
            className={`inline-flex items-center gap-1 text-xs font-bold text-primary-700 hover:text-primary-900 hover:underline ${className}`}
        >
            {lien.label} →
        </Link>
    );
}
