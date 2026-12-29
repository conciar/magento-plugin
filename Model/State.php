<?php
declare(strict_types=1);

namespace Conciar\Connect\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Serialize\Serializer\Json;

/**
 * What the extension remembers per website (table conciar_state), and its locks.
 *
 * Not in the configuration: that is cached, and its values are for the merchant to choose.
 */
class State
{
    /**
     * @param ResourceConnection $resource
     * @param LockManagerInterface $locks
     * @param Json $json
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly LockManagerInterface $locks,
        private readonly Json $json
    ) {
    }

    /**
     * The database, for the classes that keep their own table.
     */
    public function db(): AdapterInterface
    {
        return $this->resource->getConnection();
    }

    /**
     * The name of a table in this shop, with its prefix.
     *
     * @param string $name
     */
    public function table(string $name): string
    {
        return $this->resource->getTableName($name);
    }

    /**
     * Read a value.
     *
     * @param int $website
     * @param string $name
     */
    public function get(int $website, string $name): mixed
    {
        $value = $this->db()->fetchOne(
            $this->db()->select()->from($this->table('conciar_state'), 'value')->where('website_id = ?', $website)->where('name = ?', $name)
        );

        return $value === false || $value === null ? null : $this->json->unserialize($value);
    }

    /**
     * Keep a value.
     *
     * @param int $website
     * @param string $name
     * @param mixed $value
     */
    public function set(int $website, string $name, mixed $value): void
    {
        $this->db()->insertOnDuplicate(
            $this->table('conciar_state'),
            ['website_id' => $website, 'name' => $name, 'value' => $this->json->serialize($value)],
            ['value']
        );
    }

    /**
     * Forget values.
     *
     * @param int $website
     * @param string ...$names
     */
    public function forget(int $website, string ...$names): void
    {
        $this->db()->delete($this->table('conciar_state'), ['website_id = ?' => $website, 'name IN (?)' => $names]);
    }

    /**
     * A value of every website that has it.
     *
     * @param string $name
     * @return array<int, mixed>
     */
    public function everywhere(string $name): array
    {
        $rows = $this->db()->fetchPairs(
            $this->db()->select()->from($this->table('conciar_state'), ['website_id', 'value'])->where('name = ?', $name)->order('website_id')
        );

        return array_map(fn (string $value) => $this->json->unserialize($value), $rows);
    }

    /**
     * Run something no other process may do at the same time.
     *
     * @param string $name
     * @param int $wait seconds
     * @param callable $work
     * @return bool false when another process is doing it
     */
    public function exclusively(string $name, int $wait, callable $work): bool
    {
        if (!$this->locks->lock('conciar_' . $name, $wait)) {
            return false;
        }
        try {
            $work();
        } finally {
            $this->locks->unlock('conciar_' . $name);
        }

        return true;
    }
}
