<?php
declare(strict_types=1);

namespace Conciar\Connect\Model;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Phrase;

/**
 * Conciar answered with an error, or did not answer (status 0).
 */
class ApiException extends LocalizedException
{
    /**
     * @param string $message
     * @param int $status
     * @param string $reason
     * @param array $data
     */
    public function __construct(
        string $message,
        public readonly int $status = 0,
        public readonly string $reason = '',
        public readonly array $data = []
    ) {
        parent::__construct(new Phrase($message));
    }

    /**
     * Whether Conciar says no to this request itself: asking again would not help.
     */
    public function refused(): bool
    {
        return in_array($this->status, [400, 404, 413, 422], true);
    }
}
