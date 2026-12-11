<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** The admin top bar's "Refresh website" button. */
class RefreshWebsiteTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    public function test_the_button_shows_in_the_admin_and_asks_the_website_to_rebuild_everything(): void
    {
        $this->actingAs(User::first());
        $this->assertStringContainsString('Refresh website', view('filament.refresh-website')->render());

        Setting::set('frontend_revalidate_url', 'https://site.test/api/revalidate');
        Setting::set('frontend_revalidate_secret', 'shh');
        Http::fake(['site.test/*' => Http::response(['revalidated' => true])]);

        $this->from('/admin/posts')->post('/admin/refresh-website')->assertRedirect('/admin/posts');

        Http::assertSent(fn ($request) => $request->url() === 'https://site.test/api/revalidate'
            && $request->header('x-revalidate-secret')[0] === 'shh'
            && $request['all'] === true);
    }

    public function test_it_explains_what_is_missing_without_a_revalidation_url(): void
    {
        $this->actingAs(User::first());
        Http::fake();

        $this->from('/admin')->post('/admin/refresh-website')->assertRedirect('/admin');
        Http::assertNothingSent();
    }

    public function test_visitors_cannot_use_it(): void
    {
        $this->post('/admin/refresh-website')->assertForbidden();
    }
}
