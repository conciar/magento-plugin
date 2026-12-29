<?php
declare(strict_types=1);

namespace Conciar\Connect\Model;

use GuzzleHttp\ClientFactory;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\RequestOptions;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Serialize\Serializer\Json;

/**
 * Conciar's API for Magento shops (magento/v1). Every website has its own tokens, stored encrypted.
 */
class Api
{
    /** Kept while the merchant has to do something: "reconnect" or "subscription". */
    public const PROBLEM = 'problem';

    private const TOKENS = 'tokens';

    /**
     * @param ClientFactory $clients
     * @param DeploymentConfig $deployment
     * @param State $state
     * @param EncryptorInterface $encryptor
     * @param Json $json
     */
    public function __construct(
        private readonly ClientFactory $clients,
        private readonly DeploymentConfig $deployment,
        private readonly State $state,
        private readonly EncryptorInterface $encryptor,
        private readonly Json $json
    ) {
    }

    /**
     * Where Conciar is. Another address can be set in app/etc/env.php (conciar/api_url), for testing.
     */
    public function url(): string
    {
        return rtrim((string) ($this->deployment->get('conciar/api_url') ?: 'https://api.conciar.com'), '/');
    }

    /**
     * Read from Conciar.
     *
     * @param int $website
     * @param string $path
     * @param array $query
     * @param float $timeout
     */
    public function get(int $website, string $path, array $query = [], float $timeout = 20): array
    {
        return $this->call($website, 'GET', $path, [RequestOptions::QUERY => $query], $timeout);
    }

    /**
     * Send to Conciar.
     *
     * @param int $website
     * @param string $path
     * @param array $body
     * @param float $timeout
     */
    public function post(int $website, string $path, array $body, float $timeout = 30): array
    {
        return $this->call($website, 'POST', $path, [RequestOptions::JSON => $body], $timeout);
    }

    /**
     * Remove from Conciar.
     *
     * @param int $website
     * @param string $path
     */
    public function delete(int $website, string $path): void
    {
        $this->call($website, 'DELETE', $path, [], 15);
    }

    /**
     * Send a file.
     *
     * @param int $website
     * @param string $path
     * @param array $fields
     * @param string $contents
     * @param string $filename
     */
    public function upload(int $website, string $path, array $fields, string $contents, string $filename): array
    {
        $parts = [['name' => 'file', 'contents' => $contents, 'filename' => $filename]];
        foreach ($fields as $name => $value) {
            $parts[] = ['name' => $name, 'contents' => (string) $value];
        }

        return $this->call($website, 'POST', $path, [RequestOptions::MULTIPART => $parts], 60);
    }

    /**
     * A request with the website's token, renewed when Conciar no longer takes it.
     *
     * @param int $website
     * @param string $method
     * @param string $path
     * @param array $options
     * @param float $timeout
     */
    private function call(int $website, string $method, string $path, array $options, float $timeout): array
    {
        try {
            $token = $this->token($website, $timeout);
            try {
                $answer = $this->request($method, '/magento/v1/' . $path, $options, $timeout, $token);
            } catch (ApiException $e) {
                if ($e->status !== 401) {
                    throw $e;
                }
                // Another process may have renewed the token in between: read it again, once.
                $token = $this->token($website, $timeout, $token);
                $answer = $this->request($method, '/magento/v1/' . $path, $options, $timeout, $token);
            }
        } catch (ApiException $e) {
            if ($e->status === 401) {
                $this->state->set($website, self::PROBLEM, 'reconnect');
            } elseif ($e->status === 402) {
                $this->state->set($website, self::PROBLEM, 'subscription');
            }
            throw $e;
        }
        if ($this->state->get($website, self::PROBLEM)) {
            $this->state->forget($website, self::PROBLEM);
        }

        return $answer;
    }

    /**
     * Any request to Conciar.
     *
     * @param string $method
     * @param string $path
     * @param array $options
     * @param float $timeout
     * @param string|null $token
     * @throws ApiException
     */
    public function request(string $method, string $path, array $options = [], float $timeout = 20, ?string $token = null): array
    {
        $options += [
            RequestOptions::TIMEOUT => $timeout,
            RequestOptions::CONNECT_TIMEOUT => min(5, $timeout),
            RequestOptions::ALLOW_REDIRECTS => false,
            RequestOptions::HTTP_ERRORS => false,
            RequestOptions::HEADERS => ['Accept' => 'application/json', 'User-Agent' => 'ConciarMagento']
                + ($token ? ['Authorization' => 'Bearer ' . $token] : []),
        ];
        try {
            $response = $this->clients->create()->request($method, $this->url() . $path, $options);
        } catch (GuzzleException $e) {
            throw new ApiException('Conciar could not be reached. Try again in a moment.', 0, 'unreachable', ['detail' => $e->getMessage()]);
        }

        $status = $response->getStatusCode();
        try {
            $data = $this->json->unserialize((string) $response->getBody());
        } catch (\InvalidArgumentException) {
            $data = null;
        }
        if ($status < 200 || $status >= 300 || !is_array($data)) {
            $data = is_array($data) ? $data : [];
            throw new ApiException(
                (string) (($data['message'] ?? '') ?: 'Conciar could not handle this request. Try again in a moment.'),
                $status >= 200 && $status < 300 ? 502 : $status,
                (string) ($data['code'] ?? $data['error'] ?? 'http_' . $status),
                $data
            );
        }

        return $data;
    }

    /**
     * A token that is valid now. A refresh token works once, so only one process may use it.
     *
     * @param int $website
     * @param float $patience how long this request may wait for another process
     * @param string|null $rejected the token Conciar just refused
     * @param int $margin seconds it must stay valid
     */
    private function token(int $website, float $patience, ?string $rejected = null, int $margin = 60): string
    {
        $valid = fn (?array $tokens) => $tokens && $tokens['access'] !== $rejected && $tokens['expires'] > time() + $margin;
        $tokens = $this->tokens($website);
        if (!$valid($tokens)) {
            $done = $tokens && $this->state->exclusively('token_' . $website, (int) min(10, ceil($patience)), function () use ($website, $valid, &$tokens) {
                $tokens = $this->tokens($website); // Someone may have finished renewing just before.
                if ($tokens && !$valid($tokens)) {
                    $tokens = $this->refresh($website, $tokens);
                }
            });
            if (!$tokens) {
                throw new ApiException('This website is not connected to Conciar.', 401, 'not_connected');
            }
            if (!$done) {
                throw new ApiException('Conciar could not be reached. Try again in a moment.', 0, 'busy');
            }
        }

        return $tokens['access'];
    }

    /**
     * Swap the refresh token for new tokens.
     *
     * @param int $website
     * @param array $tokens
     */
    private function refresh(int $website, array $tokens): array
    {
        try {
            $answer = $this->request('POST', '/oauth/token', [RequestOptions::JSON => [
                'grant_type' => 'refresh_token',
                'client_id' => $tokens['client_id'],
                'refresh_token' => $tokens['refresh'],
            ]]);
        } catch (ApiException $e) {
            if (in_array($e->status, [400, 401], true)) {
                throw new ApiException('The connection to Conciar has ended. Connect again.', 401, 'not_connected');
            }
            throw $e;
        }

        return $this->store($website, $answer, $tokens['client_id']);
    }

    /**
     * Keep the answer of oauth/token.
     *
     * @param int $website
     * @param array $answer
     * @param string $clientId
     */
    public function store(int $website, array $answer, string $clientId): array
    {
        $tokens = [
            'client_id' => $clientId,
            'access' => $answer['access_token'],
            'refresh' => $answer['refresh_token'],
            'expires' => time() + (int) $answer['expires_in'],
        ];
        $this->state->set($website, self::TOKENS, $this->seal($tokens));

        return $tokens;
    }

    /**
     * Renew long before the refresh token ends (30 days), so a quiet shop stays connected.
     *
     * @param int $website
     */
    public function keepAlive(int $website): void
    {
        $this->token($website, 10, null, 7 * 86400);
    }

    /**
     * Throw the tokens away.
     *
     * @param int $website
     */
    public function forget(int $website): void
    {
        $this->state->forget($website, self::TOKENS, self::PROBLEM);
    }

    /**
     * The tokens of a website.
     *
     * @param int $website
     */
    private function tokens(int $website): ?array
    {
        return $this->open($this->state->get($website, self::TOKENS));
    }

    /**
     * Encrypt with the shop's own key.
     *
     * @param array $data
     */
    public function seal(array $data): string
    {
        return $this->encryptor->encrypt($this->json->serialize($data));
    }

    /**
     * Decrypt what seal() made; null when it can't be read (the shop got another key).
     *
     * @param string|null $sealed
     */
    public function open(?string $sealed): ?array
    {
        try {
            return $sealed ? $this->json->unserialize($this->encryptor->decrypt($sealed)) : null;
        } catch (\InvalidArgumentException) {
            return null;
        }
    }
}
