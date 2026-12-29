<?php
declare(strict_types=1);

namespace Conciar\Connect\Model;

use Conciar\Connect\Model\Stock\Backend;
use GuzzleHttp\RequestOptions;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Math\Random;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;

/**
 * The connection of a website to a Conciar business: signing in, what Conciar said about it, and the
 * merchant's choices.
 */
class Account
{
    /** Who decides about products: Conciar or this shop. Empty: products are not synced. */
    public const CONCIAR = 'conciar';
    public const MAGENTO = 'magento';

    /** The business a website was connected to last. */
    private const LAST = 'last_guid';

    /**
     * @param State $state
     * @param Api $api
     * @param ScopeConfigInterface $config
     * @param StoreManagerInterface $stores
     * @param Random $random
     * @param Backend $stock
     */
    public function __construct(
        private readonly State $state,
        private readonly Api $api,
        private readonly ScopeConfigInterface $config,
        private readonly StoreManagerInterface $stores,
        private readonly Random $random,
        private readonly Backend $stock
    ) {
    }

    /**
     * What GET magento/v1/connection answered last; null when the website is not connected.
     *
     * @param int $website
     */
    public function get(int $website): ?array
    {
        return $this->state->get($website, 'account');
    }

    /**
     * The connected websites.
     *
     * @return int[]
     */
    public function websites(): array
    {
        return array_keys(array_intersect_key($this->state->everywhere('account'), $this->stores->getWebsites()));
    }

    /**
     * Whether the business has a feature.
     *
     * @param int $website
     * @param string $feature
     */
    public function has(int $website, string $feature): bool
    {
        return (bool) ($this->get($website)['features'][$feature] ?? false);
    }

    /**
     * Whose products count, or '' when products and stock are not synced (now).
     *
     * @param int $website
     */
    public function owner(int $website): string
    {
        return $this->has($website, 'catalogue') && !$this->sharesStockWith($website) ? $this->setting($website, 'products/owner') : '';
    }

    /**
     * Whether paid orders go to Conciar.
     *
     * @param int $website
     */
    public function sendsOrders(int $website): bool
    {
        return $this->has($website, 'orders') && $this->setting($website, 'orders/enabled');
    }

    /**
     * Whether Conciar's coupons and gift cards work.
     *
     * @param int $website
     */
    public function takesVouchers(int $website): bool
    {
        return $this->has($website, 'vouchers') && $this->setting($website, 'vouchers/enabled');
    }

    /**
     * A choice of the merchant.
     *
     * @param int $website
     * @param string $path
     */
    public function setting(int $website, string $path): string
    {
        return (string) $this->config->getValue('conciar/' . $path, ScopeInterface::SCOPE_WEBSITE, $website);
    }

    /**
     * Any setting of the website's default store.
     *
     * @param int $website
     * @param string $path
     */
    public function storeSetting(int $website, string $path): string
    {
        return (string) $this->config->getValue($path, ScopeInterface::SCOPE_STORE, $this->store($website)->getId());
    }

    /**
     * The website's default store view.
     *
     * @param int $website
     */
    public function store(int $website): Store
    {
        return $this->stores->getWebsite($website)->getDefaultStore();
    }

    /**
     * Connected websites of the same business, this one included: Conciar has one count for them.
     *
     * @param int $website
     * @return int[]
     */
    public function peers(int $website): array
    {
        $guid = $this->get($website)['organization']['guid'] ?? null;

        return array_values(array_filter($this->websites(), fn (int $w) => ($this->get($w)['organization']['guid'] ?? null) === $guid));
    }

    /**
     * Another website that already lets another business count the same stock. Two counts can't both be right.
     *
     * @param int $website
     * @return string|null its name
     */
    public function sharesStockWith(int $website): ?string
    {
        foreach (array_diff($this->websites(), $this->peers($website)) as $other) {
            if ($other < $website && $this->setting($other, 'products/owner') !== '' && $this->stock->same($website, $other)) {
                return (string) $this->stores->getWebsite($other)->getName();
            }
        }

        return null;
    }

    /**
     * Ask Conciar again: a merchant may have changed packages, or added a shipping method.
     *
     * @param int $website
     */
    public function refresh(int $website): array
    {
        $account = $this->api->get($website, 'connection');
        $this->state->set($website, 'account', $account);

        return $account;
    }

    // Signing in

    /**
     * Start signing in.
     *
     * @param int $website
     * @param int $adminId the admin who has to finish it
     * @param string $return where in the admin the merchant ends up
     * @return string the page of Conciar to send the merchant to
     */
    public function connect(int $website, int $adminId, string $return): string
    {
        $url = $this->address($website);
        $redirect = $url . 'conciar/connect/callback/website/' . $website;
        $shop = $this->api->request('POST', '/magento/v1/register', [
            RequestOptions::JSON => ['site_url' => $url, 'redirect_uri' => $redirect],
        ]);
        $login = [
            'state' => $this->random->getRandomString(48),
            'verifier' => $this->random->getRandomString(64),
            'client_id' => $shop['client_id'],
            'redirect_uri' => $redirect,
            'admin' => $adminId,
            'return' => $return,
            'until' => time() + 1800,
        ];
        $this->state->set($website, 'login', $this->api->seal($login));

        return $this->api->url() . '/oauth/authorize?' . http_build_query([
            'client_id' => $shop['client_id'],
            'redirect_uri' => $redirect,
            'response_type' => 'code',
            'scope' => 'magento',
            'state' => $login['state'],
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $login['verifier'], true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            'prompt' => 'consent',
        ]);
    }

    /**
     * The website's own address, without a store code. Sent to Conciar and used to come back.
     *
     * @param int $website
     */
    private function address(int $website): string
    {
        $store = $this->store($website);
        $secure = str_starts_with((string) $store->getBaseUrl(UrlInterface::URL_TYPE_WEB, true), 'https://');

        return $store->getBaseUrl(UrlInterface::URL_TYPE_WEB, $secure)
            . ($store->getConfig(Store::XML_PATH_USE_REWRITES) ? '' : 'index.php/');
    }

    /**
     * The sign-in that is going on, if this is its secret.
     *
     * @param int $website
     * @param string $state
     */
    public function login(int $website, string $state): ?array
    {
        $login = $this->api->open($this->state->get($website, 'login'));

        return $login && $state !== '' && hash_equals($login['state'], $state) && $login['until'] >= time() ? $login : null;
    }

    /**
     * The merchant came back. Only the admin who started the sign-in can finish it.
     *
     * @param int $website
     * @param string $code
     * @param string $state
     * @param int $adminId
     * @throws ApiException
     */
    public function finish(int $website, string $code, string $state, int $adminId): void
    {
        $login = $this->login($website, $state);
        if (!$login || $login['admin'] !== $adminId) {
            throw new ApiException('Your sign-in took too long or was started somewhere else. Try again.', 422, 'login_expired');
        }
        $this->state->forget($website, 'login');
        if ($code === '') {
            throw new ApiException('You did not connect Conciar. Nothing was changed.', 422, 'login_cancelled');
        }

        $answer = $this->api->request('POST', '/oauth/token', [RequestOptions::JSON => [
            'grant_type' => 'authorization_code',
            'client_id' => $login['client_id'],
            'redirect_uri' => $login['redirect_uri'],
            'code_verifier' => $login['verifier'],
            'code' => $code,
        ]]);
        $this->api->store($website, $answer, $login['client_id']);
        $guid = $this->refresh($website)['organization']['guid'];
        $before = $this->state->get($website, self::LAST);
        if ($before && $before !== $guid) {
            // Another business: what was linked belongs to the previous one.
            foreach (['conciar_link', 'conciar_order', 'conciar_correction'] as $table) {
                $this->state->db()->delete($this->state->table($table), ['website_id = ?' => $website]);
            }
            $this->state->forget($website, 'connected_at', 'shipment_cursor');
        }
        $this->state->set($website, self::LAST, $guid);
        $this->state->set($website, 'connected_at', $this->state->get($website, 'connected_at') ?? time());
        $this->state->forget($website, 'adopted', 'stock_cursor', 'products_run', 'exchanged_at', 'refreshed_at', Api::PROBLEM);
    }

    /**
     * End the connection. Product links and the moment of the first connection stay: orders placed
     * while disconnected lowered the shop's stock, so connecting again sends them.
     *
     * @param int $website
     * @return bool false when Conciar could not be told
     */
    public function disconnect(int $website): bool
    {
        $told = true;
        try {
            $this->api->delete($website, 'connection');
        } catch (ApiException $e) {
            $told = in_array($e->status, [401, 403], true);
        }
        $this->api->forget($website);
        $this->state->forget($website, 'account', 'adopted', 'stock_cursor', 'products_run');

        return $told;
    }
}
