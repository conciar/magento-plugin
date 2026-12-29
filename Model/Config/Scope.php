<?php
declare(strict_types=1);

namespace Conciar\Connect\Model\Config;

use Magento\Framework\App\RequestInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * The website the settings page is about.
 */
class Scope
{
    /**
     * @param RequestInterface $request
     * @param StoreManagerInterface $stores
     */
    public function __construct(private readonly RequestInterface $request, private readonly StoreManagerInterface $stores)
    {
    }

    /**
     * The chosen website, or the only one. Null when there are several and none is chosen.
     */
    public function website(): ?int
    {
        $chosen = $this->request->getParam('website');
        if ($chosen) {
            return (int) $this->stores->getWebsite($chosen)->getId();
        }
        $websites = $this->stores->getWebsites();

        return count($websites) === 1 ? (int) reset($websites)->getId() : null;
    }
}
