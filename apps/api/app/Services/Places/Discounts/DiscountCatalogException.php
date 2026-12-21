<?php

namespace App\Services\Places\Discounts;

use RuntimeException;

/** The list could not be read, or came back in a state that must not replace the stored one. */
class DiscountCatalogException extends RuntimeException {}
