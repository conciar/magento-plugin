<?php
declare(strict_types=1);

namespace Conciar\Connect\Model;

use Conciar\Connect\Model\Catalogue\Exporter;
use Conciar\Connect\Model\Catalogue\Importer;
use Conciar\Connect\Model\Order\Book;
use Conciar\Connect\Model\Order\Sender;
use Conciar\Connect\Model\Order\Shipments;
use Conciar\Connect\Model\Stock\Corrections;
use Conciar\Connect\Model\Stock\Stock;
use Conciar\Connect\Model\Voucher\Vouchers;
use Magento\Framework\Math\Random;
use Psr\Log\LoggerInterface;

/**
 * What runs in the background, in the order it has to. Needs only Magento's cron. One process at a
 * time per website.
 */
class Sync
{
    /** Seconds between two times of asking Conciar what changed there. */
    private const EXCHANGE_EVERY = 300;

    /** Seconds between two runs through all products. */
    private const PRODUCTS_EVERY = 3600;

    /**
     * @param Account $account
     * @param Api $api
     * @param State $state
     * @param Corrections $corrections
     * @param Book $book
     * @param Sender $orders
     * @param Stock $stock
     * @param Shipments $shipments
     * @param Exporter $exporter
     * @param Importer $importer
     * @param Vouchers $vouchers
     * @param Random $random
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly Account $account,
        private readonly Api $api,
        private readonly State $state,
        private readonly Corrections $corrections,
        private readonly Book $book,
        private readonly Sender $orders,
        private readonly Stock $stock,
        private readonly Shipments $shipments,
        private readonly Exporter $exporter,
        private readonly Importer $importer,
        private readonly Vouchers $vouchers,
        private readonly Random $random,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Everything both ways except the catalogue. Changes go out every minute, the rest every five.
     *
     * @param int|null $only
     * @param bool $now
     */
    public function exchange(?int $only = null, bool $now = false): void
    {
        $this->sendProducts();
        foreach ($this->websites($only) as $website) {
            $this->attempt($website, 'exchange', fn () => $this->exchangeOne($website, $now));
        }
    }

    /**
     * Products that were changed here.
     */
    private function sendProducts(): void
    {
        $this->state->exclusively('product_changes', 0, function () {
            $this->exporter->flush(array_filter(
                $this->account->websites(),
                fn (int $website) => $this->account->owner($website) === Account::MAGENTO
            ));
        });
    }

    /**
     * One website.
     *
     * @param int $website
     * @param bool $now
     */
    private function exchangeOne(int $website, bool $now): void
    {
        if (!$this->state->get($website, 'adopted')) {
            $this->book->adopt($website);
            $this->state->set($website, 'adopted', true);
        }
        // Another website of the same business may hold corrections of the same stock.
        foreach ($this->account->peers($website) as $peer) {
            $this->corrections->flush($peer, fn (array $ids) => $this->stock->first($peer, $ids));
        }
        $this->orders->flush($website);
        if (!$now && (int) $this->state->get($website, 'exchanged_at') > time() - self::EXCHANGE_EVERY) {
            return;
        }
        if ((int) $this->state->get($website, 'refreshed_at') < time() - 3600) {
            $this->account->refresh($website);
            $this->api->keepAlive($website);
            $this->state->set($website, 'refreshed_at', time());
        }
        $this->vouchers->cleanUp($website);
        $this->orders->keepReservations($website);
        if ($this->account->owner($website) !== '') {
            $this->stock->pull($website);
        }
        $this->shipments->pull($website);
        $this->state->set($website, 'exchanged_at', time());
    }

    /**
     * Go on with the run through all products, for as long as there is time.
     *
     * @param int $seconds
     * @param int|null $only
     * @param bool $now start a new run also when the last one was not long ago
     * @param callable|null $progress
     */
    public function products(int $seconds, ?int $only = null, bool $now = false, ?callable $progress = null): void
    {
        $until = time() + $seconds;
        foreach ($this->websites($only) as $website) {
            if ($this->account->owner($website) !== '') {
                $this->attempt($website, 'products', fn () => $this->productsOf($website, $until, $now, $progress));
            }
        }
    }

    /**
     * One website.
     *
     * @param int $website
     * @param int $until
     * @param bool $now
     * @param callable|null $progress
     */
    private function productsOf(int $website, int $until, bool $now, ?callable $progress): void
    {
        $run = $this->state->get($website, 'products_run');
        $owner = $this->account->owner($website);
        if (!$run || $run['owner'] !== $owner || ($run['done'] && ($now || $run['done'] < time() - self::PRODUCTS_EVERY))) {
            $run = ['id' => $this->random->getRandomString(16), 'owner' => $owner, 'after' => 0, 'done' => null];
        }
        while (!$run['done'] && time() < $until) {
            $next = $owner === Account::CONCIAR
                ? $this->importer->page($website, $run['id'], $run['after'])
                : $this->exporter->page($website, $run['after']);
            $run = ['after' => $next ?? 0, 'done' => $next === null ? time() : null] + $run;
            $this->state->set($website, 'products_run', $run);
            if ($progress) {
                $progress($website, $this->links($website));
            }
        }
    }

    /**
     * How many products are linked.
     *
     * @param int $website
     */
    private function links(int $website): int
    {
        return (int) $this->state->db()->fetchOne(
            $this->state->db()->select()->from($this->state->table('conciar_link'), 'COUNT(*)')->where('website_id = ?', $website)->where('conciar_variant_id = 0')
        );
    }

    /**
     * Send what Conciar refused once more, and read everything again.
     *
     * @param int $website
     */
    public function retry(int $website): void
    {
        $this->book->retry($website);
        $this->attempt($website, 'exchange', fn () => $this->shipments->retry($website));
        $this->state->forget($website, 'exchanged_at', 'refreshed_at', 'products_run');
    }

    /**
     * What the merchant should know, per website.
     *
     * @param int|null $only
     * @return array<int, string[]>
     */
    public function problems(?int $only = null): array
    {
        $problems = [];
        foreach ($this->websites($only) as $website) {
            $problems[$website] = [];
            if ($clash = $this->account->sharesStockWith($website)) {
                $problems[$website][] = (string) __('Products and stock are not synced for this website: it sells from the same stock as "%1", which is connected to another business in Conciar.', $clash);
            } elseif ($this->account->owner($website) === '') {
                $problems[$website][] = (string) __('Connected, but nobody chose yet where products are managed. Until then no products or stock are synced.');
            }
            foreach (['exchange', 'products'] as $job) {
                if ($error = $this->state->get($website, $job . '_error')) {
                    $problems[$website][] = $error['message'];
                }
            }
        }

        return $problems;
    }

    /**
     * The websites to work on.
     *
     * @param int|null $only
     * @return int[]
     */
    private function websites(?int $only): array
    {
        return $only === null ? $this->account->websites() : array_intersect($this->account->websites(), [$only]);
    }

    /**
     * Do something for a website. When it fails the merchant can read why, and the next time tries again.
     *
     * @param int $website
     * @param string $job
     * @param callable $work
     */
    private function attempt(int $website, string $job, callable $work): void
    {
        try {
            $this->state->exclusively($job . '_' . $website, 0, function () use ($website, $job, $work) {
                $work();
                if ($this->state->get($website, $job . '_error')) {
                    $this->state->forget($website, $job . '_error');
                }
            });
        } catch (\Throwable $e) {
            $this->state->set($website, $job . '_error', ['message' => mb_substr($e->getMessage(), 0, 300), 'at' => time()]);
            $this->logger->error("Conciar ($job, website $website): " . $e->getMessage(), ['exception' => $e]);
        }
    }
}
