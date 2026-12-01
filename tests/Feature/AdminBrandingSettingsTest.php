<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AdminBrandingSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_upload_branding_images_and_update_only_the_selected_image(): void
    {
        Storage::fake('public');
        $admin = User::create([
            'name' => 'Admin',
            'email' => 'admin@example.test',
            'password' => 'password',
            'role' => 'admin',
        ]);

        $this->actingAs($admin, 'admin')
            ->patch(route('admin.settings.branding'), [
                'site_logo' => $this->fakeLogo('logo.png'),
                'site_favicon' => $this->fakeLogo('favicon.png'),
            ])
            ->assertSessionHas('success');

        $logoPath = substr(Setting::get('site_logo'), strlen('storage/'));
        $faviconPath = substr(Setting::get('site_favicon'), strlen('storage/'));
        Storage::disk('public')->assertExists($logoPath);
        Storage::disk('public')->assertExists($faviconPath);

        $this->patch(route('admin.settings.branding'), [
            'site_logo' => $this->fakeLogo('updated-logo.png'),
        ])->assertSessionHas('success');

        $this->assertSame('storage/'.$faviconPath, Setting::get('site_favicon'));
        Storage::disk('public')->assertMissing($logoPath);
        Storage::disk('public')->assertExists($faviconPath);
        Storage::disk('public')->deleteDirectory('branding');
    }

    public function test_custom_branding_is_used_in_storefront_and_admin_views(): void
    {
        Setting::put([
            'site_logo' => 'images/custom-brand.png',
            'site_favicon' => 'images/custom-icon.ico',
        ]);

        $this->get(route('home'))
            ->assertOk()
            ->assertSee('images/custom-brand.png')
            ->assertSee('images/custom-icon.ico');

        $this->get(route('admin.login'))
            ->assertOk()
            ->assertSee('images/custom-brand.png')
            ->assertSee('images/custom-icon.ico');

        $admin = User::create([
            'name' => 'Admin',
            'email' => 'admin@example.test',
            'password' => 'password',
            'role' => 'admin',
        ]);

        $this->actingAs($admin, 'admin')
            ->get(route('admin.settings'))
            ->assertOk()
            ->assertSee('Save logo and favicon')
            ->assertSee('images/custom-brand.png')
            ->assertSee('images/custom-icon.ico');
    }

    private function fakeLogo(string $filename): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($filename, file_get_contents(public_path('images/surat-nx-logo.png')));
    }
}
