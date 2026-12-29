<?php
declare(strict_types=1);

namespace Conciar\Connect\Model\Order;

use Conciar\Connect\Model\Account;
use Conciar\Connect\Model\Api;
use Conciar\Connect\Model\ApiException;
use Conciar\Connect\Model\State;
use Conciar\Connect\Model\Stock\Backend;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Sales\Api\Data\ShipmentCommentCreationInterfaceFactory;
use Magento\Sales\Api\Data\ShipmentCreationArgumentsExtensionInterfaceFactory;
use Magento\Sales\Api\Data\ShipmentCreationArgumentsInterface;
use Magento\Sales\Api\Data\ShipmentCreationArgumentsInterfaceFactory;
use Magento\Sales\Api\Data\ShipmentItemCreationInterfaceFactory;
use Magento\Sales\Api\Data\ShipmentTrackCreationInterfaceFactory;
use Magento\Sales\Api\ShipOrderInterface;
use Magento\Sales\Model\Order\Item;
use Psr\Log\LoggerInterface;

/**
 * Orders shipped from Conciar: makes the shipment here, with its tracking code. The mail to the customer
 * is Magento's own.
 */
class Shipments
{
    /** Carriers Magento can follow a parcel of. */
    private const CARRIERS = ['dhl', 'fedex', 'ups', 'usps'];

    /**
     * @param Api $api
     * @param Account $account
     * @param State $state
     * @param Book $book
     * @param Describer $describer
     * @param Backend $stock
     * @param ShipOrderInterface $ship
     * @param ShipmentItemCreationInterfaceFactory $items
     * @param ShipmentTrackCreationInterfaceFactory $tracks
     * @param ShipmentCommentCreationInterfaceFactory $comments
     * @param ShipmentCreationArgumentsInterfaceFactory $arguments
     * @param ShipmentCreationArgumentsExtensionInterfaceFactory $extensions
     * @param Json $json
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly Api $api,
        private readonly Account $account,
        private readonly State $state,
        private readonly Book $book,
        private readonly Describer $describer,
        private readonly Backend $stock,
        private readonly ShipOrderInterface $ship,
        private readonly ShipmentItemCreationInterfaceFactory $items,
        private readonly ShipmentTrackCreationInterfaceFactory $tracks,
        private readonly ShipmentCommentCreationInterfaceFactory $comments,
        private readonly ShipmentCreationArgumentsInterfaceFactory $arguments,
        private readonly ShipmentCreationArgumentsExtensionInterfaceFactory $extensions,
        private readonly Json $json,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Read what was shipped since the last time.
     *
     * @param int $website
     * @throws ApiException
     */
    public function pull(int $website): void
    {
        if (!$this->account->has($website, 'shipments') || !$this->account->sendsOrders($website)) {
            return;
        }
        do {
            $answer = $this->api->get($website, 'shipments', ['after' => (int) $this->state->get($website, 'shipment_cursor')]);
            foreach ($answer['shipments'] as $shipment) {
                $this->apply($shipment);
            }
            $this->state->set($website, 'shipment_cursor', $answer['next']);
        } while ($answer['more']);
    }

    /**
     * Try the shipments that could not be made again.
     *
     * @param int $website
     */
    public function retry(int $website): void
    {
        $failed = $this->state->get($website, 'failed_shipments') ?? [];
        $this->state->forget($website, 'failed_shipments');
        foreach ($failed as $row) {
            $this->apply($row['shipment']);
        }
    }

    /**
     * Make one shipment, unless this order already has it: Conciar repeats the last minutes, so nothing is missed.
     *
     * @param array $shipment
     */
    private function apply(array $shipment): void
    {
        $rootId = (int) $shipment['order_external_id'];
        $row = $this->book->row($rootId);
        $known = $row && $row['shipments'] ? $this->json->unserialize($row['shipments']) : [];
        if (!$row || in_array($shipment['id'], $known, true)) {
            return;
        }
        // Noted first: a shipment that failed halfway must not be made twice. The merchant can retry it.
        $this->book->update($rootId, ['shipments' => $this->json->serialize([...$known, $shipment['id']])]);
        try {
            $this->make($rootId, $shipment);
        } catch (\Throwable $e) {
            $this->logger->error("Shipment {$shipment['id']} from Conciar could not be made: " . $e->getMessage(), ['exception' => $e]);
            $this->book->update($rootId, ['shipments' => $this->json->serialize($known)]);
            $website = (int) $row['website_id'];
            $failed = $this->state->get($website, 'failed_shipments') ?? [];
            $failed[$shipment['id']] = ['id' => $rootId, 'message' => mb_substr($e->getMessage(), 0, 300), 'shipment' => $shipment];
            $this->state->set($website, 'failed_shipments', array_slice($failed, -50, null, true));
        }
    }

    /**
     * Make the shipment with Magento's own service.
     *
     * @param int $rootId
     * @param array $shipment
     */
    private function make(int $rootId, array $shipment): void
    {
        $alive = array_filter($this->book->chain($rootId), static fn ($order) => !$order->isCanceled());
        $sent = array_column($shipment['lines'], 'qty', 'external_id');
        $quantities = [];
        $skus = [];
        foreach ($this->describer->parts($alive) as $key => ['order' => $order, 'price' => $price, 'product' => $product]) {
            // Without lines everything that was left has gone out.
            if (!$product || $product->getIsVirtual() || ($sent && !isset($sent[$key]))) {
                continue;
            }
            [$item, $per] = $this->shipped($price, $product);
            $quantity = min((float) $item->getQtyToShip(), $sent ? ceil($sent[$key] / $per) : INF);
            if ($quantity > 0) {
                $quantities[$order->getId()][$item->getId()] = $quantity;
                $skus[$order->getId()][(int) $product->getProductId()] = [$product->getSku(), $quantity * $per];
            }
        }

        foreach ($quantities as $orderId => $items) {
            $create = [];
            foreach ($items as $itemId => $quantity) {
                $create[] = $this->items->create()->setOrderItemId($itemId)->setQty($quantity);
            }
            $comment = $shipment['tracking_url'] ? $this->comments->create()->setComment($shipment['tracking_url'])->setIsVisibleOnFront(1) : null;
            $website = (int) $this->book->row((int) $orderId)['website_id'];
            $this->ship->execute($orderId, $create, true, $comment !== null, $comment, $this->tracks($shipment), [], $this->from($website, $skus[$orderId]));
        }
    }

    /**
     * The row Magento ships, and how many units of the product are in one of it.
     *
     * @param Item|null $price
     * @param Item $product
     * @return array{0: Item, 1: float}
     */
    private function shipped(?Item $price, Item $product): array
    {
        $parent = $product->getParentItem();
        if (!$parent || ($parent->getProductType() !== 'configurable' && $parent->isShipSeparately())) {
            return [$product, 1.0];
        }

        return [$parent, max(1.0, $product->getQtyOrdered() / max(1.0, (float) $parent->getQtyOrdered()))];
    }

    /**
     * The tracking code.
     *
     * @param array $shipment
     */
    private function tracks(array $shipment): array
    {
        if (!$shipment['tracking_number']) {
            return [];
        }
        $title = (string) ($shipment['carrier'] ?: 'Conciar');
        $code = 'custom';
        foreach (self::CARRIERS as $carrier) {
            if (preg_match('/\b' . $carrier . '\b/i', $title)) {
                $code = $carrier;
            }
        }

        return [$this->tracks->create()->setCarrierCode($code)->setTitle($title)->setTrackNumber((string) $shipment['tracking_number'])];
    }

    /**
     * Where the parcel leaves from: the first source that has everything in it.
     *
     * @param int $website
     * @param array<int, array{0: string, 1: float}> $goods
     */
    private function from(int $website, array $goods): ?ShipmentCreationArgumentsInterface
    {
        if (!$this->stock->hasSources()) {
            return null;
        }
        $extension = $this->extensions->create();
        $source = $this->stock->sourceWith($website, $goods);
        if (!$source || !method_exists($extension, 'setSourceCode')) {
            return null;
        }
        $extension->setSourceCode($source);

        return $this->arguments->create()->setExtensionAttributes($extension);
    }
}
