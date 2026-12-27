<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Farm;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

// A page left open across a deploy must be told to reload (409) on its next visit, or it asks for
// the old build's files, which are gone.
class VersionInertiaTest extends TestCase
{
    use RefreshDatabase;

    public function test_la_version_suit_le_manifest_du_build(): void
    {
        $manifest = public_path('build/manifest.json');
        if (! file_exists($manifest)) {
            $this->markTestSkipped('No build: run npm run build first.');
        }

        $version = (new HandleInertiaRequests)->version(Request::create('/'));

        $this->assertSame(md5_file($manifest), $version, 'the build\'s own hash, which changes with every build');
        $this->assertNotSame(md5((string) config('app.asset_url')), $version);
    }

    public function test_une_page_d_une_ancienne_version_est_rechargee(): void
    {
        $farm = Farm::create(['name' => 'Ferme']);
        $user = User::factory()->create(['role' => 'data_entry', 'farm_id' => $farm->id, 'acces_pointage' => 'saisie']);
        $version = (new HandleInertiaRequests)->version(Request::create('/'));

        $this->actingAs($user)
            ->get('/aide', ['X-Inertia' => 'true', 'X-Inertia-Version' => 'ancienne-version'])
            ->assertStatus(409)
            ->assertHeader('X-Inertia-Location');

        $this->actingAs($user)
            ->get('/aide', ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) $version])
            ->assertOk();
    }
}
