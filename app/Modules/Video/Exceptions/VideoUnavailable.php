<?php

namespace App\Modules\Video\Exceptions;

use RuntimeException;

/** No video provider can serve this now. */
final class VideoUnavailable extends RuntimeException {}
