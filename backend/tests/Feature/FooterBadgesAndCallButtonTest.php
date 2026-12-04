<?php

namespace Tests\Feature;

use App\Filament\Pages\SiteSettings;
use App\Filament\Resources\FooterBadgeResource\Pages\CreateFooterBadge;
use App\Models\FooterBadge;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** Content → Footer badges, and the floating call button's settings. */
class FooterBadgesAndCallButtonTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    public function test_badges_are_managed_in_the_admin_and_served_in_order(): void
    {
        $this->actingAs(User::first());

        // The migration starts the list with Clutch.
        $this->getJson('/api/v1/footer-badges')->assertOk()
            ->assertJsonPath('data.0.name', 'Reviewed on Clutch')
            ->assertJsonPath('data.0.image', null);

        Livewire::test(CreateFooterBadge::class)
            ->fillForm([
                'name' => 'Trustpilot',
                'image' => 'https://cms.test/storage/uploads/images/trustpilot.svg',
                'url' => 'https://www.trustpilot.com/review/pixelpopers.com',
                'height' => 48,
                'sort_order' => 1,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->getJson('/api/v1/footer-badges')
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.1.name', 'Trustpilot')
            ->assertJsonPath('data.1.url', 'https://www.trustpilot.com/review/pixelpopers.com')
            ->assertJsonPath('data.1.height', 48)
            ->assertJsonPath('data.1.newTab', true);

        // Hidden badges leave the website.
        FooterBadge::where('name', 'Trustpilot')->update(['is_published' => false]);
        FooterBadge::first()->touch();
        $this->getJson('/api/v1/footer-badges')->assertJsonCount(1, 'data');
    }

    public function test_call_button_settings_are_saved_and_public(): void
    {
        $this->actingAs(User::first());

        Livewire::test(SiteSettings::class)
            ->set('data.company_phone', '+1 (202) 555-0147')
            ->set('data.call_button', true)
            ->set('data.call_button_label', 'Ring us')
            ->call('save');

        $this->getJson('/api/v1/site')
            ->assertJsonPath('data.company_phone', '+1 (202) 555-0147')
            ->assertJsonPath('data.call_button', true)
            ->assertJsonPath('data.call_button_label', 'Ring us');

        Livewire::test(SiteSettings::class)->set('data.call_button', false)->call('save');
        $this->getJson('/api/v1/site')->assertJsonPath('data.call_button', false);
    }
}
