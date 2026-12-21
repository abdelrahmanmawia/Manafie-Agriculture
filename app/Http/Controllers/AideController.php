<?php

namespace App\Http\Controllers;

use App\Services\GuideService;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** The in-app guide, for every account: only the sections of what it can open (GuideService). */
class AideController extends Controller
{
    public function index(Request $request, GuideService $guide)
    {
        $user = $request->user();

        return Inertia::render('Aide/Index', [
            'role' => $guide->roleLabel($user),
            'niveaux' => $guide->niveaux($user),
            'sections' => $guide->sections($user, $this->scopedFarmId($request)),
            'division' => $user->enterprise?->name,
            'application' => $guide->application($user),
        ]);
    }

    /** "Ne plus afficher" on the Bienvenue card. */
    public function vu(Request $request)
    {
        $request->user()->forceFill(['guide_vu_at' => now()])->save();

        return redirect()->back();
    }
}
