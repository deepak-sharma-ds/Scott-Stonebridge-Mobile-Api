<?php

namespace App\Services\Funnels;

use RuntimeException;

/**
 * Shopify refused to build the quote cart (a variant that is not for sale, for example): the request is at fault, not Shopify.
 */
class QuoteRefusedException extends RuntimeException {}
