<?php

use App\Shared\Images\ImageMetadata;

/** Processor seconds, not wall time, so a busy machine does not decide the result. */
function processor_seconds(Closure $work): float
{
    $used = function (): float {
        $r = getrusage();

        return $r['ru_utime.tv_sec'] + $r['ru_stime.tv_sec'] + ($r['ru_utime.tv_usec'] + $r['ru_stime.tv_usec']) / 1_000_000;
    };
    $before = $used();
    $work();

    return $used() - $before;
}

/*
 * Review book11 F-4: 10 MB of crafted bytes cost seconds when the two inner loops stepped one byte or one pair at a time in PHP. Each
 * case is held to a third of what that stepping costs here and now, so the bound moves with the machine.
 */
it('reads a picture of stuffed bytes in one pass and leaves it as it was', function () {
    $picture = "\xFF\xD8\xFF\xDA\x00\x02".str_repeat("\xFF\x00", 5_000_000)."\xFF\xD9";
    $stepping = processor_seconds(function () use ($picture) {
        $at = 6;
        while (($at = strpos($picture, "\xFF", $at)) !== false && ord($picture[$at + 1]) !== 0xD9) {
            $at++;
        }
    });

    expect(processor_seconds(function () use ($picture) {
        expect(ImageMetadata::strip($picture, 'image/jpeg') === $picture)->toBeTrue();
    }))->toBeLessThan($stepping / 3);
});

it('skips a run of fill bytes before a marker in one step', function () {
    $picture = "\xFF\xD8".str_repeat("\xFF", 10_000_000)."\xDA\x00\x02x\xFF\xD9";
    $stepping = processor_seconds(function () use ($picture) {
        $at = 2;
        $length = strlen($picture);
        while ($at < $length && $picture[$at] === "\xFF") {
            $at++;
        }
    });

    expect(processor_seconds(function () use ($picture) {
        expect(ImageMetadata::strip($picture, 'image/jpeg'))->toBe("\xFF\xD8\xFF\xDA\x00\x02x\xFF\xD9");
    }))->toBeLessThan($stepping / 3);
});

it('ends the picture data at the next real marker, or at the end of the file', function (string $data, string $kept) {
    expect(ImageMetadata::strip("\xFF\xD8\xFF\xDA\x00\x02".$data, 'image/jpeg'))->toBe("\xFF\xD8\xFF\xDA\x00\x02".$kept."\xFF\xD9");
})->with([
    'stuffed and restart bytes stay' => ["a\xFF\x00b\xFF\xD0c\xFF\xD7d\xFF\xD9", "a\xFF\x00b\xFF\xD0c\xFF\xD7d"],
    'fill bytes before the end marker' => ["a\xFF\xFF\xD9trailer", "a\xFF"],
    'no end marker' => ['abc', 'abc'],
    'a lone marker byte at the end' => ["abc\xFF", 'abc'],
]);
