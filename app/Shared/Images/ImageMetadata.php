<?php

namespace App\Shared\Images;

/**
 * Removes what a photo says about its maker and place (EXIF with its GPS tags, XMP, IPTC, comments, text chunks, anything appended after
 * the picture) from JPEG and PNG bytes, without decoding the picture, so no quality is lost. Only what is needed to draw it is kept, with a
 * JPEG's orientation written back alone, or a portrait photo would be shown on its side. Running it twice gives the same bytes.
 */
final class ImageMetadata
{
    private const PNG_SIGNATURE = "\x89PNG\r\n\x1a\n";

    /**
     * A camera's JPEG has some tens of segments. Far more is a file made to cost memory and time (review book7 B-5), and is not read.
     */
    private const JPEG_MOST_SEGMENTS = 5000;

    /** Picture, colour and animation chunks. Every other one (tEXt, zTXt, iTXt, eXIf, tIME, private ones) is dropped. */
    private const PNG_KEPT = ['IHDR', 'PLTE', 'IDAT', 'IEND', 'tRNS', 'cHRM', 'gAMA', 'iCCP', 'sBIT', 'sRGB', 'cICP', 'bKGD', 'hIST', 'pHYs', 'sPLT', 'acTL', 'fcTL', 'fdAT'];

    /**
     * The same picture without metadata; anything that is not `image/jpeg` or `image/png` is returned as it is. Null when the bytes cannot
     * be read as that picture: the caller must then not store them, as nothing says what they carry.
     */
    public static function strip(string $contents, string $mime): ?string
    {
        return match ($mime) {
            'image/jpeg' => self::jpeg($contents),
            'image/png' => self::png($contents),
            default => $contents,
        };
    }

    private static function jpeg(string $in): ?string
    {
        $length = strlen($in);
        if (! str_starts_with($in, "\xFF\xD8")) {
            return null;
        }
        $segments = [];
        $orientation = null;
        $scanned = false;
        $at = 2;
        $read = 0;
        while ($at < $length) {
            // Stray bytes and fill bytes before a marker are skipped, as decoders do.
            $at = strpos($in, "\xFF", $at);
            if ($at === false) {
                break;
            }
            while ($at < $length && $in[$at] === "\xFF") {
                $at++;
            }
            if ($at >= $length) {
                break;
            }
            if (++$read > self::JPEG_MOST_SEGMENTS) {
                return null;
            }
            $marker = ord($in[$at++]);
            // End of the picture. What follows (a second image, a video, a trailer) is left behind.
            if ($marker === 0xD9) {
                break;
            }
            if ($marker === 0x00 || $marker === 0x01 || ($marker >= 0xD0 && $marker <= 0xD8)) {
                continue;
            }
            if ($at + 2 > $length) {
                return null;
            }
            $size = (ord($in[$at]) << 8) | ord($in[$at + 1]);
            if ($size < 2 || $at + $size > $length) {
                return null;
            }
            $body = substr($in, $at + 2, $size - 2);
            $segment = "\xFF".chr($marker).substr($in, $at, $size);
            $at += $size;

            if ($marker === 0xE1 && str_starts_with($body, "Exif\0\0")) {
                $orientation ??= self::orientation(substr($body, 6));
            }
            // Of the application and comment segments only the three that decide how the picture looks stay.
            if (($marker >= 0xE0 && $marker <= 0xEF) || $marker === 0xFE) {
                $keep = ($marker === 0xE0 && str_starts_with($body, "JFIF\0")) || ($marker === 0xE2 && str_starts_with($body, "ICC_PROFILE\0"))
                    || ($marker === 0xEE && str_starts_with($body, 'Adobe'));
                if (! $keep) {
                    continue;
                }
            }
            if ($marker === 0xDA) {
                $scanned = true;
                // The compressed picture follows, up to the next marker that is not a stuffed byte or a restart.
                $end = $at;
                while (($end = strpos($in, "\xFF", $end)) !== false) {
                    $next = $end + 1 < $length ? ord($in[$end + 1]) : 0xD9;
                    if ($next !== 0x00 && $next !== 0xFF && ($next < 0xD0 || $next > 0xD7)) {
                        break;
                    }
                    $end++;
                }
                $end = $end === false ? $length : $end;
                $segment .= substr($in, $at, $end - $at);
                $at = $end;
            }
            $segments[] = $segment;
        }
        if (! $scanned) {
            return null;
        }
        if ($orientation !== null) {
            // JFIF, where present, must stay first.
            $after = isset($segments[0]) && str_starts_with($segments[0], "\xFF\xE0") ? 1 : 0;
            array_splice($segments, $after, 0, [self::orientationSegment($orientation)]);
        }

        return "\xFF\xD8".implode('', $segments)."\xFF\xD9";
    }

    /** The orientation of a TIFF block's first directory when it turns the picture (2 to 8); null otherwise. */
    private static function orientation(string $tiff): ?int
    {
        $order = substr($tiff, 0, 2);
        if (($order !== 'II' && $order !== 'MM') || strlen($tiff) < 8) {
            return null;
        }
        $read = fn (int $at, int $bytes): int => (int) hexdec(bin2hex($order === 'MM' ? substr($tiff, $at, $bytes) : strrev(substr($tiff, $at, $bytes))));
        $directory = $read(4, 4);
        if ($directory < 8 || $directory + 2 > strlen($tiff)) {
            return null;
        }
        $entries = $read($directory, 2);
        for ($i = 0; $i < $entries; $i++) {
            $at = $directory + 2 + $i * 12;
            if ($at + 12 > strlen($tiff)) {
                break;
            }
            if ($read($at, 2) === 0x0112) {
                $value = $read($at + 8, 2);

                return $value >= 2 && $value <= 8 ? $value : null;
            }
        }

        return null;
    }

    /** An EXIF segment that holds the orientation and nothing else. */
    private static function orientationSegment(int $orientation): string
    {
        $body = "Exif\0\0".'MM'.pack('nNn', 42, 8, 1).pack('nnNnn', 0x0112, 3, 1, $orientation, 0).pack('N', 0);

        return "\xFF\xE1".pack('n', strlen($body) + 2).$body;
    }

    private static function png(string $in): ?string
    {
        if (! str_starts_with($in, self::PNG_SIGNATURE)) {
            return null;
        }
        $length = strlen($in);
        $out = self::PNG_SIGNATURE;
        $at = 8;
        $first = true;
        while ($at + 12 <= $length) {
            $size = (int) hexdec(bin2hex(substr($in, $at, 4)));
            $type = substr($in, $at + 4, 4);
            if ($at + 12 + $size > $length || ($first && $type !== 'IHDR')) {
                return null;
            }
            $first = false;
            if (in_array($type, self::PNG_KEPT, true)) {
                $out .= substr($in, $at, 12 + $size);
            }
            if ($type === 'IEND') {
                return $out;
            }
            $at += 12 + $size;
        }

        return null;
    }
}
