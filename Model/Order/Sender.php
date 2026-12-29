<?php
declare(strict_types=1);

namespace Conciar\Connect\Model\Order;

use Conciar\Connect\Model\Account;
use Conciar\Connect\Model\Api;
use Conciar\Connect\Model\ApiException;
use Conciar\Connect\Model\State;
use Magento\Framework\Serialize\Serializer\Json;
use Psr\Log\LoggerInterface;

/**
 * Sends orders to Conciar, whole and as they are now, each time one changed.
 */
class Sender
{
    /**
     * @param Api $api
     * @param Account $account
     * @param State $state
     * @param Book $book
     * @param Describer $describer
     * @param Json $json
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly Api $api,
        private readonly Account $account,
        private readonly State $state,
        private readonly Book $book,
        private readonly Describer $describer,
        private readonly Json $json,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Send what is waiting.
     *
     * @param int $website
     * @throws ApiException when Conciar can't take them now
     */
    public function flush(int $website): void
    {
        if (!$this->account->sendsOrders($website)) {
            return;
        }
        while ($rows = $this->book->waiting($website, 50)) {
            foreach ($rows as $row) {
                $this->send($website, $row);
            }
        }
    }

    /**
     * Send one order.
     *
     * @param int $website
     * @param array $row
     */
    private function send(int $website, array $row): void
    {
        $chain = $this->book->chain((int) $row['order_id']);
        if (!$chain) {
            $this->book->forget((int) $row['order_id']);

            return;
        }
        if ($row['state'] === 'canceled' && $row['reference'] === null) {
            // Never paid, so Conciar never had it. Its gift card money goes back.
            foreach ($chain as $order) {
                if ($key = $this->describer->applied($order)['reservation'] ?? null) {
                    $this->api->post($website, 'vouchers/release', ['key' => $key]);
                }
            }
            $this->book->sent($row, null, null);

            return;
        }

        $data = $this->describer->describe($website, $chain);
        $hash = hash('sha256', $this->json->serialize($data));
        if (empty($data['lines']) || $hash === $row['hash']) {
            $this->book->sent($row, $row['hash'], $row['reference']);

            return;
        }
        try {
            $answer = $this->api->post($website, 'orders', $data);
        } catch (ApiException $e) {
            if (!$e->refused()) {
                throw $e;
            }
            $this->logger->error("Conciar refused order {$data['number']}: " . $e->getMessage());
            $this->book->refused($row, $e->getMessage());

            return;
        }
        $this->book->sent($row, $hash, $answer['reference']);
    }

    /**
     * Conciar gives gift card money back after a day without an order. Tell it which orders still wait
     * for their payment.
     *
     * @param int $website
     */
    public function keepReservations(int $website): void
    {
        if ((int) $this->state->get($website, 'kept_at') > time() - 6 * 3600) {
            return;
        }
        foreach (array_chunk($this->book->unpaidReservations($website), 200) as $keys) {
            $this->api->post($website, 'vouchers/keep', ['keys' => $keys]);
        }
        $this->state->set($website, 'kept_at', time());
    }
}
