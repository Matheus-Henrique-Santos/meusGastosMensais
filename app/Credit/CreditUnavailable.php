<?php

namespace App\Credit;

use RuntimeException;

/**
 * motor-credito could not give an answer (down, slow, refused the key or answered
 * something unexpected). Messages never carry the response body.
 */
final class CreditUnavailable extends RuntimeException {}
