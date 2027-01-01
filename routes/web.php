<?php

use App\Http\Controllers\AideController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\PointageController;
use App\Http\Controllers\RechercheController;
use App\Http\Controllers\BadgeController;
use App\Http\Controllers\PointageScanController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\EnterpriseController;
use App\Http\Controllers\ChargesFermeController;
use App\Http\Controllers\EquipeController;
use App\Http\Controllers\FactureController;
use App\Http\Controllers\CultureController;
use App\Http\Controllers\FarmController;
use App\Http\Controllers\GroupeController;
use App\Http\Controllers\EmployeeController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\AnalyticsController;
use App\Http\Controllers\PayrollController;
use App\Http\Controllers\HarvestController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\VehicleController;
use App\Http\Controllers\VehicleMaintenanceLogController;
use App\Http\Controllers\VehicleUsageController;
use App\Http\Controllers\StockInventoryController;
use App\Http\Controllers\StockMovementController;
use App\Http\Controllers\StockAlertController;
use App\Http\Controllers\FuelTransactionController;
use App\Http\Controllers\ManualStockEntryController;
use App\Http\Controllers\OrdreTraitementController;
use App\Http\Controllers\IrrigationController;
use App\Http\Controllers\MainOeuvreController;
use App\Http\Controllers\StockReportController;
use App\Http\Controllers\StockController;
use App\Http\Controllers\StockExitTypeController;
use App\Http\Controllers\VehicleTypeController;
use App\Http\Controllers\EquipmentTypeController;
use App\Http\Controllers\SupplierController;
use App\Http\Controllers\TransportLocationController;
use App\Http\Controllers\TransportCompanyController;
use App\Http\Controllers\TransportVehicleController;
use App\Http\Controllers\TransportController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| contains the "web" middleware group. Now create something great!
|
*/

Route::get('/', function () {
    return redirect()->route('login');
});

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/dashboard', [EnterpriseController::class, 'index'])->name('dashboard');

    // The search box at the top of every page: what this account can open, in the active farm.
    Route::get('/recherche', [RechercheController::class, 'index'])->name('recherche')->middleware('throttle:120,1');

    // The guide, for every account (its own sections only), and closing the Bienvenue card.
    Route::get('/aide', [AideController::class, 'index'])->name('aide');
    Route::post('/aide/vu', [AideController::class, 'vu'])->name('aide.vu');

    // Notifications (NotificationService): the bell, its page, and phone notifications.
    Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::get('/notifications/recentes', [NotificationController::class, 'recentes'])->name('notifications.recentes');
    Route::post('/notifications/tout-lu', [NotificationController::class, 'toutLu'])->name('notifications.tout-lu');
    Route::put('/notifications/preferences', [NotificationController::class, 'preferences'])->name('notifications.preferences');
    Route::post('/notifications/push', [NotificationController::class, 'abonner'])->name('notifications.push.abonner');
    Route::delete('/notifications/push', [NotificationController::class, 'desabonner'])->name('notifications.push.desabonner');
    Route::post('/notifications/test', [NotificationController::class, 'test'])->name('notifications.test')->middleware('throttle:6,1');
    Route::post('/notifications/{id}/lue', [NotificationController::class, 'lue'])->name('notifications.lue');

    // The group's farms side by side (direction, super_admin): no active farm needed.
    Route::get('/groupe', [GroupeController::class, 'index'])->name('groupe.index');
    Route::get('/groupe/export', [GroupeController::class, 'export'])->name('groupe.export');

    // Farm & Enterprise Management
    Route::post('/farms/{farm}/mise-en-route/masquer', [FarmController::class, 'masquerMiseEnRoute'])->name('farms.mise-en-route.masquer');
    Route::post('/farms/{farm}/mise-en-route/{cle}/passer', [FarmController::class, 'passerEtape'])->name('farms.mise-en-route.passer');
    Route::post('/farms', [FarmController::class, 'store'])->name('farms.store');
    Route::post('/farms/{farm}/activate', [FarmController::class, 'activate'])->name('farms.activate');
    Route::post('/farms/deactivate', [FarmController::class, 'deactivate'])->name('farms.deactivate');
    Route::delete('/farms/{farm}', [FarmController::class, 'destroy'])->name('farms.destroy');
    // Farm structure and divisions are Pointage work (the pointeur's): reading needs
    // consultation, changing saisie — no active farm needed, the farm is in the URL.
    Route::middleware('access.domain:pointage')->group(function () {
        Route::get('/farms/{farm}/settings', [FarmController::class, 'settings'])->name('farms.settings');
        Route::patch('/farms/{farm}/settings', [FarmController::class, 'updateSettings'])->name('farms.updateSettings');
        Route::post('/farms/{farm}/operations', [FarmController::class, 'addOperation'])->name('farms.operations.store');
        Route::put('/farms/operations/{operation}', [FarmController::class, 'updateOperation'])->name('farms.operations.update');
        Route::post('/farms/{farm}/blocs', [FarmController::class, 'addBloc'])->name('farms.blocs.store');
        Route::post('/farms/{farm}/sectors', [FarmController::class, 'addSector'])->name('farms.sectors.store');
        Route::post('/farms/{farm}/parcelles', [FarmController::class, 'addParcelle'])->name('farms.parcelles.store');
        Route::delete('/farms/operations/{operation}', [FarmController::class, 'deleteOperation'])->name('farms.operations.destroy');
        Route::delete('/farms/blocs/{bloc}', [FarmController::class, 'deleteBloc'])->name('farms.blocs.destroy');
        Route::delete('/farms/sectors/{sector}', [FarmController::class, 'deleteSector'])->name('farms.sectors.destroy');
        Route::delete('/farms/parcelles/{parcelle}', [FarmController::class, 'deleteParcelle'])->name('farms.parcelles.destroy');
        // A farm's crops and what is planted where (CultureController).
        Route::post('/farms/{farm}/cultures', [CultureController::class, 'store'])->name('farms.cultures.store');
        Route::put('/farms/cultures/{culture}', [CultureController::class, 'update'])->name('farms.cultures.update');
        Route::delete('/farms/cultures/{culture}', [CultureController::class, 'destroy'])->name('farms.cultures.destroy');
        Route::delete('/farms/varietes/{variete}', [CultureController::class, 'destroyVariete'])->name('farms.varietes.destroy');
        Route::post('/farms/sectors/{sector}/plantations', [CultureController::class, 'storePlantation'])->name('farms.plantations.store');
        Route::put('/farms/plantations/{plantation}', [CultureController::class, 'updatePlantation'])->name('farms.plantations.update');
        Route::delete('/farms/plantations/{plantation}', [CultureController::class, 'destroyPlantation'])->name('farms.plantations.destroy');

        Route::post('/enterprises', [EnterpriseController::class, 'store'])->name('enterprises.store');
        Route::patch('/enterprises/{enterprise}', [EnterpriseController::class, 'update'])->name('enterprises.update');
        Route::delete('/enterprises/{enterprise}', [EnterpriseController::class, 'destroy'])->name('enterprises.destroy');
    });

    Route::get('/users', [UserController::class, 'index'])->name('users.index');
    Route::post('/users', [UserController::class, 'store'])->name('users.store');
    Route::put('/users/{user}', [UserController::class, 'update'])->name('users.update');
    Route::put('/users/{user}/password', [UserController::class, 'resetPassword'])->name('users.password.reset');
    Route::delete('/users/{user}', [UserController::class, 'destroy'])->name('users.destroy');
    // Who logged in, what they opened, did and downloaded (super_admin only, JournalActiviteService).
    Route::get('/journal', [\App\Http\Controllers\JournalActiviteController::class, 'index'])->name('journal.index');
    Route::get('/journal/export', [\App\Http\Controllers\JournalActiviteController::class, 'export'])->name('journal.export');

    Route::middleware('farm.selected')->group(function () {
    // What the active farm still lacks before it can be run (super_admin, responsable).
    Route::get('/mise-en-route', [FarmController::class, 'miseEnRoute'])->name('farms.mise-en-route');
    Route::middleware('access.domain:pointage')->group(function () {
    // Pointage
    Route::get('/pointage', [PointageController::class, 'dashboard'])->name('pointage.index');
    Route::get('/pointage/aujourdhui', [PointageController::class, 'aujourdhui'])->name('pointage.today');
    Route::get('/pointage/historique', [PointageController::class, 'historique'])->name('pointage.history');
    Route::get('/pointage/quinzaines', [PointageController::class, 'quinzaines'])->name('pointage.quinzaines');
    Route::get('/pointage/grid/{quinzaine}', [PointageController::class, 'grid'])->name('pointage.grid');
    Route::get('/pointage/export/{quinzaine}', [PointageController::class, 'export'])->name('pointage.export');
    Route::get('/pointage/export-all-divisions/{quinzaine}', [PointageController::class, 'exportAllDivisions'])->name('pointage.exportAllDivisions');
    Route::get('/pointage/paiement-equipes/{quinzaine}', [PointageController::class, 'exportPaiementEquipes'])->name('pointage.paiementEquipes');
    Route::get('/pointage/fiche-jours/{quinzaine}', [PointageController::class, 'exportFicheJours'])->name('pointage.ficheJours');
    Route::get('/pointage/export-transport/{quinzaine}', [PointageController::class, 'exportTransport'])->name('pointage.exportTransport');
    Route::post('/pointage/cell', [PointageController::class, 'updateCell'])->name('pointage.cell');
    Route::post('/pointage/cell-bulk', [PointageController::class, 'updateCellBulk'])->name('pointage.cell.bulk');
    Route::post('/pointage/presence', [PointageController::class, 'markPresence'])->name('pointage.presence');
    Route::post('/pointage/repartition', [PointageController::class, 'repartir'])->name('pointage.repartition');
    Route::post('/pointage/jour-ferie', [PointageController::class, 'markJourFerie'])->name('pointage.jour-ferie.store');
    Route::delete('/pointage/jour-ferie', [PointageController::class, 'unmarkJourFerie'])->name('pointage.jour-ferie.destroy');
    Route::get('/pointage/summary/{quinzaine}', [PointageController::class, 'summary'])->name('pointage.summary');

    // Badge printing
    Route::get('/badges', [BadgeController::class, 'index'])->name('badges.index');
    Route::get('/badges/print', [BadgeController::class, 'print'])->name('badges.print');

    // Offline scan station page (plain Blade + vanilla JS, not Inertia) + one-time token mint
    Route::get('/pointage/scan-station', [PointageScanController::class, 'stationPage'])->name('pointage.scan-station');
    Route::post('/pointage/scan-station/token', [PointageScanController::class, 'issueToken'])->name('pointage.scan-station.token');

    Route::get('/analytics', [AnalyticsController::class, 'index'])->name('analytics.index');
    Route::get('/analytics/export', [AnalyticsController::class, 'export'])->name('analytics.export');
    Route::get('/payroll-history', [PayrollController::class, 'history'])->name('payroll.history');
    Route::get('/payroll-history/export', [PayrollController::class, 'historyExport'])->name('payroll.history.export');
    Route::get('/payroll/payslip/{employee}/{quinzaine}', [PayrollController::class, 'downloadPayslip'])->name('payroll.payslip');
    Route::get('/payroll/general-payslip/{quinzaine}', [PayrollController::class, 'downloadGeneralPayslip'])->name('payroll.general-payslip');

    // Harvests
    Route::get('/harvests', [HarvestController::class, 'index'])->name('harvests.index');
    Route::post('/harvests', [HarvestController::class, 'store'])->name('harvests.store');
    Route::post('/harvests/bulk-weigh', [HarvestController::class, 'bulkWeigh'])->name('harvests.bulkWeigh');
    Route::delete('/harvests/{harvest}', [HarvestController::class, 'destroy'])->name('harvests.destroy');

    // Employees — Pointage-domain master data (see EmployeeController::assertEmployeeManagerAccess).
    // A stock-only data_entry (magasinier) must never reach these, hence the domain gate rather
    // than relying solely on the controller's own role check.
    Route::get('/employees', [EmployeeController::class, 'index'])->name('employees.index');
    Route::get('/employees/{employee}', [EmployeeController::class, 'show'])->name('employees.show');
    Route::post('/employees', [EmployeeController::class, 'store'])->name('employees.store');
    Route::put('/employees/{employee}', [EmployeeController::class, 'update'])->name('employees.update');
    Route::post('/employees/{employee}/toggle-active', [EmployeeController::class, 'toggleActive'])->name('employees.toggle-active');
    Route::delete('/employees/{employee}', [EmployeeController::class, 'destroy'])->name('employees.destroy');
    Route::get('/employees/{employee}/contract', [EmployeeController::class, 'generateContract'])->name('employees.contract');
    Route::get('/employees/{employee}/photo/{kind}', [EmployeeController::class, 'photo'])->whereIn('kind', ['photo', 'cin'])->name('employees.photo');

    // Équipes (chef d'équipe teams) — the unit of the Grid's first pointage step ("Par équipe").
    Route::get('/equipes', [EquipeController::class, 'index'])->name('equipes.index');
    Route::post('/equipes', [EquipeController::class, 'store'])->name('equipes.store');
    Route::put('/equipes/{equipe}', [EquipeController::class, 'update'])->name('equipes.update');
    Route::delete('/equipes/{equipe}', [EquipeController::class, 'destroy'])->name('equipes.destroy');
    Route::put('/equipes/{equipe}/members', [EquipeController::class, 'syncMembers'])->name('equipes.members');

    // Transport — employee-adjacent master data (residence pricing, companies, vehicles) and
    // its per-quinzaine cost summary. Nested under the Pointage domain rather than a separate
    // access.domain gate, since it's tightly coupled to Employee records, not a distinct area.
    Route::get('/transport/locations', [TransportLocationController::class, 'index'])->name('transport.locations.index');
    Route::post('/transport/locations', [TransportLocationController::class, 'store'])->name('transport.locations.store');
    Route::put('/transport/locations/{transportLocation}', [TransportLocationController::class, 'update'])->name('transport.locations.update');
    Route::delete('/transport/locations/{transportLocation}', [TransportLocationController::class, 'destroy'])->name('transport.locations.destroy');
    Route::put('/transport/employees/{employee}/residence', [TransportLocationController::class, 'assignEmployeeResidence'])->name('transport.employees.residence');
    Route::get('/transport/companies', [TransportCompanyController::class, 'index'])->name('transport.companies.index');
    Route::post('/transport/companies', [TransportCompanyController::class, 'store'])->name('transport.companies.store');
    Route::put('/transport/companies/{transportCompany}', [TransportCompanyController::class, 'update'])->name('transport.companies.update');
    Route::delete('/transport/companies/{transportCompany}', [TransportCompanyController::class, 'destroy'])->name('transport.companies.destroy');
    Route::get('/transport/vehicles', [TransportVehicleController::class, 'index'])->name('transport.vehicles.index');
    Route::post('/transport/vehicles', [TransportVehicleController::class, 'store'])->name('transport.vehicles.store');
    Route::put('/transport/vehicles/{transportVehicle}', [TransportVehicleController::class, 'update'])->name('transport.vehicles.update');
    Route::delete('/transport/vehicles/{transportVehicle}', [TransportVehicleController::class, 'destroy'])->name('transport.vehicles.destroy');
    Route::get('/transport/summary', [TransportController::class, 'summary'])->name('transport.summary.index');
    Route::get('/transport/grid/{quinzaine}', [TransportController::class, 'grid'])->name('transport.grid');
    Route::post('/transport/absence', [TransportController::class, 'setAbsence'])->name('transport.absence.set');

    // Division/Quinzaine/Bloc/Operation management — same domain as Employees above.
    Route::get('/settings', [EnterpriseController::class, 'settings'])->name('settings.index');
    Route::post('/settings/operation', [EnterpriseController::class, 'addOperation'])->name('settings.operation');
    Route::delete('/settings/operation/{operation}', [EnterpriseController::class, 'deleteOperation'])->name('settings.operation.destroy');
    Route::post('/settings/bloc', [EnterpriseController::class, 'addBloc'])->name('settings.bloc');
    Route::delete('/settings/bloc/{bloc}', [EnterpriseController::class, 'deleteBloc'])->name('settings.bloc.destroy');
    Route::post('/settings/quinzaine', [EnterpriseController::class, 'createQuinzaine'])->name('settings.quinzaine');
    Route::put('/settings/quinzaine/{quinzaine}', [EnterpriseController::class, 'updateQuinzaine'])->name('settings.quinzaine.update');
    Route::delete('/settings/quinzaine/{quinzaine}', [EnterpriseController::class, 'deleteQuinzaine'])->name('settings.quinzaine.delete');
    Route::post('/settings/quinzaine/{quinzaine}/close', [EnterpriseController::class, 'closeQuinzaine'])->name('settings.quinzaine.close');
    Route::post('/settings/quinzaine/{quinzaine}/close-periode', [EnterpriseController::class, 'closePeriode'])->name('settings.quinzaine.close-periode');
    Route::post('/settings/quinzaine/{quinzaine}/reopen', [EnterpriseController::class, 'reopenQuinzaine'])->name('settings.quinzaine.reopen');
    }); // end access.domain:pointage group

    // Prices only for whoever sees them (MasquerPrix): the magasinier works in quantities.
    Route::middleware(['access.domain:stock', 'prix.masques'])->group(function () {
    // Stock Management - Dashboard
    Route::get('/stock', [StockController::class, 'index'])->name('stock.dashboard');

    // Stock Management - Products
    Route::get('/stock/products', [ProductController::class, 'index'])->name('stock.products.index');
    Route::post('/stock/products', [ProductController::class, 'store'])->name('stock.products.store');
    Route::get('/stock/products/unit-types', [ProductController::class, 'unitTypes'])->name('stock.products.unit-types');
    Route::get('/stock/products/low-stock', [ProductController::class, 'lowStock'])->name('stock.products.low-stock');
    Route::get('/stock/products/{product}', [ProductController::class, 'show'])->name('stock.products.show');
    Route::put('/stock/products/{product}', [ProductController::class, 'update'])->name('stock.products.update');
    Route::delete('/stock/products/{product}', [ProductController::class, 'destroy'])->name('stock.products.destroy');

    Route::post('/stock/categories', [ProductController::class, 'storeCategory'])->name('stock.categories.store');
    Route::put('/stock/categories/{category}', [ProductController::class, 'updateCategory'])->name('stock.categories.update');
    Route::delete('/stock/categories/{category}', [ProductController::class, 'destroyCategory'])->name('stock.categories.destroy');
    Route::post('/stock/products/{product}/toggle-active', [ProductController::class, 'toggleActive'])->name('stock.products.toggle-active');

    // Stock Management - Vehicles
    Route::get('/stock/vehicles', [VehicleController::class, 'index'])->name('stock.vehicles.index');
    Route::post('/stock/vehicles', [VehicleController::class, 'store'])->name('stock.vehicles.store');
    Route::get('/stock/vehicles/{vehicle}', [VehicleController::class, 'show'])->name('stock.vehicles.show');
    Route::put('/stock/vehicles/{vehicle}', [VehicleController::class, 'update'])->name('stock.vehicles.update');
    Route::delete('/stock/vehicles/{vehicle}', [VehicleController::class, 'destroy'])->name('stock.vehicles.destroy');
    Route::post('/stock/vehicles/{vehicle}/toggle-active', [VehicleController::class, 'toggleActive'])->name('stock.vehicles.toggle-active');

    // Stock Management - Vehicle Types (the "Type" options for vehicle assets — configurable per farm)
    Route::post('/stock/vehicle-types', [VehicleTypeController::class, 'store'])->name('stock.vehicle-types.store');
    Route::put('/stock/vehicle-types/{vehicleType}', [VehicleTypeController::class, 'update'])->name('stock.vehicle-types.update');
    Route::delete('/stock/vehicle-types/{vehicleType}', [VehicleTypeController::class, 'destroy'])->name('stock.vehicle-types.destroy');

    // Stock Management - Equipment Types (the "Type" options for equipment assets — configurable per farm)
    Route::post('/stock/equipment-types', [EquipmentTypeController::class, 'store'])->name('stock.equipment-types.store');
    Route::put('/stock/equipment-types/{equipmentType}', [EquipmentTypeController::class, 'update'])->name('stock.equipment-types.update');
    Route::delete('/stock/equipment-types/{equipmentType}', [EquipmentTypeController::class, 'destroy'])->name('stock.equipment-types.destroy');

    // Stock Management - Vehicle/Equipment Maintenance Logs
    Route::post('/stock/vehicles/{vehicle}/maintenance-logs', [VehicleMaintenanceLogController::class, 'store'])->name('stock.vehicles.maintenance-logs.store');
    Route::put('/stock/vehicles/maintenance-logs/{maintenanceLog}', [VehicleMaintenanceLogController::class, 'update'])->name('stock.vehicles.maintenance-logs.update');
    Route::delete('/stock/vehicles/maintenance-logs/{maintenanceLog}', [VehicleMaintenanceLogController::class, 'destroy'])->name('stock.vehicles.maintenance-logs.destroy');

    // Stock Management - Vehicle Usage / Location (rental tracking)
    Route::get('/stock/vehicle-usage', [VehicleUsageController::class, 'index'])->name('stock.vehicle-usage.index');
    Route::post('/stock/vehicle-usage/cell', [VehicleUsageController::class, 'cell'])->name('stock.vehicle-usage.cell');

    // Stock Management - Inventory
    Route::get('/stock/inventory', [StockInventoryController::class, 'index'])->name('stock.inventory.index');
    Route::get('/stock/inventory/export/excel', [StockInventoryController::class, 'exportExcel'])->name('stock.inventory.export-excel');
    Route::get('/stock/inventory/export/pdf', [StockInventoryController::class, 'exportPdf'])->name('stock.inventory.export-pdf');
    // Whole-magasin count (before {inventory}, which would swallow /comptage)
    Route::get('/stock/inventory/comptage', [StockInventoryController::class, 'comptage'])->name('stock.inventory.comptage');
    Route::post('/stock/inventory/comptage', [StockInventoryController::class, 'storeComptage'])->name('stock.inventory.comptage.store');
    Route::get('/stock/inventory/comptage/pdf', [StockInventoryController::class, 'comptagePdf'])->name('stock.inventory.comptage.pdf');
    Route::get('/stock/inventory/{inventory}', [StockInventoryController::class, 'show'])->name('stock.inventory.show');
    Route::get('/stock/inventory/{inventory}/export/excel', [StockInventoryController::class, 'exportMovementsExcel'])->name('stock.inventory.export-movements-excel');
    Route::get('/stock/inventory/{inventory}/export/pdf', [StockInventoryController::class, 'exportMovementsPdf'])->name('stock.inventory.export-movements-pdf');
    Route::post('/stock/inventory/count', [StockInventoryController::class, 'count'])->name('stock.inventory.count');

    // Stock Management - Movements
    Route::get('/stock/movements', [StockMovementController::class, 'index'])->name('stock.movements.index');
    Route::post('/stock/movements/in', [StockMovementController::class, 'stockIn'])->name('stock.movements.in');
    Route::post('/stock/movements/{movement}/annuler', [StockMovementController::class, 'annuler'])->name('stock.movements.annuler');

    // Stock Management - Stock Alerts
    Route::get('/stock/alerts', [StockAlertController::class, 'index'])->name('stock.alerts.index');
    Route::post('/stock/alerts/{alert}/resolve', [StockAlertController::class, 'resolve'])->name('stock.alerts.resolve');
    Route::get('/stock/alerts/unresolved-count', [StockAlertController::class, 'unresolvedCount'])->name('stock.alerts.unresolved-count');

    // Stock Management - Fuel Transactions
    // A fill-up is recorded from Sorties de Stock (stock.manual-entries.store with a Carburant product)
    Route::get('/stock/fuel-transactions', [FuelTransactionController::class, 'index'])->name('stock.fuel-transactions.index');
    Route::get('/stock/fuel-transactions/{transaction}', [FuelTransactionController::class, 'show'])->name('stock.fuel-transactions.show');
    Route::delete('/stock/fuel-transactions/{transaction}', [FuelTransactionController::class, 'destroy'])->name('stock.fuel-transactions.destroy');

    // Stock Management - Manual Stock Entries
    Route::get('/stock/manual-entries', [ManualStockEntryController::class, 'index'])->name('stock.manual-entries.index');
    Route::post('/stock/manual-entries', [ManualStockEntryController::class, 'store'])->name('stock.manual-entries.store');
    Route::get('/stock/manual-entries/{manualStockEntry}', [ManualStockEntryController::class, 'show'])->name('stock.manual-entries.show');
    Route::get('/stock/manual-entries/{manualStockEntry}/edit', [ManualStockEntryController::class, 'edit'])->name('stock.manual-entries.edit');
    Route::put('/stock/manual-entries/{manualStockEntry}', [ManualStockEntryController::class, 'update'])->name('stock.manual-entries.update');
    Route::delete('/stock/manual-entries/{manualStockEntry}', [ManualStockEntryController::class, 'destroy'])->name('stock.manual-entries.destroy');

    // Stock Management - Exit Types (the "Type de Sortie" options — configurable per farm)
    Route::post('/stock/exit-types', [StockExitTypeController::class, 'store'])->name('stock.exit-types.store');
    Route::put('/stock/exit-types/{exitType}', [StockExitTypeController::class, 'update'])->name('stock.exit-types.update');
    Route::delete('/stock/exit-types/{exitType}', [StockExitTypeController::class, 'destroy'])->name('stock.exit-types.destroy');

    // Stock Management - Reports & Analytics
    Route::get('/stock/reports', [StockReportController::class, 'index'])->name('stock.reports.index');
    Route::get('/stock/reports/inventory-value', [StockReportController::class, 'inventoryValue'])->name('stock.reports.inventory-value');
    Route::get('/stock/reports/movement-history', [StockReportController::class, 'movementHistory'])->name('stock.reports.movement-history');
    Route::get('/stock/reports/consumption-by-operation', [StockReportController::class, 'consumptionByOperation'])->name('stock.reports.consumption-by-operation');
    Route::get('/stock/reports/cost-per-hectare', [StockReportController::class, 'costPerHectare'])->name('stock.reports.cost-per-hectare');
    Route::get('/stock/reports/suivi-engrais', [StockReportController::class, 'suiviEngrais'])->name('stock.reports.suivi-engrais');
    Route::get('/stock/reports/suivi-engrais/export', [StockReportController::class, 'suiviEngraisExport'])->name('stock.reports.suivi-engrais.export');
    Route::get('/stock/reports/cost-per-vehicle', [StockReportController::class, 'costPerVehicle'])->name('stock.reports.cost-per-vehicle');
    Route::get('/stock/reports/stock-turnover', [StockReportController::class, 'stockTurnover'])->name('stock.reports.stock-turnover');
    // The magasinier executes a treatment order (its products leave the magasin) or takes it back.
    Route::post('/technique/traitements/{ordre}/executer', [OrdreTraitementController::class, 'executer'])->name('technique.traitements.executer');
    Route::post('/technique/traitements/{ordre}/annuler-execution', [OrdreTraitementController::class, 'annulerExecution'])->name('technique.traitements.annuler-execution');
    }); // end access.domain:stock group

    // Treatment orders: read by the technicien and the magasinier, written by the technicien.
    Route::middleware(['access.domain:technique,stock', 'prix.masques'])->group(function () {
        Route::get('/technique/traitements', [OrdreTraitementController::class, 'index'])->name('technique.traitements.index');
        Route::get('/technique/traitements/registre', [OrdreTraitementController::class, 'registre'])->name('technique.traitements.registre');
        Route::get('/technique/traitements/{ordre}/pdf', [OrdreTraitementController::class, 'pdf'])->name('technique.traitements.pdf');
    });
    Route::middleware(['access.domain:technique', 'prix.masques'])->group(function () {
        Route::post('/technique/traitements', [OrdreTraitementController::class, 'store'])->name('technique.traitements.store');
        Route::put('/technique/traitements/{ordre}', [OrdreTraitementController::class, 'update'])->name('technique.traitements.update');
        Route::post('/technique/traitements/{ordre}/annuler', [OrdreTraitementController::class, 'annuler'])->name('technique.traitements.annuler');
    });

    // The daily irrigation sheet: the irrigators (today's and yesterday's) and the technicien.
    Route::middleware('access.domain:irrigation,technique')->group(function () {
        Route::get('/technique/irrigation', [IrrigationController::class, 'index'])->name('technique.irrigation.index');
        Route::get('/technique/irrigation/compteur', [IrrigationController::class, 'compteur'])->name('technique.irrigation.compteur');
        Route::get('/technique/irrigation/rapport', [IrrigationController::class, 'rapport'])->name('technique.irrigation.rapport');
        Route::get('/technique/irrigation/export', [IrrigationController::class, 'export'])->name('technique.irrigation.export');
        Route::post('/technique/irrigation', [IrrigationController::class, 'store'])->name('technique.irrigation.store');
        Route::put('/technique/irrigation/{journal}', [IrrigationController::class, 'update'])->name('technique.irrigation.update');
    });
    Route::delete('/technique/irrigation/{journal}', [IrrigationController::class, 'destroy'])->middleware('access.domain:technique')->name('technique.irrigation.destroy');

    // Achats — the responsable d'achat's: the farm's bills, the supplier list (the magasinier
    // picks from it on a réception and reads it), and the bills that touch the pointage with the
    // labour contracts (the pointeur reads them: they're in the period's cost). Writing is Achats
    // saisie only.
    Route::middleware('access.domain:achats')->group(function () {
        Route::get('/achats/factures', [FactureController::class, 'index'])->name('achats.factures.index');
        Route::get('/achats/factures/export', [FactureController::class, 'export'])->name('achats.factures.export');
        Route::post('/achats/factures', [FactureController::class, 'store'])->name('achats.factures.store');
        Route::post('/achats/factures/{facture}', [FactureController::class, 'update'])->name('achats.factures.update');
        Route::patch('/achats/factures/{facture}/statut', [FactureController::class, 'statut'])->name('achats.factures.statut');
        Route::delete('/achats/factures/{facture}', [FactureController::class, 'destroy'])->name('achats.factures.destroy');

        Route::post('/achats/fournisseurs', [SupplierController::class, 'store'])->name('achats.fournisseurs.store');
        Route::put('/achats/fournisseurs/{supplier}', [SupplierController::class, 'update'])->name('achats.fournisseurs.update');
        Route::delete('/achats/fournisseurs/{supplier}', [SupplierController::class, 'destroy'])->name('achats.fournisseurs.destroy');

        Route::post('/achats/contrats', [MainOeuvreController::class, 'storeContrat'])->name('achats.contrats.store');
        Route::put('/achats/contrats/{supplier}', [MainOeuvreController::class, 'updateContrat'])->name('achats.contrats.update');
        Route::delete('/achats/contrats/{supplier}', [MainOeuvreController::class, 'destroyContrat'])->name('achats.contrats.destroy');
    });
    Route::middleware(['access.domain:achats,stock', 'prix.masques'])->group(function () {
        Route::get('/achats/fournisseurs', [SupplierController::class, 'index'])->name('achats.fournisseurs.index');
        Route::get('/achats/fournisseurs/{supplier}', [SupplierController::class, 'show'])->name('achats.fournisseurs.show');
    });
    Route::middleware('access.domain:achats,pointage')->group(function () {
        Route::get('/achats/main-oeuvre', [MainOeuvreController::class, 'index'])->name('achats.main-oeuvre.index');
        Route::get('/achats/main-oeuvre/export', [MainOeuvreController::class, 'export'])->name('achats.main-oeuvre.export');
        // A pointeur only gets a bill tied to the pointage's (FactureController::document()).
        Route::get('/achats/factures/{facture}/document', [FactureController::class, 'document'])->name('achats.factures.document');
    });

    // Charges de la ferme: Pointage and Stock read together (checked in the controller).
    Route::get('/analyses/charges', [ChargesFermeController::class, 'index'])->name('analytics.charges');
    Route::get('/analyses/charges/export', [ChargesFermeController::class, 'export'])->name('analytics.charges.export');
    }); // end farm.selected group
});

Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

require __DIR__.'/auth.php';
