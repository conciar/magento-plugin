<?php
declare(strict_types=1);

namespace Conciar\Connect\Model\Catalogue;

use GuzzleHttp\ClientFactory;
use Magento\Catalog\Api\Data\ProductAttributeMediaGalleryEntryInterface;
use Magento\Catalog\Api\Data\ProductAttributeMediaGalleryEntryInterfaceFactory;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Media\Config;
use Magento\Framework\Api\Data\ImageContentInterfaceFactory;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Filesystem;
use Psr\Log\LoggerInterface;

/**
 * Product pictures, both ways.
 */
class Images
{
    private const TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'];
    private const MAX_BYTES = 10 * 1024 * 1024;
    private const ROLES = ['image', 'small_image', 'thumbnail'];

    /**
     * @param ClientFactory $clients
     * @param Config $config
     * @param Filesystem $files
     * @param ProductAttributeMediaGalleryEntryInterfaceFactory $entries
     * @param ImageContentInterfaceFactory $contents
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly ClientFactory $clients,
        private readonly Config $config,
        private readonly Filesystem $files,
        private readonly ProductAttributeMediaGalleryEntryInterfaceFactory $entries,
        private readonly ImageContentInterfaceFactory $contents,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * What a picture of Conciar is known by. It gets another address when it is replaced.
     *
     * @param array $image
     */
    public static function key(array $image): string
    {
        return $image['id'] . '-' . substr(hash('sha256', basename((string) parse_url($image['url'], PHP_URL_PATH))), 0, 12);
    }

    /**
     * The pictures put on a product earlier. Those from before the shop was connected to another
     * business are not in the link any more, but have their key in their name.
     *
     * @param Product $product
     * @param array<string, int> $linked
     * @return array<string, int> gallery id by key
     */
    public function earlier(Product $product, array $linked): array
    {
        foreach ($product->getMediaGalleryEntries() ?? [] as $entry) {
            if (preg_match('#/conciar-(\d+-[0-9a-f]{12})(_\d+)?\.\w+$#', (string) $entry->getFile(), $match)) {
                $linked[$match[1]] ??= (int) $entry->getId();
            }
        }

        return $linked;
    }

    /**
     * Put Conciar's pictures on a product, and take off those it no longer has. What the merchant added stays.
     *
     * @param Product $product
     * @param array $images
     * @param array<string, int> $before the pictures put here earlier: gallery id by key
     * @return string[]|null keys of the new ones, in order; null when a picture failed
     */
    public function put(Product $product, array $images, array $before): ?array
    {
        $keys = array_map(self::key(...), $images);
        $old = array_flip($before);
        $has = [];
        $kept = [];
        foreach ($product->getMediaGalleryEntries() ?? [] as $entry) {
            $key = $old[(int) $entry->getId()] ?? null;
            if ($key !== null && !in_array($key, $keys, true)) {
                continue;
            }
            if ($key !== null) {
                $has[$key] = true;
                $entry->setPosition(1 + (int) array_search($key, $keys, true));
            }
            $kept[] = $entry;
        }

        $new = [];
        $complete = true;
        foreach ($images as $i => $image) {
            if (isset($has[$keys[$i]])) {
                continue;
            }
            try {
                [$bytes, $type] = $this->download($image['url']);
                $content = $this->contents->create()->setBase64EncodedData(base64_encode($bytes))->setType($type)
                    ->setName('conciar-' . $keys[$i] . '.' . self::TYPES[$type]);
                $kept[] = $this->entries->create()->setMediaType('image')->setDisabled(false)->setLabel(null)->setPosition($i + 1)->setTypes([])->setContent($content);
                $new[] = $keys[$i];
            } catch (\Throwable $e) {
                $this->logger->warning("Conciar image {$image['id']} could not be saved: " . $e->getMessage());
                $complete = false;
            }
        }
        if (!$new && count($kept) === count($product->getMediaGalleryEntries() ?? []) && !$this->needsCover($kept)) {
            return $complete ? [] : null;
        }
        $this->cover($kept);
        $product->setMediaGalleryEntries($kept);
        $product->setData('conciar_new_images', $new);

        return $complete ? $new : null;
    }

    /**
     * Whether no picture is the one in the lists.
     *
     * @param ProductAttributeMediaGalleryEntryInterface[] $entries
     */
    private function needsCover(array $entries): bool
    {
        foreach ($entries as $entry) {
            if (array_intersect(self::ROLES, $entry->getTypes() ?? [])) {
                return false;
            }
        }

        return (bool) $entries;
    }

    /**
     * Give the first picture the roles nobody has.
     *
     * @param ProductAttributeMediaGalleryEntryInterface[] $entries
     */
    private function cover(array $entries): void
    {
        $missing = array_diff(self::ROLES, ...array_map(static fn ($e) => $e->getTypes() ?? [], array_values($entries)));
        usort($entries, static fn ($a, $b) => $a->getPosition() <=> $b->getPosition());
        if ($missing && $entries) {
            $entries[0]->setTypes(array_values(array_unique([...($entries[0]->getTypes() ?? []), ...$missing])));
        }
    }

    /**
     * After saving: which gallery id each picture got.
     *
     * @param Product $saved
     * @param array $images
     * @param array<string, int> $before
     * @param int[] $known gallery ids from before saving
     * @param string[] $new
     * @return array<string, int>
     */
    public function placed(Product $saved, array $images, array $before, array $known, array $new): array
    {
        $ids = array_map(static fn ($e) => (int) $e->getId(), $saved->getMediaGalleryEntries() ?? []);
        $added = array_values(array_diff($ids, $known));
        sort($added);
        foreach ($new as $i => $key) {
            if (isset($added[$i])) {
                $before[$key] = $added[$i];
            }
        }

        return array_intersect_key(array_intersect($before, $ids), array_flip(array_map(self::key(...), $images)));
    }

    /**
     * Read a picture from Conciar.
     *
     * @param string $url
     * @return array{0: string, 1: string} contents and type
     */
    private function download(string $url): array
    {
        $response = $this->clients->create()->request('GET', $url, ['timeout' => 30, 'connect_timeout' => 5, 'stream' => true]);
        $bytes = '';
        while (!$response->getBody()->eof()) {
            $bytes .= $response->getBody()->read(65536);
            if (strlen($bytes) > 2 * self::MAX_BYTES) {
                throw new \RuntimeException('The file is too large.');
            }
        }
        $type = (string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if (!isset(self::TYPES[$type])) {
            throw new \RuntimeException("$type is not a picture.");
        }

        return $type === 'image/webp' ? $this->convert($bytes) : [$bytes, $type];
    }

    /**
     * Magento doesn't take WebP, which is what Conciar serves. A picture you can see through becomes a
     * PNG, any other a JPEG.
     *
     * @param string $webp
     * @return array{0: string, 1: string} contents and type
     */
    private function convert(string $webp): array
    {
        $image = function_exists('imagewebp') ? imagecreatefromstring($webp) : false;
        if (!$image) {
            throw new \RuntimeException('This server can\'t read WebP pictures. PHP\'s GD extension needs WebP support.');
        }
        // The header says whether there is an alpha channel: VP8X with its flag, or VP8L with its bit.
        $kind = substr($webp, 12, 4);
        $clear = ($kind === 'VP8X' && ord($webp[20]) & 0x10) || ($kind === 'VP8L' && ord($webp[24]) & 0x10);
        ob_start();
        if ($clear) {
            imagesavealpha($image, true);
            imagepng($image);
        } else {
            imagejpeg($image, null, 90);
        }

        return [(string) ob_get_clean(), $clear ? 'image/png' : 'image/jpeg'];
    }

    /**
     * The pictures of a product here that Conciar can take, the one in the lists first.
     *
     * @param Product $product
     * @return array<int, string> file by gallery id
     */
    public function of(Product $product): array
    {
        $images = [];
        foreach ($product->getMediaGallery('images') ?: [] as $image) {
            $type = strtolower(pathinfo((string) $image['file'], PATHINFO_EXTENSION));
            if (($image['media_type'] ?? 'image') === 'image' && empty($image['disabled']) && in_array($type, ['jpeg', ...self::TYPES], true)) {
                $images[] = $image + ['cover' => $image['file'] === $product->getData('image')];
            }
        }
        usort($images, static fn (array $a, array $b) => [$b['cover'], (int) $a['position'], $a['value_id']] <=> [$a['cover'], (int) $b['position'], $b['value_id']]);

        return array_slice(array_column($images, 'file', 'value_id'), 0, 50, true);
    }

    /**
     * Read a picture of this shop.
     *
     * @param string $file
     */
    public function read(string $file): string
    {
        $contents = $this->files->getDirectoryRead(DirectoryList::MEDIA)->readFile($this->config->getMediaPath($file));
        if (strlen($contents) > self::MAX_BYTES) {
            throw new \RuntimeException('The file is too large.');
        }

        return $contents;
    }
}
