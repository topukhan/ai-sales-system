<?php

declare(strict_types=1);

namespace App\Domain\Catalog\Import;

use RuntimeException;

/** The file as a whole cannot be used. The message is for the merchant. */
final class CsvRejected extends RuntimeException {}
