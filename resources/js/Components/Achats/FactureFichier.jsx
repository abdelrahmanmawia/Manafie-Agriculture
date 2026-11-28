import { useEffect, useState } from 'react';

// A bill's file shown in the page: a PDF in a frame, a photo as an image, anything else
// (a spreadsheet) offered to download. The route serves it inline; ?telecharger=1 downloads it.
export function Apercu({ facture, onClose }) {
    useEffect(() => {
        if (!facture) return undefined;
        const fermer = (e) => e.key === 'Escape' && onClose();
        window.addEventListener('keydown', fermer);
        return () => window.removeEventListener('keydown', fermer);
    }, [facture, onClose]);

    if (!facture) return null;
    const url = route('achats.factures.document', facture.id);
    const nom = facture.document_name || '';
    const ext = nom.split('.').pop().toLowerCase();
    const image = ['jpg', 'jpeg', 'png', 'gif', 'webp'].includes(ext);
    const pdf = ext === 'pdf';

    return (
        <div className="fixed inset-0 z-50 flex flex-col bg-gray-900/80" role="dialog" aria-modal="true" aria-label={`Facture ${facture.titre || nom}`}>
            <div className="flex flex-wrap items-center gap-2 px-3 sm:px-5 py-2.5 bg-white border-b border-gray-200">
                <div className="min-w-0 flex-1 basis-full sm:basis-auto">
                    <div className="font-bold text-gray-900 truncate">{facture.titre || nom}</div>
                    {facture.sousTitre && <div className="text-xs text-gray-500 truncate">{facture.sousTitre}</div>}
                </div>
                <a href={url} target="_blank" rel="noreferrer" className="px-3 py-1.5 rounded-lg border border-gray-300 text-xs font-bold text-gray-700 hover:bg-gray-50">Ouvrir dans un onglet</a>
                <a href={`${url}?telecharger=1`} className="px-3 py-1.5 rounded-lg border border-gray-300 text-xs font-bold text-gray-700 hover:bg-gray-50">Télécharger</a>
                <button type="button" onClick={onClose} className="px-3 py-1.5 rounded-lg bg-gray-800 text-white text-xs font-bold">Fermer ✕</button>
            </div>
            <div className="flex-1 min-h-0 flex items-center justify-center p-2 sm:p-4" onClick={onClose}>
                {pdf && <iframe src={url} title={nom} className="w-full h-full bg-white rounded-lg" onClick={(e) => e.stopPropagation()} />}
                {image && <img src={url} alt={nom} className="max-w-full max-h-full object-contain bg-white rounded-lg" onClick={(e) => e.stopPropagation()} />}
                {!pdf && !image && (
                    <div className="bg-white rounded-xl p-6 text-center space-y-3" onClick={(e) => e.stopPropagation()}>
                        <p className="text-sm text-gray-700">Ce fichier ({nom}) ne s'affiche pas dans la page.</p>
                        <a href={`${url}?telecharger=1`} className="inline-block px-4 py-2 rounded-lg bg-primary-600 text-white text-sm font-bold">Télécharger</a>
                    </div>
                )}
            </div>
        </div>
    );
}

// The "📄 Voir" button of a bill with a file, and its viewer.
export default function FactureFichier({ facture, titre, sousTitre, className = '' }) {
    const [ouvert, setOuvert] = useState(false);
    if (!facture.document_name) return <span className="text-gray-300">—</span>;

    return (
        <>
            <button type="button" onClick={() => setOuvert(true)} title={facture.document_name}
                className={className || 'inline-flex items-center gap-1 px-2 py-1 rounded-lg border border-primary-200 bg-primary-50 text-xs font-bold text-primary-700 hover:bg-primary-100 whitespace-nowrap'}>
                📄 Voir
            </button>
            {ouvert && <Apercu facture={{ ...facture, titre, sousTitre }} onClose={() => setOuvert(false)} />}
        </>
    );
}
