<?php

use App\Services\Media\MediaProcessor;

/*
| Which frames of a clip the model gets to see. A reel shows the venue's name
| on its opening title card and its address on the closing frames, so both ends
| must be in the sample — and a busy clip must not be cut to its first seconds.
*/

it('keeps every frame when they fit under the cap', function () {
    expect(MediaProcessor::spreadIndices(5, 12))->toBe([0, 1, 2, 3, 4]);
});

it('spreads the cap over a busy clip, keeping the first and the last frame', function () {
    $picks = MediaProcessor::spreadIndices(40, 12);

    expect($picks)->toHaveCount(12)
        ->and($picks[0])->toBe(0)
        ->and(end($picks))->toBe(39)
        ->and($picks)->toBe(collect($picks)->sort()->values()->all()) // chronological
        ->and($picks)->toBe(array_values(array_unique($picks)))       // no repeats
        // Not the first 12: the tail of the clip is represented.
        ->and($picks)->not->toBe(range(0, 11));
});

it('handles the degenerate caps', function () {
    expect(MediaProcessor::spreadIndices(0, 12))->toBe([])
        ->and(MediaProcessor::spreadIndices(7, 0))->toBe([])
        ->and(MediaProcessor::spreadIndices(7, 1))->toBe([0]);
});

it('samples a static clip from its opening to its closing seconds', function () {
    $times = MediaProcessor::uniformTimes(30_000, 8);

    expect($times)->toHaveCount(8)
        ->and($times[0])->toBe(500)          // the title card, past any fade-in
        ->and(end($times))->toBe(29_500)     // the end card / address
        ->and($times)->toBe(collect($times)->sort()->values()->all());
});

it('keeps a short clip\'s samples inside the clip', function () {
    $times = MediaProcessor::uniformTimes(2_000, 8);

    expect($times[0])->toBe(200)
        ->and(end($times))->toBe(1_800)
        ->and(min($times))->toBeGreaterThanOrEqual(0)
        ->and(max($times))->toBeLessThanOrEqual(2_000);
});

it('returns one opening frame when only one is asked for', function () {
    expect(MediaProcessor::uniformTimes(10_000, 1))->toBe([500])
        ->and(MediaProcessor::uniformTimes(10_000, 0))->toBe([]);
});
