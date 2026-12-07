<?php

namespace App\Support;

class TelegramBalanceAnimation
{
    public static function render(): ?string
    {
        if (! extension_loaded('gd')) {
            return null;
        }

        $width = 320;
        $height = 120;
        $animation = 'GIF89a'.pack('vvCCC', $width, $height, 0x70, 0, 0)
            ."\x21\xff\x0bNETSCAPE2.0\x03\x01\x00\x00\x00";
        foreach ([0, 1, 2, 3, 2, 1] as $step) {
            $frame = imagecreate($width, $height);
            imagecolorallocate($frame, 234, 248, 243);
            $halo = imagecolorallocate($frame, 209, 237, 226);
            $gold = imagecolorallocate($frame, 240, 177, 58);
            $edge = imagecolorallocate($frame, 172, 105, 26);
            $shine = imagecolorallocate($frame, 255, 226, 136);
            $y = 63 - $step * 3;
            imagefilledellipse($frame, 160, 60, 94, 94, $halo);
            imagefilledellipse($frame, 160, $y, 63, 63, $edge);
            imagefilledellipse($frame, 160, $y - 3, 62, 57, $gold);
            imageellipse($frame, 160, $y - 3, 49, 46, $shine);
            imagestring($frame, 5, 155, $y - 11, '$', $edge);
            imageline($frame, 204, 35 - $step, 216, 35 - $step, $edge);
            imageline($frame, 210, 29 - $step, 210, 41 - $step, $edge);
            imageline($frame, 109, 78 + $step, 117, 78 + $step, $edge);
            imageline($frame, 113, 74 + $step, 113, 82 + $step, $edge);

            ob_start();
            imagegif($frame);
            $gif = ob_get_clean();
            // GD writes one frame with a global palette. Give it a local palette in the loop.
            $paletteBits = ord($gif[10]) & 7;
            $paletteSize = 3 * (2 << $paletteBits);
            $descriptor = 13 + $paletteSize;
            $animation .= "\x21\xf9\x04\x04".pack('v', $step === 0 ? 80 : 11)."\x00\x00"
                .substr($gif, $descriptor, 9).chr(0x80 | (ord($gif[$descriptor + 9]) & 0x40) | $paletteBits)
                .substr($gif, 13, $paletteSize).substr($gif, $descriptor + 10, -1);
        }

        return $animation."\x3b";
    }
}
