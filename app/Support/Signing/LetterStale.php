<?php

declare(strict_types=1);

namespace App\Support\Signing;

use RuntimeException;

/** KEJ-001: the letter's decision is no longer current; the letter fails instead of going live. */
final class LetterStale extends RuntimeException {}
