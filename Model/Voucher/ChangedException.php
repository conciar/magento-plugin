<?php
declare(strict_types=1);

namespace Conciar\Connect\Model\Voucher;

use Magento\Framework\Exception\LocalizedException;

/**
 * A code is worth something else than the customer saw.
 */
class ChangedException extends LocalizedException
{
}
