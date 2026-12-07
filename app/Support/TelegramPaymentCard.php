<?php

namespace App\Support;

class TelegramPaymentCard
{
    public static function render(string $banner, array $profiles): string
    {
        if (! extension_loaded('gd')) {
            return $banner;
        }

        $width = 640;
        $hero = imagecreatefromstring($banner);
        $heroHeight = (int) round(imagesy($hero) * $width / imagesx($hero));
        $card = imagecreatetruecolor($width, $heroHeight + 112 * count($profiles) + 14);
        $background = imagecolorallocate($card, 255, 255, 255);
        $ink = imagecolorallocate($card, 18, 45, 55);
        $muted = imagecolorallocate($card, 57, 96, 85);
        $line = imagecolorallocate($card, 227, 231, 234);
        imagefill($card, 0, 0, $background);
        imagecopyresampled($card, $hero, 0, 0, 0, 0, $width, $heroHeight, imagesx($hero), imagesy($hero));

        foreach ($profiles as $index => [$label, $name, $details, $portrait]) {
            $top = $heroHeight + 18 + $index * 112;
            $avatar = @imagecreatefromstring($portrait);
            if ($avatar) {
                $side = min(imagesx($avatar), imagesy($avatar));
                imagecopyresampled($card, $avatar, 24, $top + 6, (int) ((imagesx($avatar) - $side) / 2),
                    (int) ((imagesy($avatar) - $side) / 2), 76, 76, $side, $side);
            }
            self::text($card, $label, $top + 17, 13, $muted);
            self::text($card, $name, $top + 47, 20, $ink, true);
            self::text($card, $details, $top + 72, 14, $muted);
            imageline($card, 24, $top + 93, $width - 24, $top + 93, $line);
        }

        ob_start();
        imagejpeg($card, null, 90);

        return ob_get_clean();
    }

    private static function text(\GdImage $card, string $text, int $baseline, int $size, int $color, bool $bold = false): void
    {
        $font = collect([
            'C:/Windows/Fonts/'.($bold ? 'segoeuib' : 'segoeui').'.ttf',
            '/usr/share/fonts/truetype/dejavu/DejaVuSans'.($bold ? '-Bold' : '').'.ttf',
        ])->first(fn ($path) => is_readable($path));

        if ($font && function_exists('imagettfbbox')) {
            $bounds = imagettfbbox($size, 0, $font, $text);
            if ($bounds && $bounds[2] > 490) {
                $size = max(10, (int) floor($size * 490 / $bounds[2]));
            }
            imagettftext($card, $size, 0, 118, $baseline, $color, $font, $text);

            return;
        }

        imagestring($card, $bold ? 5 : 4, 118, $baseline - 15, $text, $color);
    }
}
