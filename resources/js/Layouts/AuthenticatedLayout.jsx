import { useEffect, useState } from 'react';
import Logo from '@/Components/Logo';
import Dropdown from '@/Components/Dropdown';
import AppSidebar from '@/Components/AppSidebar';
import FlashToast from '@/Components/FlashToast';
import HorsLigne from '@/Components/HorsLigne';
import GardeSaisie from '@/Components/GardeSaisie';
import RechercheGlobale, { BoutonRecherche } from '@/Components/RechercheGlobale';
import { installerRaccourcis } from '@/utils/raccourcis';
import TirerPourActualiser from '@/Components/TirerPourActualiser';
import BienvenueCard from '@/Components/BienvenueCard';
import MobileDrawer from '@/Components/MobileDrawer';
import BottomNav from '@/Components/BottomNav';
import NotificationBell from '@/Components/NotificationBell';
import { Link, usePage } from '@inertiajs/react';
import { t } from '@/Helpers/i18n';
import { acces, peutConsulter, peutSaisir } from '@/utils/acces';

export default function Authenticated({ user, header, children }) {
    const [showingNavigationDropdown, setShowingNavigationDropdown] = useState(false);
    const [rechercheOuverte, setRechercheOuverte] = useState(false);
    useEffect(() => installerRaccourcis(), []);
    const { activeFarm } = usePage().props;

    // A super_admin has no farm of their own — until they activate one (see FarmController),
    // every farm-scoped module (Pointage, Stock, Employés) would either bounce them straight
    // back here via the farm.selected middleware or, for Employés, silently show data across
    // every farm at once. Hiding those entry points until a farm is active avoids both.
    // The group's direction too: no farm of its own, it opens one of its farms (read only).
    const choisitSaFerme = ['super_admin', 'direction'].includes(user.role);
    const needsFarmSelection = choisitSaFerme && !activeFarm;
    const farmName = choisitSaFerme ? (activeFarm?.name || (user.role === 'direction' ? 'Groupe' : 'Aucune Ferme')) : (user.farm?.name || 'Globale');
    const initials = (user.name || '?').split(/\s+/).filter(Boolean).slice(0, 2).map((w) => w[0]).join('').toUpperCase();

    // Only data_entry accounts are ever restricted — super_admin/farm_manager always see both
    // domains (see User::canAccessPointage()/canAccessStock() on the backend, mirrored here so
    // the nav doesn't offer an entry point the middleware would just 403 on).
    const canAccessPointage = peutConsulter(user, 'pointage');
    const canAccessStock = peutConsulter(user, 'stock');
    // The technicien's treatment orders; the magasinier reaches them from Stock to execute them.
    const canAccessTechnique = peutConsulter(user, 'technique');
    // The irrigators: the daily irrigation sheet only.
    const canAccessIrrigation = peutConsulter(user, 'irrigation');
    // The responsable d'achat: bills, suppliers, contracted companies.
    const canAccessAchats = peutConsulter(user, 'achats');

    // A data_entry granted exactly one domain has no real use for the Hub — EnterpriseController
    // redirects them straight into that domain, so offering an "Accueil" link that just bounces
    // back out is confusing. A data_entry with both (or neither) flag still sees it normally.
    const isSingleDomainDataEntry = !choisitSaFerme && [canAccessPointage, canAccessStock, canAccessTechnique, canAccessIrrigation, canAccessAchats].filter(Boolean).length === 1;

    // Only used to decide which sidebar section opens by default on this page load — the
    // sidebar itself is one persistent tree now, not three that swap (see AppSidebar).
    const isTraitements = route().current('technique.*');
    const isTechniqueZone = (isTraitements && canAccessTechnique) || route().current('technique.irrigation.*');
    // Achats pages also reached from Stock (suppliers) and Pointage (charges) without Achats.
    const isAchatsZone = canAccessAchats && route().current('achats.*');
    const isStockZone = route().current('stock.*') || (isTraitements && !canAccessTechnique) || (!canAccessAchats && route().current('achats.fournisseurs.*'));
    const isPointageZone = !isStockZone && (
        route().current('pointage.*') ||
        route().current('harvests.*') ||
        (route().current('analytics.*') && !route().current('analytics.charges*')) ||
        route().current('payroll.*') ||
        route().current('settings.*') ||
        route().current('badges.*') ||
        // Employees is Pointage-domain master data (see EmployeeController) — gated the same
        // way behind access.domain:pointage, so it groups visually under Pointage, not Accueil.
        route().current('employees.*') ||
        route().current('equipes.*') ||
        // Transport (Emplacements/Sociétés/Véhicules/Résumé) is nested under Pointage too —
        // without this, navigating to any transport.* page falls through to isHubZone, and the
        // Pointage section (which visually still contains and highlights the clicked item)
        // renders collapsed on load instead of staying open.
        route().current('transport.*') ||
        (!canAccessAchats && route().current('achats.main-oeuvre.*'))
    );
    const isAdminZone = !isStockZone && !isPointageZone && !isTechniqueZone && !isAchatsZone && (route().current('farms.settings') || route().current('users.*') || route().current('journal.*'));
    // In a domain this account only consults: say so once, above every page of it (an Achats page
    // reached from Stock or Pointage is read-only for them: the page itself hides its buttons).
    const zoneDomain = isAchatsZone ? 'achats' : isTechniqueZone ? 'technique' : isStockZone ? 'stock' : (isPointageZone ? 'pointage' : null);
    // Charges de la ferme only reads (Pointage and Stock together): nothing to say there.
    const enConsultation = zoneDomain && acces(user, zoneDomain) === 'consultation' && !route().current('analytics.charges*');
    // Whether the "Gestion Transport" sub-group (nested under Pointage) should default-open —
    // separate from isPointageZone above, which only decides the outer Pointage section itself.
    const isTransportZone = route().current('transport.*');

    const ICONS = {
        home: 'M3 12l2-2m0 0l7-7 7 7M5 10v10a1 1 0 001 1h3m10-11l2 2m-2-2v10a1 1 0 01-1 1h-3m-6 0a1 1 0 001-1v-4a1 1 0 011-1h2a1 1 0 011 1v4a1 1 0 001 1m-6 0h6',
        user: 'M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z',
        employees: 'M12 4.354a4 4 0 110 5.292M15 21H3v-1a6 6 0 0112 0v1zm0 0h6v-1a6 6 0 00-9-5.197M13 7a4 4 0 11-8 0 4 4 0 018 0z',
        shield: 'M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z',
        clock: 'M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z',
        sun: 'M12 3v1m0 16v1m9-9h-1M4 12H3m15.364-6.364l-.707.707M6.343 17.657l-.707.707m0-12.728l.707.707m12.728 12.728l-.707.707M12 8a4 4 0 100 8 4 4 0 000-8z',
        chart: 'M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z',
        book: 'M12 6.253v13m0-13C10.832 5.477 9.246 5 7.5 5S4.168 5.477 3 6.253v13C4.168 18.477 5.754 18 7.5 18s3.332.477 4.5 1.253m0-13C13.168 5.477 14.754 5 16.5 5c1.747 0 3.332.477 4.5 1.253v13C19.832 18.477 18.247 18 16.5 18c-1.746 0-3.332.477-4.5 1.253',
        sliders: 'M12 6V4m0 2a2 2 0 100 4m0-4a2 2 0 110 4m-6 8a2 2 0 100-4m0 4a2 2 0 110-4m0 4v2m0-6V4m6 6v10m6-2a2 2 0 100-4m0 4a2 2 0 110-4m0 4v2m0-6V4',
        grid: 'M4 6a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2H6a2 2 0 01-2-2V6zM4 16a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2H6a2 2 0 01-2-2v-2zM14 6a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2h-2a2 2 0 01-2-2V6zM14 16a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2h-2a2 2 0 01-2-2v-2z',
        box: 'M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4m0-10l8-4m-8 4L4 7m8 4v10',
        inventory: 'M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4',
        swap: 'M8 7h12m0 0l-4-4m4 4l-4 4m0 6H4m0 0l4 4m-4-4l4-4',
        alert: 'M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z',
        fuel: ['M17.657 16.657L13.414 20.9a1.998 1.998 0 01-2.827 0l-4.244-4.243a8 8 0 1111.314 0z', 'M15 11a3 3 0 11-6 0 3 3 0 016 0z'],
        pencil: 'M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z',
        truck: 'M3 13l1.5-5A2 2 0 016.4 6.5h5.2a2 2 0 011.9 1.5l1 4M3 13v4a1 1 0 001 1h1m14-5v4a1 1 0 01-1 1h-1m-12 0a2 2 0 104 0m-4 0a2 2 0 114 0m8 0a2 2 0 104 0m-4 0a2 2 0 114 0M3 13h15',
        cart: 'M3 3h2l.4 2M7 13h10l4-8H5.4M7 13L5.4 5M7 13l-2.293 2.293c-.63.63-.184 1.707.707 1.707H17m0 0a2 2 0 100 4 2 2 0 000-4zm-8 2a2 2 0 11-4 0 2 2 0 014 0z',
        flask: 'M9 3h6m-5 0v6.2L4.6 18.4A1.75 1.75 0 006.1 21h11.8a1.75 1.75 0 001.5-2.6L14 9.2V3M7.5 15h9',
        drop: 'M12 3.5c-3 4-6 7.4-6 10.5a6 6 0 0012 0c0-3.1-3-6.5-6-10.5z',
        receipt: 'M9 14l2 2 4-4M7 3h10a2 2 0 012 2v16l-3-2-2 2-2-2-2 2-2-2-3 2V5a2 2 0 012-2z',
        help: 'M8.228 9c.549-1.165 2.03-2 3.772-2 2.21 0 4 1.343 4 3 0 1.4-1.278 2.575-3.006 2.907-.542.104-.994.54-.994 1.093m0 3h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z',
    };

    // Farm structure is Pointage's: hidden from an account that has no Pointage access.
    const farmSettingsItem = (user.farm_id || activeFarm) && canAccessPointage
        ? { label: t('system_settings') || 'Paramètres Système', href: 'farms.settings', params: user.farm_id || activeFarm.id, match: 'farms.settings', icon: ICONS.sliders }
        : null;

    const homeItem = { label: t('dashboard') || 'Accueil', href: 'dashboard', match: 'dashboard', icon: ICONS.home };
    // The guide of this account (Aide/Index.jsx), for everyone, at the bottom of the sidebar.
    const aideItem = { label: 'Aide', href: 'aide', match: 'aide', icon: ICONS.help };
    // Every charge of the farm, bloc by bloc — pointage, stock, bills, irrigation — so under the
    // Accueil rather than in one domain's section. Needs Pointage and Stock read, the whole farm.
    const chargesItem = canAccessPointage && canAccessStock && !user.enterprise_id && !needsFarmSelection
        ? { label: 'Charges de la ferme', href: 'analytics.charges', match: 'analytics.charges*', icon: ICONS.receipt }
        : null;
    const topItems = [!isSingleDomainDataEntry ? homeItem : null, chargesItem].filter(Boolean);

    // In the order of the work: the day, the period, the people, transport, pay and reports,
    // then setup (divisions, badges).
    const pointageItems = needsFarmSelection
        ? [{ label: 'Quinzaines', href: 'pointage.quinzaines', match: ['pointage.quinzaines', 'pointage.grid'], icon: ICONS.clock }]
        : [
            { label: "Aujourd'hui", href: 'pointage.today', match: 'pointage.today', icon: ICONS.inventory },
            { label: 'Quinzaines', href: 'pointage.quinzaines', match: ['pointage.quinzaines', 'pointage.grid'], icon: ICONS.clock },
            { label: 'Équipes', href: 'equipes.index', match: 'equipes.*', icon: ICONS.employees },
            { label: t('employees') || 'Employés', href: 'employees.index', match: 'employees.*', icon: ICONS.employees },
            {
                id: 'transport', label: 'Gestion Transport', icon: ICONS.truck, defaultOpen: isTransportZone,
                children: [
                    { label: 'Résumé & Grille', href: 'transport.summary.index', match: ['transport.summary.*', 'transport.grid'], icon: ICONS.chart },
                    { label: 'Véhicules', href: 'transport.vehicles.index', match: 'transport.vehicles.*', icon: ICONS.truck },
                    { label: 'Sociétés', href: 'transport.companies.index', match: 'transport.companies.*', icon: ICONS.shield },
                    { label: 'Emplacements', href: 'transport.locations.index', match: 'transport.locations.*', icon: ICONS.fuel },
                ],
            },
            // Farm-wide like transport: not for a division-locked user. Entered under Achats; read here.
            ...(user.enterprise_id || canAccessAchats ? [] : [{ label: "Main-d'œuvre externe", href: 'achats.main-oeuvre.index', match: 'achats.main-oeuvre.*', icon: ICONS.shield }]),
            { label: t('payroll_history') || 'Historique Salaires', href: 'payroll.history', match: 'payroll.*', icon: ICONS.book },
            { label: t('analyses_stats') || 'Analyses & Statistiques', href: 'analytics.index', match: ['analytics.index', 'analytics.export'], icon: ICONS.chart },
            { label: t('harvests') || 'Récoltes', href: 'harvests.index', match: 'harvests.*', icon: ICONS.sun },
            { label: 'Divisions', href: 'pointage.index', match: 'pointage.index', icon: ICONS.grid },
            { label: 'Badges & Scan', href: 'badges.index', match: 'badges.*', icon: ICONS.grid },
        ];

    const stockItems = [
        { label: 'Tableau de Bord', href: 'stock.dashboard', match: 'stock.dashboard', icon: ICONS.grid },
        { label: 'Produits', href: 'stock.products.index', match: 'stock.products.*', icon: ICONS.box },
        // Kept under Achats; read here by whoever doesn't have it.
        ...(!canAccessAchats ? [{ label: 'Fournisseurs', href: 'achats.fournisseurs.index', match: 'achats.fournisseurs.*', icon: ICONS.cart }] : []),
        { label: 'Inventaire', href: 'stock.inventory.index', match: 'stock.inventory.*', icon: ICONS.inventory },
        { label: 'Mouvements', href: 'stock.movements.index', match: 'stock.movements.*', icon: ICONS.swap },
        { label: 'Alertes', href: 'stock.alerts.index', match: 'stock.alerts.*', icon: ICONS.alert },
        { label: 'Véhicules & Matériel', href: 'stock.vehicles.index', match: 'stock.vehicles.*', icon: ICONS.truck },
        { label: 'Location', href: 'stock.vehicle-usage.index', match: 'stock.vehicle-usage.*', icon: ICONS.clock },
        { label: 'Carburant', href: 'stock.fuel-transactions.index', match: 'stock.fuel-transactions.*', icon: ICONS.fuel },
        { label: 'Sorties de Stock', href: 'stock.manual-entries.index', match: 'stock.manual-entries.*', icon: ICONS.pencil },
        // The orders to execute — in its own section for whoever also has Technique.
        ...(!canAccessTechnique ? [{ label: 'Traitements à servir', href: 'technique.traitements.index', match: 'technique.traitements.*', icon: ICONS.flask }] : []),
        { label: 'Rapports', href: 'stock.reports.index', match: 'stock.reports.*', icon: ICONS.chart },
    ];

    const adminItems = [
        ...(user.role === 'super_admin'
            ? [
                { label: t('users') || 'Utilisateurs', href: 'users.index', match: 'users.*', icon: ICONS.shield },
                { label: "Journal d'activité", href: 'journal.index', match: 'journal.*', icon: ICONS.clock },
            ]
            : []),
        ...(farmSettingsItem ? [farmSettingsItem] : []),
    ];

    // One persistent tree instead of three that swap wholesale — every domain the user has
    // access to stays visible, with the section matching the current page open by default.
    const sections = [
        // The group's farms side by side (GroupeController).
        choisitSaFerme
            ? { id: 'groupe', label: 'Groupe', color: 'gray', defaultOpen: true, items: [{ label: 'Vue groupe', href: 'groupe.index', match: 'groupe.*', icon: ICONS.chart }] }
            : null,
        canAccessPointage && !needsFarmSelection
            ? { id: 'pointage', label: t('pointage') || 'Pointage', color: 'green', items: pointageItems, defaultOpen: isPointageZone }
            : null,
        canAccessStock && !needsFarmSelection
            ? { id: 'stock', label: 'Gestion de Stock', color: 'teal', items: stockItems, defaultOpen: isStockZone }
            : null,
        (canAccessTechnique || canAccessIrrigation) && !needsFarmSelection
            ? {
                id: 'technique', label: 'Technique', color: 'lime', defaultOpen: isTechniqueZone,
                items: [
                    ...(canAccessTechnique ? [{ label: 'Ordres de traitement', href: 'technique.traitements.index', match: 'technique.traitements.*', icon: ICONS.flask }] : []),
                    { label: 'Irrigation', href: 'technique.irrigation.index', match: 'technique.irrigation.index', icon: ICONS.drop },
                    { label: 'Rapport irrigation', href: 'technique.irrigation.rapport', match: 'technique.irrigation.rapport', icon: ICONS.chart },
                ],
            }
            : null,
        canAccessAchats && !needsFarmSelection && !user.enterprise_id
            ? {
                id: 'achats', label: 'Achats', color: 'orange', defaultOpen: isAchatsZone,
                items: [
                    // Its two tabs (every bill, those touching the pointage) are inside the page.
                    { label: 'Factures', href: 'achats.factures.index', match: ['achats.factures.*', 'achats.main-oeuvre.*'], icon: ICONS.receipt },
                    { label: 'Fournisseurs', href: 'achats.fournisseurs.index', match: 'achats.fournisseurs.*', icon: ICONS.cart },
                ],
            }
            : null,
        adminItems.length > 0
            ? { id: 'admin', label: 'Administration', color: 'gray', items: adminItems, defaultOpen: isAdminZone }
            : null,
    ].filter(Boolean);

    // The search's "Pages": every entry of the sidebar this account has, with its section.
    const pagesRecherche = [
        ...topItems.map((item) => ({ ...item, section: null })),
        ...sections.flatMap((section) => section.items.flatMap((item) => (item.children
            ? item.children.map((c) => ({ ...c, section: `${section.label} · ${item.label}` }))
            : [{ ...item, section: section.label }]))),
        { ...aideItem, section: null },
    ].filter((p) => p.href).map((p) => ({ label: p.label, section: p.section, url: route(p.href, p.params) }));

    // The phone's bottom bar (BottomNav): the pages of the domains this account runs (saisie) —
    // or, for one that only consults (the responsable), those it reads — taken in turn from each,
    // after the Accueil when it has one, four at most; "Menu" opens the rest. A super_admin gets
    // the farm's day-to-day: Pointage and Stock. The responsable follows the farm: Pointage and
    // Stock first whatever it writes, then a domain it writes in (its bills), then the rest it reads —
    // the bills before the treatment orders, which are the technicien's day.
    const pagesBarre = {
        pointage: [
            { label: "Aujourd'hui", href: 'pointage.today', match: 'pointage.today', icon: ICONS.inventory },
            { label: 'Quinzaines', href: 'pointage.quinzaines', match: ['pointage.quinzaines', 'pointage.grid'], icon: ICONS.clock },
            { label: 'Équipes', href: 'equipes.index', match: 'equipes.*', icon: ICONS.employees },
            { label: 'Employés', href: 'employees.index', match: 'employees.*', icon: ICONS.user },
        ],
        stock: [
            { label: 'Stock', href: 'stock.dashboard', match: 'stock.dashboard', icon: ICONS.box },
            { label: 'Sorties', href: 'stock.manual-entries.index', match: 'stock.manual-entries.*', icon: ICONS.pencil },
            { label: 'Inventaire', href: 'stock.inventory.index', match: 'stock.inventory.*', icon: ICONS.inventory },
            { label: 'Mouvements', href: 'stock.movements.index', match: 'stock.movements.*', icon: ICONS.swap },
        ],
        technique: [
            { label: 'Traitements', href: 'technique.traitements.index', match: 'technique.traitements.*', icon: ICONS.flask },
            { label: 'Irrigation', href: 'technique.irrigation.index', match: 'technique.irrigation.index', icon: ICONS.drop },
            { label: 'Rapport', href: 'technique.irrigation.rapport', match: 'technique.irrigation.rapport', icon: ICONS.chart },
        ],
        irrigation: [
            { label: 'Irrigation', href: 'technique.irrigation.index', match: 'technique.irrigation.index', icon: ICONS.drop },
            { label: 'Rapport', href: 'technique.irrigation.rapport', match: 'technique.irrigation.rapport', icon: ICONS.chart },
        ],
        achats: user.enterprise_id ? [] : [
            { label: 'Factures', href: 'achats.factures.index', match: ['achats.factures.*', 'achats.main-oeuvre.*'], icon: ICONS.receipt },
            { label: 'Fournisseurs', href: 'achats.fournisseurs.index', match: 'achats.fournisseurs.*', icon: ICONS.cart },
        ],
    };
    const domainesBarre = (() => {
        if (user.role === 'super_admin') return ['pointage', 'stock'];
        const tous = ['pointage', 'stock', 'technique', 'irrigation', 'achats'];
        const garder = (liste) => liste.filter((d) => d !== 'irrigation' || !liste.includes('technique'));
        if (user.role === 'farm_manager') {
            const lus = garder(['pointage', 'stock', 'achats', 'technique', 'irrigation'].filter((d) => peutConsulter(user, d)));
            const ferme = lus.filter((d) => d === 'pointage' || d === 'stock');
            const ecrits = lus.filter((d) => !ferme.includes(d) && peutSaisir(user, d));
            return [...ferme, ...ecrits, ...lus.filter((d) => !ferme.includes(d) && !ecrits.includes(d))];
        }
        const saisis = garder(tous.filter((d) => peutSaisir(user, d)));
        return saisis.length > 0 ? saisis : garder(tous.filter((d) => peutConsulter(user, d)));
    })();
    const barreItems = needsFarmSelection ? [] : (() => {
        const items = !isSingleDomainDataEntry ? [{ ...homeItem, label: 'Accueil' }] : [];
        const listes = domainesBarre.map((d) => pagesBarre[d]);
        for (let i = 0; items.length < 4 && listes.some((l) => i < l.length); i++) {
            listes.forEach((l) => {
                if (items.length < 4 && l[i] && !items.some((x) => x.href === l[i].href)) items.push(l[i]);
            });
        }
        return items;
    })();

    return (
        <div className="min-h-screen bg-primary-50">
            <FlashToast />
            <HorsLigne />
            <GardeSaisie />
            <TirerPourActualiser />
            <RechercheGlobale ouvert={rechercheOuverte} setOuvert={setRechercheOuverte} pages={pagesRecherche} />
            <nav className="sticky top-0 z-30 bg-primary-50 border-b border-primary-100">
                <div className="max-w-full mx-auto px-4 sm:px-6 lg:px-8">
                    <div className="flex justify-between h-16">
                        <div className="flex items-center gap-2 min-w-0">
                            {/* Phones and tablets: the sidebar slides in from here (MobileDrawer). */}
                            <button
                                type="button"
                                onClick={() => setShowingNavigationDropdown(true)}
                                className="lg:hidden -ml-2 p-2.5 rounded-xl text-gray-500 hover:text-primary-700 hover:bg-white focus:outline-none"
                                aria-label="Ouvrir le menu"
                                aria-expanded={showingNavigationDropdown}
                            >
                                <svg className="h-6 w-6" stroke="currentColor" fill="none" viewBox="0 0 24 24" strokeWidth="2"><path strokeLinecap="round" strokeLinejoin="round" d="M4 6h16M4 12h16M4 18h16" /></svg>
                            </button>
                            <Link href="/" className="shrink-0 flex items-center gap-2.5">
                                <Logo icon className="block h-8 w-auto" />
                                <span className="hidden sm:block font-black text-sm uppercase tracking-tight text-gray-800">Manafie Agriculture</span>
                            </Link>
                        </div>

                        <div className="hidden sm:flex sm:items-center sm:gap-4">
                            {needsFarmSelection && (
                                <span className="flex items-center text-xs font-bold text-amber-600 uppercase tracking-wide bg-amber-50 border border-amber-200 rounded-lg px-3 py-1.5">
                                    <svg className="w-4 h-4 mr-1.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" /></svg>
                                    Sélectionnez une ferme pour continuer
                                </span>
                            )}

                            <BoutonRecherche onOuvrir={() => setRechercheOuverte(true)} />
                            <NotificationBell />

                            <Dropdown>
                                <Dropdown.Trigger>
                                    <span className="inline-flex rounded-md">
                                        <button
                                            type="button"
                                            className="inline-flex items-center px-4 py-2 border-2 border-gray-100 text-sm leading-4 font-black rounded-xl text-gray-700 bg-white hover:bg-gray-50 hover:border-primary-200 focus:outline-none transition ease-in-out duration-150 shadow-sm uppercase tracking-tighter"
                                        >
                                            <div className="flex flex-col items-start mr-3 border-r pr-3 border-gray-100 hidden md:flex">
                                                <span className="text-[10px] font-black text-primary-600 uppercase tracking-widest leading-none">
                                                    {farmName}
                                                </span>
                                                <span className="text-[8px] font-bold text-gray-400 uppercase tracking-tighter mt-1">{user.enterprise?.name || (user.role === 'direction' ? 'Direction' : 'Accès Manager')}</span>
                                            </div>
                                            {user.name}

                                            <svg
                                                className="ms-2 -me-0.5 h-4 w-4 opacity-50"
                                                xmlns="http://www.w3.org/2000/svg"
                                                viewBox="0 0 20 20"
                                                fill="currentColor"
                                            >
                                                <path
                                                    fillRule="evenodd"
                                                    d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z"
                                                    clipRule="evenodd"
                                                />
                                            </svg>
                                        </button>
                                    </span>
                                </Dropdown.Trigger>

                                <Dropdown.Content>
                                    <div className="px-4 py-2 border-b border-gray-100 mb-1">
                                        <p className="text-[10px] font-black text-gray-400 uppercase tracking-widest">{t('connected')}</p>
                                        <p className="text-xs font-bold text-primary-600 truncate">{user.email}</p>
                                    </div>
                                    <Dropdown.Link href={route('profile.edit')}>{t('profile')}</Dropdown.Link>
                                    <Dropdown.Link href={route('notifications.index')}>Notifications</Dropdown.Link>
                                    <Dropdown.Link href={route('aide')}>Aide</Dropdown.Link>
                                    {choisitSaFerme && activeFarm && (
                                        <Dropdown.Link href={route('farms.deactivate')} method="post" as="button">
                                            Changer de Ferme
                                        </Dropdown.Link>
                                    )}
                                    <Dropdown.Link href={route('logout')} method="post" as="button" className="text-red-600">
                                        {t('logout')}
                                    </Dropdown.Link>
                                </Dropdown.Content>
                            </Dropdown>
                        </div>

                        {/* Phones: the bell, then who is connected, on which farm — tapping it opens the menu too. */}
                        <div className="sm:hidden flex items-center gap-1 min-w-0">
                        <BoutonRecherche onOuvrir={() => setRechercheOuverte(true)} />
                        <NotificationBell />
                        <button
                            type="button"
                            onClick={() => setShowingNavigationDropdown(true)}
                            className="flex items-center gap-2 min-w-0 pl-1"
                            aria-label="Ouvrir le menu"
                        >
                            <span className="min-w-0 text-right">
                                <span className="block text-[10px] font-black text-primary-600 uppercase tracking-widest truncate max-w-[7rem]">{farmName}</span>
                                <span className="block text-[11px] font-bold text-gray-500 truncate max-w-[7rem]">{user.name}</span>
                            </span>
                            <span className="shrink-0 w-9 h-9 rounded-full bg-primary-600 text-white text-xs font-black flex items-center justify-center">{initials}</span>
                        </button>
                        </div>
                    </div>
                </div>

            </nav>

            <MobileDrawer
                open={showingNavigationDropdown}
                onClose={() => setShowingNavigationDropdown(false)}
                user={user}
                farmName={farmName}
                divisionName={user.enterprise?.name}
                needsFarmSelection={needsFarmSelection}
                topItems={topItems}
                sections={sections}
                footerItem={aideItem}
                canChangeFarm={choisitSaFerme && !!activeFarm}
            />

            <div className="flex">
                <AppSidebar topItems={topItems} sections={sections} footerItem={aideItem} />

                <div className="flex-1 min-w-0">
                    {header && (
                        <header className="entete-page border-b border-primary-100" /* one title size on a phone: app.css */>
                            <div className="max-w-7xl mx-auto py-4 sm:py-6 px-4 sm:px-6 lg:px-8">{header}</div>
                        </header>
                    )}

                    {enConsultation && (
                        <div className="bg-gray-100 border-b border-gray-200">
                            <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-2 text-xs font-semibold text-gray-600">
                                Mode consultation : vous pouvez voir et exporter {{ stock: 'le stock', technique: "les ordres de traitement et l'irrigation", achats: 'les achats' }[zoneDomain] || 'le pointage'}, pas le modifier.
                            </div>
                        </div>
                    )}

                    <BienvenueCard />

                    <main>{children}</main>
                    {/* Room for the bottom bar, so it covers none of the page's end. */}
                    {barreItems.length > 0 && <div className="lg:hidden h-[calc(3.5rem+env(safe-area-inset-bottom))]" aria-hidden="true" />}
                </div>
            </div>

            <BottomNav items={barreItems} onMenu={() => setShowingNavigationDropdown(true)} />
        </div>
    );
}
