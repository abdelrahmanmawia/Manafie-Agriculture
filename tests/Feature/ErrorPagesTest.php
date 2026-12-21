<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** The app's own French error pages, and an expired session sent back to the login. */
class ErrorPagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Route::middleware('web')->post('/_essai/419', fn () => throw new TokenMismatchException);
        Route::middleware('web')->get('/_essai/403', fn () => abort(403, 'Réservé au pointeur.'));
    }

    public function test_an_unknown_page_is_the_french_404(): void
    {
        $this->get('/page-qui-nexiste-pas')
            ->assertNotFound()
            ->assertInertia(fn (Assert $page) => $page->component('Error')->where('status', 404));
    }

    public function test_a_refusal_shows_its_own_message(): void
    {
        $this->actingAs(User::factory()->create())->get('/_essai/403')
            ->assertForbidden()
            ->assertInertia(fn (Assert $page) => $page->component('Error')->where('message', 'Réservé au pointeur.'));
    }

    public function test_an_api_call_still_gets_json(): void
    {
        $this->getJson('/page-qui-nexiste-pas')->assertNotFound()->assertJsonStructure(['message']);
    }

    public function test_an_expired_session_goes_to_the_login_and_back(): void
    {
        $this->from('/pointage/quinzaines')->post('/_essai/419')
            ->assertRedirect(route('login'))
            ->assertSessionHas('status')
            ->assertSessionHas('url.intended', '/pointage/quinzaines');
    }

    public function test_it_never_sends_back_to_another_site(): void
    {
        $this->from('https://ailleurs.example/piege')->post('/_essai/419')
            ->assertRedirect(route('login'))
            ->assertSessionHas('url.intended', route('dashboard'));
    }

    public function test_a_signed_in_user_stays_on_the_page_with_a_message(): void
    {
        $this->actingAs(User::factory()->create())
            ->from('/pointage/quinzaines')->post('/_essai/419')
            ->assertRedirect('/pointage/quinzaines')
            ->assertSessionHas('error');
    }
}
