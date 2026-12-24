<?php

namespace Tests\Unit;

use App\Support\CleanImage;
use Illuminate\Http\UploadedFile;
use PHPUnit\Framework\TestCase;

/**
 * Photos are re-encoded to drop EXIF/GPS. The colour profile must survive, or phone photos
 * (Display P3) look faded.
 */
class CleanImageTest extends TestCase
{
    private function segment(int $marker, string $payload): string
    {
        return "\xFF".chr($marker).pack('n', strlen($payload) + 2).$payload;
    }

    private function jpegWith(string $extraHeaders): string
    {
        $im = imagecreatetruecolor(64, 48);
        imagefilledrectangle($im, 0, 0, 63, 47, imagecolorallocate($im, 190, 30, 60));
        ob_start();
        imagejpeg($im, null, 90);
        $jpeg = (string) ob_get_clean();

        return "\xFF\xD8".$extraHeaders.substr($jpeg, 2);
    }

    public function test_the_colour_profile_is_kept_and_exif_with_gps_is_dropped(): void
    {
        $profile = 'ICC_PROFILE'."\0\x01\x01".str_repeat('DisplayP3-profile-bytes ', 20);
        $exif = 'Exif'."\0\0".'GPSLatitude 23.81 secret-phone-model';
        $path = tempnam(sys_get_temp_dir(), 'img');
        file_put_contents($path, $this->jpegWith($this->segment(0xE1, $exif).$this->segment(0xE2, $profile)));

        [$clean, $ext] = CleanImage::from(new UploadedFile($path, 'p.jpg', 'image/jpeg', null, true));
        @unlink($path);

        $this->assertSame('jpg', $ext);
        $this->assertStringContainsString('DisplayP3-profile-bytes', $clean, 'the ICC profile travels with the photo');
        $this->assertStringNotContainsString('GPSLatitude', $clean);
        $this->assertStringNotContainsString('secret-phone-model', $clean);
        $this->assertInstanceOf(\GdImage::class, imagecreatefromstring($clean), 'still a valid JPEG');
    }

    public function test_a_photo_without_a_profile_is_unchanged_in_that_respect(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'img');
        file_put_contents($path, $this->jpegWith(''));
        [$clean] = CleanImage::from(new UploadedFile($path, 'p.jpg', 'image/jpeg', null, true));
        @unlink($path);

        $this->assertStringNotContainsString('ICC_PROFILE', $clean);
        $this->assertInstanceOf(\GdImage::class, imagecreatefromstring($clean));
    }
}
