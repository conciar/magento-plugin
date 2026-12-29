<?php
declare(strict_types=1);

namespace Conciar\Connect\Model\Voucher;

use Conciar\Connect\Model\Api;
use Conciar\Connect\Model\ApiException;
use Conciar\Connect\Model\State;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\DataObject\IdentityGeneratorInterface;
use Magento\Framework\Serialize\Serializer\Json;
use Psr\Log\LoggerInterface;

/**
 * Asks Conciar what codes are worth for a cart, and takes them when the order is placed.
 */
class Vouchers
{
    /** Seconds an answer counts: the same cart is worked out several times per page. */
    private const FRESH = 60;

    /** Seconds before asking again after Conciar did not answer. */
    private const DOWN = 20;

    /**
     * @param Api $api
     * @param State $state
     * @param CacheInterface $cache
     * @param Json $json
     * @param IdentityGeneratorInterface $ids
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly Api $api,
        private readonly State $state,
        private readonly CacheInterface $cache,
        private readonly Json $json,
        private readonly IdentityGeneratorInterface $ids,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * What each code is worth.
     *
     * @param int $website
     * @param array $request
     * @return array rows as the API gives them, in the order of the codes
     * @throws ApiException
     */
    public function check(int $website, array $request): array
    {
        $key = $this->key($website, $request);
        $known = $this->cache->load($key);
        if ($known) {
            return $this->json->unserialize($known);
        }
        if ($this->cache->load('conciar_down_' . $website)) {
            throw new ApiException('Conciar could not be reached. Try again in a moment.', 0, 'unreachable');
        }
        try {
            $rows = $this->api->post($website, 'vouchers/check', $request, 5)['codes'];
        } catch (ApiException $e) {
            if (!$e->refused()) {
                $this->cache->save('1', 'conciar_down_' . $website, [], self::DOWN);
            }
            throw $e;
        }
        $this->cache->save($this->json->serialize($rows), $key, [], self::FRESH);

        return $rows;
    }

    /**
     * Take the coupons and the money.
     *
     * @param int $website
     * @param array $request the one the amounts were worked out with
     * @param float[] $expected what the customer saw for each code
     * @return string the key of the reservation
     * @throws ApiException with status 409 when something is worth another amount now
     */
    public function reserve(int $website, array $request, array $expected): string
    {
        $this->cache->remove($this->key($website, $request)); // What was a balance before is not after this.
        $key = $this->ids->generateId();
        // Noted before asking: if this process dies, the cron job gives everything back.
        $this->state->db()->insert($this->state->table('conciar_reservation'), ['id' => $key, 'website_id' => $website]);
        try {
            $this->api->post($website, 'vouchers/reserve', $request + ['key' => $key, 'expected' => $expected], 10);
        } catch (ApiException $e) {
            $this->release($website, $key);
            throw $e;
        }

        return $key;
    }

    /**
     * Give a reservation back. When Conciar can't be reached the cron job tries again.
     *
     * @param int $website
     * @param string $key
     */
    public function release(int $website, string $key): void
    {
        try {
            $this->api->post($website, 'vouchers/release', ['key' => $key], 10);
            $this->placed($key);
        } catch (ApiException $e) {
            $this->logger->warning("Conciar reservation $key could not be released yet: " . $e->getMessage());
        }
    }

    /**
     * An order carries the reservation now; from here on Conciar follows the order.
     *
     * @param string $key
     */
    public function placed(string $key): void
    {
        $this->state->db()->delete($this->state->table('conciar_reservation'), ['id = ?' => $key]);
    }

    /**
     * Reservations whose process stopped halfway.
     *
     * @param int $website
     */
    public function cleanUp(int $website): void
    {
        $db = $this->state->db();
        $keys = $db->fetchPairs(
            $db->select()->from($this->state->table('conciar_reservation'), ['id', 'created_at'])
                ->where('website_id = ?', $website)->where('created_at < NOW() - INTERVAL 10 MINUTE')->limit(100)
        );
        foreach ($keys as $key => $since) {
            $ordered = $db->fetchOne(
                $db->select()->from($this->state->table('sales_order'), 'entity_id')
                    ->where('created_at >= ? - INTERVAL 1 DAY', $since)->where('conciar_applied LIKE ?', '%' . $key . '%')->limit(1)
            );
            $ordered ? $this->placed((string) $key) : $this->release($website, (string) $key);
        }
    }

    /**
     * Remember what the customer sees the codes are worth.
     *
     * Kept outside the database: a checkout that is stopped undoes what it wrote there.
     *
     * @param int $quoteId
     * @param array $codes
     */
    public function shown(int $quoteId, array $codes): void
    {
        $this->cache->save($this->amounts($codes), 'conciar_shown_' . $quoteId, [], 86400);
    }

    /**
     * Whether the codes are worth something else than the customer last saw.
     *
     * @param int $quoteId
     * @param array $codes
     */
    public function differs(int $quoteId, array $codes): bool
    {
        $shown = $this->cache->load('conciar_shown_' . $quoteId);

        return $shown && $shown !== $this->amounts($codes);
    }

    /**
     * The amounts, to compare.
     *
     * @param array $codes
     */
    private function amounts(array $codes): string
    {
        return $this->json->serialize(array_map(static fn (array $c) => $c['label'] . ' ' . number_format($c['amount'], 2, '.', ''), $codes));
    }

    /**
     * Where the answer to a request is cached.
     *
     * @param int $website
     * @param array $request
     */
    private function key(int $website, array $request): string
    {
        return 'conciar_voucher_' . $website . '_' . hash('sha256', $this->json->serialize($request));
    }
}
