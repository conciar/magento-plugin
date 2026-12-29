<?php
declare(strict_types=1);

namespace Conciar\Connect\Model\Catalogue;

use Conciar\Connect\Model\Account;
use Magento\Catalog\Api\CategoryRepositoryInterface;
use Magento\Catalog\Model\CategoryFactory;
use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory;
use Magento\Framework\Exception\LocalizedException;

/**
 * Conciar's category tree and that of the website, by name.
 */
class Categories
{
    /** @var array<string, int> */
    private array $ids = [];

    /** @var array<int, array{path: string, name: string}>|null */
    private ?array $tree = null;

    /**
     * @param Account $account
     * @param CategoryRepositoryInterface $repository
     * @param CategoryFactory $factory
     * @param CollectionFactory $collections
     */
    public function __construct(
        private readonly Account $account,
        private readonly CategoryRepositoryInterface $repository,
        private readonly CategoryFactory $factory,
        private readonly CollectionFactory $collections
    ) {
    }

    /**
     * Forget what was looked up.
     */
    public function reset(): void
    {
        $this->ids = [];
        $this->tree = null;
    }

    /**
     * Categories for names from the top down. Those that don't exist yet are made.
     *
     * @param int $website
     * @param array<int, string[]> $paths
     * @return int[]
     */
    public function idsFor(int $website, array $paths): array
    {
        $result = [];
        foreach ($paths as $path) {
            $parent = (int) $this->account->store($website)->getRootCategoryId();
            foreach ($path as $name) {
                $parent = $this->child($parent, mb_substr(trim($name), 0, 255));
            }
            $result[] = $parent;
        }

        return array_values(array_unique($result));
    }

    /**
     * A category right below another.
     *
     * @param int $parentId
     * @param string $name
     */
    private function child(int $parentId, string $name): int
    {
        $key = $parentId . '|' . mb_strtolower($name);
        if (isset($this->ids[$key])) {
            return $this->ids[$key];
        }
        $found = $this->collections->create()->setStoreId(0)->addAttributeToFilter('parent_id', $parentId)
            ->addAttributeToFilter('name', $name)->setPageSize(1)->getFirstItem()->getId();
        if ($found) {
            return $this->ids[$key] = (int) $found;
        }
        $urlKey = '';
        do {
            $category = $this->factory->create();
            // Magento makes no address of its own when a category is saved this way, nor for names like "茶".
            $urlKey = $urlKey ?: $category->formatUrlKey($name) ?: 'category-' . $this->mark($key);
            $category->setStoreId(0)->setParentId($parentId)->setName($name)->setIsActive(true)->setIncludeInMenu(true)->setData('url_key', $urlKey);
            try {
                return $this->ids[$key] = (int) $this->repository->save($category)->getId();
            } catch (LocalizedException $e) {
                // The address can be taken by a product or a page.
                if (str_ends_with($urlKey, '-' . $this->mark($key))) {
                    throw $e;
                }
                $urlKey .= '-' . $this->mark($key);
            }
        } while (true);
    }

    /**
     * Something short to tell addresses apart.
     *
     * @param string $key
     */
    private function mark(string $key): string
    {
        return substr(hash('sha256', $key), 0, 6);
    }

    /**
     * Names from the top down of categories in the website's own tree, without its root.
     *
     * @param int $website
     * @param int[] $ids
     * @return array<int, string[]>
     */
    public function paths(int $website, array $ids): array
    {
        $root = (int) $this->account->store($website)->getRootCategoryId();
        if ($this->tree === null) {
            $this->tree = [];
            $collection = $this->collections->create()->setStoreId(0)->addAttributeToSelect('name');
            foreach ($collection as $category) {
                $this->tree[(int) $category->getId()] = ['path' => (string) $category->getPath(), 'name' => (string) $category->getName()];
            }
        }
        $paths = [];
        foreach ($ids as $id) {
            $above = array_map('intval', explode('/', $this->tree[(int) $id]['path'] ?? ''));
            $start = array_search($root, $above, true);
            if ($start === false) {
                continue;
            }
            $names = [];
            foreach (array_slice($above, $start + 1, 10) as $part) {
                $names[] = mb_substr($this->tree[$part]['name'] ?? '', 0, 191);
            }
            if ($names = array_values(array_filter($names))) {
                $paths[] = $names;
            }
        }
        sort($paths);

        return array_slice($paths, 0, 50);
    }
}
