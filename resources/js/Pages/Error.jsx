import { Head, Link } from '@inertiajs/react';
import Logo from '@/Components/Logo';

// The app's own page for 403 / 404 / 500 / 503 (app/Exceptions/Handler.php), in French and
// with a way back, instead of the framework's dark English page.
const TEXTES = {
    403: { titre: 'Accès refusé', texte: "Vous n'avez pas accès à cette page avec votre compte." },
    404: { titre: 'Page introuvable', texte: "Cette page n'existe pas ou a été supprimée. Le lien est peut-être ancien." },
    500: { titre: 'Erreur du serveur', texte: "Une erreur est survenue de notre côté. Réessayez dans un instant ; si elle revient, prévenez l'administrateur." },
    503: { titre: 'Maintenance en cours', texte: "L'application est en cours de mise à jour. Réessayez dans quelques minutes." },
};

export default function Error({ status, message = '' }) {
    const { titre, texte } = TEXTES[status] ?? TEXTES[500];
    const retour = () => (window.history.length > 1 ? window.history.back() : (window.location.href = '/'));

    return (
        <div className="min-h-screen flex items-center justify-center bg-gray-50 px-6">
            <Head title={titre} />
            <div className="w-full max-w-md text-center">
                <div className="flex justify-center mb-6"><Logo className="h-28 w-auto" /></div>
                <p className="text-sm font-bold text-primary-700 tracking-widest">ERREUR {status}</p>
                <h1 className="mt-2 text-2xl font-bold text-gray-900">{titre}</h1>
                <p className="mt-3 text-gray-600">{message || texte}</p>
                <div className="mt-8 flex flex-col sm:flex-row gap-3 justify-center">
                    <button type="button" onClick={retour}
                        className="px-5 py-2.5 rounded-lg border border-gray-300 bg-white text-gray-700 font-semibold hover:bg-gray-100">
                        ← Retour
                    </button>
                    {/* The home page sends a signed-out visitor to the login by itself. */}
                    <Link href={route('dashboard')}
                        className="px-5 py-2.5 rounded-lg bg-primary-700 text-white font-semibold hover:bg-primary-800">
                        Aller à l'accueil
                    </Link>
                </div>
            </div>
        </div>
    );
}
