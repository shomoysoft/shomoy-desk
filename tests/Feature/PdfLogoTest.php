<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\PaymentRequest;
use App\Models\Project;
use App\Models\Setting;
use App\Services\DocumentGenerator;
use App\Support\PdfLogo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PdfLogoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(Document::DISK);
        Storage::fake('public');
    }

    public function test_large_transparent_logo_is_downscaled_once_and_keeps_transparency(): void
    {
        $original = $this->storeLogo(2000, 1500);

        $path = PdfLogo::for($original);

        $this->assertNotSame($original, $path);
        $this->assertSame([320, 240], array_slice(getimagesize($path), 0, 2));

        $corner = imagecolorsforindex($image = imagecreatefrompng($path), imagecolorat($image, 0, 0));
        $this->assertSame(127, $corner['alpha']);

        $this->assertSame($path, PdfLogo::for($original));
        $this->assertCount(1, Storage::disk('local')->files('pdf-logos'));
    }

    public function test_small_logo_is_used_as_is(): void
    {
        $original = $this->storeLogo(200, 100);

        $this->assertSame($original, PdfLogo::for($original));
    }

    public function test_logo_too_large_to_decode_is_left_out(): void
    {
        $original = $this->storeLogo(200, 100);
        // Claim 20000 x 20000 pixels in the PNG header without creating such an image.
        file_put_contents($original, substr_replace(file_get_contents($original), pack('NN', 20000, 20000), 16, 8));

        $this->assertNull(PdfLogo::for($original));
    }

    public function test_payment_request_pdf_embeds_the_downscaled_logo(): void
    {
        $this->storeLogo(2000, 1500);
        Setting::put(['logo' => 'settings/logo.png']);
        $request = PaymentRequest::create([
            'project_id' => Project::factory()->create()->id, 'stage' => 'Advance', 'amount' => 17500, 'issue_date' => today(),
        ]);

        $document = DocumentGenerator::paymentRequest($request);

        $pdf = Storage::disk(Document::DISK)->get($document->file_path);
        $this->assertStringContainsString('/Width 320', $pdf);
        $this->assertStringNotContainsString('/Width 2000', $pdf);
    }

    /** A transparent PNG with an opaque block in the middle. */
    private function storeLogo(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
        imagefilledrectangle($image, intdiv($width, 4), intdiv($height, 4), intdiv($width, 2), intdiv($height, 2), imagecolorallocate($image, 30, 58, 138));

        ob_start();
        imagepng($image);
        Storage::disk('public')->put('settings/logo.png', ob_get_clean());

        return Storage::disk('public')->path('settings/logo.png');
    }
}
