<?php

namespace App\Http\Controllers;

use App\Services\RechercheService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The search box at the top of every page (fetch, JSON): RechercheService. */
class RechercheController extends Controller
{
    public function index(Request $request, RechercheService $recherche): JsonResponse
    {
        $request->validate(['q' => 'nullable|string|max:100']);
        $texte = (string) $request->query('q', '');

        return response()->json([
            'groupes' => $recherche->rechercher($request->user(), $this->scopedFarmId($request), $texte),
        ]);
    }
}
