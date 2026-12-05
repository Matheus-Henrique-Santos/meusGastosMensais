<?php

namespace App\Banking;

use RuntimeException;

/**
 * The provider could not answer (down, consent expired, rejected credentials). The
 * connection is marked with the error so the person sees it; nothing is written.
 */
class ProviderUnavailable extends RuntimeException {}
