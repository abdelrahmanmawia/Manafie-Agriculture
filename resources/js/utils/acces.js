// An account's level on a domain ('pointage', 'stock' or 'technique'): 'aucun', 'consultation' (read and
// export) or 'saisie' (everything) — same rule as User::acces() on the server, which refuses a
// write without saisie anyway; these only decide what the pages show.
export const acces = (user, domaine) => (user?.role === 'super_admin' ? 'saisie' : (user?.[`acces_${domaine}`] || 'aucun'));

export const peutConsulter = (user, domaine) => acces(user, domaine) !== 'aucun';

export const peutSaisir = (user, domaine) => acces(user, domaine) === 'saisie';

// Whether this account sees what the stock costs (User::voitPrix(): whoever reads Achats, the
// super_admin, the responsable, the direction). The server already leaves the money out of what it
// sends the others (MasquerPrix); this only hides the columns and fields that would stay empty.
export const voitPrix = (user) => !!user?.voit_prix;
