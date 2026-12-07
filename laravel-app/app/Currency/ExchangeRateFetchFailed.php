<?php

namespace App\Currency;

use RuntimeException;

/**
 * The rate provider could not be reached or answered with an error. The message never
 * contains the API key (it is part of the provider's URL), so it is safe to log.
 */
class ExchangeRateFetchFailed extends RuntimeException {}
