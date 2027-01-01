<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use Barryvdh\DomPDF\Facade\Pdf;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\PngWriter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;

class BadgeController extends Controller
{
    /**
     * Same farm-scoping shape as EmployeeController::index — Employee is farm-scoped, not
     * enterprise-scoped, so badges are printed per-farm regardless of which division an
     * employee currently belongs to.
     */
    private function scopedEmployees(Request $request)
    {
        $farmId = $this->scopedFarmId($request);
        $enterpriseId = $this->scopedEnterpriseId($request, $farmId);

        // Farm filter first, for every role — see EmployeeController::index for the
        // ?enterprise_id= cross-farm leak this closes (print() would also have minted
        // badge_uuids onto the other farm's employees).
        return Employee::with('enterprise')
            ->where('is_active', true)
            ->where('farm_id', $farmId)
            ->when($enterpriseId, fn ($q) => $q->where('enterprise_id', $enterpriseId))
            ->orderBy('full_name')
            ->get();
    }

    public function index(Request $request)
    {
        return Inertia::render('Pointage/Badges', [
            // What the list shows and searches: not the RIB, address or phone of every worker.
            'employees' => $this->scopedEmployees($request)->each->setVisible(['id', 'matricule', 'full_name', 'cin', 'badge_uuid', 'enterprise_id', 'enterprise', 'is_active']),
            'enterprises' => $this->selectableEnterprises($request),
        ]);
    }

    /**
     * Prints badges for either the given employee_ids or, if none were selected, every
     * active employee currently in scope. Each employee's badge_uuid is generated once and
     * reused forever after — re-printing later must never invalidate badges already handed
     * out and glued to a lanyard.
     */
    public function print(Request $request)
    {
        $employeeIds = $request->query('employee_ids');
        // Was unscoped by farm entirely — any authenticated user could print another
        // farm's employee badges (names, matricules, QR codes) just by supplying its IDs. Same
        // division lock as everywhere else for a user confined to one division.
        $employees = $employeeIds
            ? Employee::whereIn('id', explode(',', $employeeIds))
                ->where('farm_id', $this->scopedFarmId($request))
                ->when($request->user()->enterprise_id, fn ($q, $enterpriseId) => $q->where('enterprise_id', $enterpriseId))
                ->get()
            : $this->scopedEmployees($request);

        foreach ($employees as $employee) {
            if (! $employee->badge_uuid) {
                $employee->badge_uuid = (string) Str::uuid();
                $employee->save();
            }
        }

        // Rendered as real PNGs (GD, no Imagick available on this box) rather than inline SVG —
        // this dompdf install doesn't render inline <svg> at all, confirmed even for a trivial
        // static one, so the QR would silently disappear from the PDF otherwise.
        $writer = new PngWriter;
        $qrDataUris = [];
        foreach ($employees as $employee) {
            $qr = QrCode::create($employee->badge_uuid)->setSize(200)->setMargin(0);
            $qrDataUris[$employee->id] = $writer->write($qr)->getDataUri();
        }

        // Badge photos are on the private disk (EmployeeController::PHOTO_DISK) — dompdf reads
        // them by absolute filesystem path, so resolve those here rather than in the view.
        $photoDisk = Storage::disk(EmployeeController::PHOTO_DISK);
        $photoPaths = [];
        foreach ($employees as $employee) {
            if ($employee->photo_path && $photoDisk->exists($employee->photo_path)) {
                $photoPaths[$employee->id] = $photoDisk->path($employee->photo_path);
            }
        }

        $pdf = Pdf::loadView('badges.print', [
            'employees' => $employees,
            'qrDataUris' => $qrDataUris,
            'photoPaths' => $photoPaths,
        ])->setPaper('a4', 'portrait');

        return $pdf->download('Badges_Pointage.pdf');
    }
}
