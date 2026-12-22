<?php declare(strict_types=1);

namespace TaxEbay\Core\Listing;

use TaxEbay\Core\Api\EbayApiException;

/** Prüftor 22.12.: right after the opt-in to business policies eBay may refuse the policy API for a while — try again later. */
final class OptInPending extends EbayApiException
{
}
