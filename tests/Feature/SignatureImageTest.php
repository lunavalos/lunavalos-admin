<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\EmailSignature;
use App\Models\SignatureAsset;
use App\Models\SignatureMedia;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Toda imagen que viaja en una firma se optimiza al subirla.
 *
 *  1. La biblioteca reduce y comprime sin cambiar el formato (va en la URL).
 *  2. La foto del empleado se reduce y una WebP pasa a JPG (Outlook no la pinta).
 *  3. Los GIF animados no se tocan: GD perdería la animación.
 *  4. El comando optimiza lo ya subido sin romper las URLs pegadas.
 */
class SignatureImageTest extends TestCase
{
    use RefreshDatabase;

    private function user(array $permisos): User
    {
        foreach ($permisos as $p) {
            Permission::firstOrCreate(['name' => $p, 'guard_name' => 'web']);
        }

        return tap(User::factory()->create())->givePermissionTo($permisos);
    }

    /** Degradado con algo de detalle, sin transparencia, como un logo o foto. */
    private function image(int $w, int $h, int $type): string
    {
        $img = imagecreatetruecolor($w, $h);
        for ($x = 0; $x < $w; $x++) {
            imageline($img, $x, 0, $x, $h, imagecolorallocate($img, $x % 256, (int) ($x / $w * 255), 120));
        }
        imagefilledellipse($img, (int) ($w / 2), (int) ($h / 2), (int) ($w / 3), (int) ($h / 2), imagecolorallocate($img, 255, 255, 255));

        $path = tempnam(sys_get_temp_dir(), 'img');
        match ($type) {
            IMAGETYPE_PNG  => imagepng($img, $path, 1),
            IMAGETYPE_JPEG => imagejpeg($img, $path, 100),
            IMAGETYPE_WEBP => imagewebp($img, $path, 100),
        };

        return $path;
    }

    public function test_la_biblioteca_reduce_y_comprime_sin_cambiar_formato(): void
    {
        Storage::fake('public');
        $user = $this->user(['Crear Plantillas de Firma', 'Editar Plantillas de Firma']);
        $original = $this->image(1600, 320, IMAGETYPE_PNG);

        $res = $this->actingAs($user)->postJson(route('signature-media.store'), [
            'draft_key' => 'x',
            'files'     => [new UploadedFile($original, 'linea.png', 'image/png', null, true)],
        ])->assertCreated();

        $media = SignatureMedia::firstOrFail();

        $this->assertStringEndsWith('.png', $media->file_path);
        $this->assertSame(960, $res->json('media.0.width'));
        $this->assertSame(192, $res->json('media.0.height'));
        $this->assertLessThan(filesize($original), $media->size);
        $this->assertSame(Storage::disk('public')->size($media->file_path), $media->size);
    }

    public function test_la_foto_se_reduce_y_una_webp_pasa_a_jpg(): void
    {
        Storage::fake('public');
        $this->withoutVite();
        $user = $this->user(['Gestionar Firmas de Empleados']);
        $client = Client::create(['business_name' => 'Kronos']);

        $this->actingAs($user)->post(route('email-signatures.store'), [
            'client_id' => $client->id,
            'name'      => 'Ana',
            'photo'     => new UploadedFile($this->image(1200, 1200, IMAGETYPE_WEBP), 'ana.webp', 'image/webp', null, true),
        ])->assertSessionHasNoErrors();

        $path = EmailSignature::firstOrFail()->photo_path;
        [$w, $h, $type] = getimagesize(Storage::disk('public')->path($path));

        $this->assertStringEndsWith('.jpg', $path);
        $this->assertSame(IMAGETYPE_JPEG, $type);
        $this->assertSame([300, 300], [$w, $h]);
    }

    public function test_los_gif_animados_no_se_tocan(): void
    {
        Storage::fake('public');
        $user = $this->user(['Gestionar Firmas de Empleados']);
        $client = Client::create(['business_name' => 'Kronos']);

        // Dos bloques de control gráfico = dos cuadros.
        $frame = "\x00\x21\xF9\x04\x00\x00\x00\x00\x00\x2C";
        $gif = 'GIF89a' . pack('vv', 2000, 2000) . "\x00\x00\x00" . $frame . str_repeat('x', 50) . $frame . ';';
        $path = tempnam(sys_get_temp_dir(), 'gif');
        file_put_contents($path, $gif);

        $this->actingAs($user)->post(route('signature-assets.store'), [
            'client_id' => $client->id,
            'slot'      => 'logo',
            'file'      => new UploadedFile($path, 'logo.gif', 'image/gif', null, true),
        ])->assertSessionHasNoErrors();

        $this->assertSame($gif, Storage::disk('public')->get(SignatureAsset::firstOrFail()->file_path));
    }

    public function test_el_comando_optimiza_lo_ya_subido_sin_romper_urls(): void
    {
        Storage::fake('public');
        $disk = Storage::disk('public');
        $client = Client::create(['business_name' => 'Kronos']);

        $disk->put('signature-media/icono.png', file_get_contents($this->image(1500, 1500, IMAGETYPE_PNG)));
        $media = SignatureMedia::create(['name' => 'icono.png', 'file_path' => 'signature-media/icono.png', 'size' => 1]);

        $disk->put('email-signatures/photos/ana.webp', file_get_contents($this->image(800, 800, IMAGETYPE_WEBP)));
        $firma = EmailSignature::create(['client_id' => $client->id, 'name' => 'Ana', 'photo_path' => 'email-signatures/photos/ana.webp']);

        $this->artisan('signatures:optimize-images', ['--dry-run' => true])->assertSuccessful();
        $this->assertTrue($disk->exists('email-signatures/photos/ana.webp'));

        $this->artisan('signatures:optimize-images')->assertSuccessful();

        // La biblioteca conserva la ruta (es la URL pegada en las plantillas)…
        $media->refresh();
        $this->assertSame('signature-media/icono.png', $media->file_path);
        $this->assertSame(960, $media->width);
        $this->assertSame($disk->size('signature-media/icono.png'), $media->size);

        // …y la foto, que se sirve por token, puede cambiar de ruta y formato.
        $firma->refresh();
        $this->assertSame('email-signatures/photos/ana.jpg', $firma->photo_path);
        $this->assertFalse($disk->exists('email-signatures/photos/ana.webp'));
    }
}
