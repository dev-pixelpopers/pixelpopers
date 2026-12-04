<?php

namespace Tests\Feature;

use App\Filament\Resources\ServiceResource\Pages\EditService;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** Every "Show … on the page" switch on a service hides its section, and switching it back on shows it again. */
class ServiceVisibilityTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    public function test_each_section_switch_hides_and_shows_its_section(): void
    {
        $this->actingAs(User::first());
        $service = Service::where('slug', 'digital-marketing')->firstOrFail();

        foreach (array_keys(Service::SECTIONS) as $key) {
            Livewire::test(EditService::class, ['record' => $service->getRouteKey()])
                ->fillForm(["visibility.$key" => false])->call('save')->assertHasNoFormErrors();
            $this->assertContains($key, $this->getJson('/api/v1/services/digital-marketing')->json('data.hidden'), "$key should be hidden");

            Livewire::test(EditService::class, ['record' => $service->getRouteKey()])
                ->fillForm(["visibility.$key" => true])->call('save')->assertHasNoFormErrors();
            $this->assertNotContains($key, $this->getJson('/api/v1/services/digital-marketing')->json('data.hidden'), "$key should be shown again");
        }
    }
}
