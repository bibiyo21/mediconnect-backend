<?php

/*
 * Video consultations (increment 8-1). No provider is connected (D-06): `fake` works only in local and testing, any other value or
 * environment means there is no video.
 */
return [
    'driver' => env('VIDEO_DRIVER', 'fake'),
    'webhook_tolerance_seconds' => 300,
];
