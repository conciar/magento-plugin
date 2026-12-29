<?php
declare(strict_types=1);

namespace Conciar\Connect\Model\Voucher;

use Conciar\Connect\Api\Data\CodeInterface;
use Magento\Framework\DataObject;

/**
 * @inheritdoc
 */
class Code extends DataObject implements CodeInterface
{
    /**
     * @inheritdoc
     */
    public function getId()
    {
        return $this->getData('id');
    }

    /**
     * @inheritdoc
     */
    public function setId($id)
    {
        return $this->setData('id', $id);
    }

    /**
     * @inheritdoc
     */
    public function getKind()
    {
        return $this->getData('kind');
    }

    /**
     * @inheritdoc
     */
    public function setKind($kind)
    {
        return $this->setData('kind', $kind);
    }

    /**
     * @inheritdoc
     */
    public function getLabel()
    {
        return $this->getData('label');
    }

    /**
     * @inheritdoc
     */
    public function setLabel($label)
    {
        return $this->setData('label', $label);
    }

    /**
     * @inheritdoc
     */
    public function getAmount()
    {
        return $this->getData('amount');
    }

    /**
     * @inheritdoc
     */
    public function setAmount($amount)
    {
        return $this->setData('amount', $amount);
    }
}
