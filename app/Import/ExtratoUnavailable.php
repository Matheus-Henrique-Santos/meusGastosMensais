<?php

namespace App\Import;

use RuntimeException;

/**
 * extrato-api could not give an answer about the file (down, slow, refused the key or
 * answered something unexpected). Not about the file itself: see StatementParseError.
 * Messages never carry the file or the response body.
 */
final class ExtratoUnavailable extends RuntimeException {}
