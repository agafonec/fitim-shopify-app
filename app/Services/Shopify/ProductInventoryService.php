<?php

namespace App\Services\Shopify;

use Osiset\ShopifyApp\Contracts\ShopModel;

/**
 * Reads products (with their options), their variants (with selected option values) and per-location inventory quantities
 * through the Shopify Admin GraphQL API.
 *
 * Products and variants are fetched in separate queries: nesting
 * products → variants → inventory levels in one query quickly exceeds
 * Shopify's 1000-point single query cost limit.
 */
class ProductInventoryService
{
    /** Inventory quantity states returned for every location. */
    public const QUANTITY_NAMES = [
        'available',
        'on_hand',
        'committed',
        'incoming',
        'reserved',
        'damaged',
        'quality_control',
        'safety_stock',
    ];

    /** Variants per productVariants query; keeps query cost under ~900 points. */
    private const VARIANTS_PER_QUERY = 25;

    /** Fewer variants per query when each also fetches requested metafields. */
    private const VARIANTS_PER_QUERY_WITH_METAFIELDS = 20;

    /** Inventory levels (locations) fetched inline per variant; extra ones are paged separately. */
    private const LEVELS_PER_VARIANT = 10;

    /** Query cost budget for the products page; sizes how many images are fetched inline per product. */
    private const PRODUCTS_QUERY_BUDGET = 900;

    /** Images fetched inline per product at most; extra ones are paged separately. */
    private const MAX_IMAGES_PER_PRODUCT = 20;

    private const MAX_THROTTLE_RETRIES = 3;

    private const PRODUCT_FIELDS = <<<'GQL'
        fragment ProductFields on Product {
          id
          title
          handle
          status
          description
          descriptionHtml
          priceRangeV2 {
            minVariantPrice { amount currencyCode }
            maxVariantPrice { amount currencyCode }
          }
          options {
            id
            name
            position
            optionValues { id name hasVariants }
          }
          media(first: $mediaFirst) {
            pageInfo { hasNextPage endCursor }
            nodes { ...MediaFields }
          }
          metafields(first: $productMetafieldsFirst, keys: $productMetafieldKeys) @include(if: $withProductMetafields) {
            nodes { namespace key value }
          }
        }
        GQL.self::MEDIA_FIELDS;

    private const MEDIA_FIELDS = <<<'GQL'

        fragment MediaFields on Media {
          ... on MediaImage {
            id
            image { url altText width height }
          }
        }
        GQL;

    private const VARIANT_FIELDS = <<<'GQL'
        fragment VariantFields on ProductVariant {
          id
          title
          sku
          barcode
          position
          price
          compareAtPrice
          inventoryQuantity
          selectedOptions { name value }
          mainColor: metafield(namespace: "custom", key: "main_color") { value }
          secondaryColor: metafield(namespace: "custom", key: "secondary_color") { value }
          metafields(first: $variantMetafieldsFirst, keys: $variantMetafieldKeys) @include(if: $withVariantMetafields) {
            nodes { namespace key value }
          }
          product { id }
          inventoryItem {
            id
            tracked
            inventoryLevels(first: $levelsFirst) {
              pageInfo { hasNextPage endCursor }
              nodes { ...LevelFields }
            }
          }
        }
        GQL.self::LEVEL_FIELDS;

    /** Lean variant shape for the inventory endpoints: identifiers plus stock levels only. */
    private const INVENTORY_VARIANT_FIELDS = <<<'GQL'
        fragment VariantFields on ProductVariant {
          id
          title
          sku
          barcode
          position
          product { id }
          inventoryItem {
            id
            inventoryLevels(first: $levelsFirst) {
              pageInfo { hasNextPage endCursor }
              nodes { ...LevelFields }
            }
          }
        }
        GQL.self::LEVEL_FIELDS;

    private const LEVEL_FIELDS = <<<'GQL'

        fragment LevelFields on InventoryLevel {
          location { id name }
          quantities(names: $quantityNames) { name quantity }
        }
        GQL;

    /** Variables declared by every query that uses the ProductFields fragment. */
    private const PRODUCT_METAFIELD_VARIABLES = '$productMetafieldKeys: [String!], $productMetafieldsFirst: Int!, $withProductMetafields: Boolean!';

    /**
     * @param  string[]  $productMetafields  "namespace.key" metafields returned with each product
     * @param  string[]  $variantMetafields  "namespace.key" metafields returned with each variant
     */
    public function __construct(
        private readonly ShopModel $shop,
        private readonly array $productMetafields = [],
        private readonly array $variantMetafields = [],
    ) {}

    /**
     * One page of products with variants and inventory.
     *
     * @return array{products: array<int, array>, page_info: array{has_next_page: bool, end_cursor: ?string}}
     */
    public function paginate(int $perPage = 20, ?string $cursor = null): array
    {
        $data = $this->query(sprintf(<<<'GQL'
            query ($first: Int!, $after: String, $mediaFirst: Int!, %s) {
              products(first: $first, after: $after, sortKey: ID) {
                pageInfo { hasNextPage endCursor }
                nodes { ...ProductFields }
              }
            }
            GQL, self::PRODUCT_METAFIELD_VARIABLES).self::PRODUCT_FIELDS, [
            'first' => $perPage,
            'after' => $cursor,
            // Roughly 8 points per product (plus its metafields) and 2 per image, times the page size.
            'mediaFirst' => max(1, min(
                self::MAX_IMAGES_PER_PRODUCT,
                intdiv(intdiv(self::PRODUCTS_QUERY_BUDGET, $perPage) - 8 - $this->productMetafieldsCost(), 2),
            )),
            ...$this->productMetafieldVariables(),
        ]);

        $products = $data['products']['nodes'];

        return [
            'products' => $this->attachVariants($products),
            'page_info' => [
                'has_next_page' => $data['products']['pageInfo']['hasNextPage'],
                'end_cursor' => $data['products']['pageInfo']['endCursor'],
            ],
        ];
    }

    /**
     * Iterate over every product in the store, one page at a time.
     *
     * @return \Generator<int, array>
     */
    public function all(int $perPage = 20): \Generator
    {
        $cursor = null;

        do {
            $page = $this->paginate($perPage, $cursor);

            yield from $page['products'];

            $cursor = $page['page_info']['end_cursor'];
        } while ($page['page_info']['has_next_page']);
    }

    /**
     * One page of products reduced to id, title and each variant's id, title, sku, barcode and inventory.
     *
     * @return array{products: array<int, array>, page_info: array{has_next_page: bool, end_cursor: ?string}}
     */
    public function paginateInventory(int $perPage = 20, ?string $cursor = null): array
    {
        $data = $this->query(<<<'GQL'
            query ($first: Int!, $after: String) {
              products(first: $first, after: $after, sortKey: ID) {
                pageInfo { hasNextPage endCursor }
                nodes { id title }
              }
            }
            GQL, ['first' => $perPage, 'after' => $cursor]);

        $products = $data['products']['nodes'];
        $variantsByProduct = $products === [] ? [] : $this->variantsForProducts(array_column($products, 'id'), inventoryOnly: true);

        return [
            'products' => array_map(fn (array $product) => [
                'id' => $this->toLegacyId($product['id']),
                'gid' => $product['id'],
                'title' => $product['title'],
                'variants' => array_map(fn (array $variant) => [
                    'id' => $variant['id'],
                    'gid' => $variant['gid'],
                    'title' => $variant['title'],
                    'sku' => $variant['sku'],
                    'barcode' => $variant['barcode'],
                    'inventory' => $variant['inventory'],
                ], $variantsByProduct[$product['id']] ?? []),
            ], $products),
            'page_info' => [
                'has_next_page' => $data['products']['pageInfo']['hasNextPage'],
                'end_cursor' => $data['products']['pageInfo']['endCursor'],
            ],
        ];
    }

    /**
     * Per-variant inventory of a single product, looked up by product id, sku or barcode.
     *
     * @param  'product_id'|'sku'|'barcode'  $field
     */
    public function findInventory(string $field, string $value): ?array
    {
        $productGid = $field === 'product_id'
            ? $this->toGid('Product', $value)
            : $this->productGidByVariantField($field, $value);

        // Every product has at least one variant, so no variants means no product.
        $variants = $productGid ? ($this->variantsForProducts([$productGid], inventoryOnly: true)[$productGid] ?? []) : [];

        if ($variants === []) {
            return null;
        }

        return [
            'id' => $this->toLegacyId($productGid),
            'gid' => $productGid,
            'variants' => array_map(fn (array $variant) => [
                'id' => $variant['id'],
                'gid' => $variant['gid'],
                'inventory' => $variant['inventory'],
            ], $variants),
        ];
    }

    public function findByProductId(string|int $productId): ?array
    {
        $data = $this->query(sprintf(<<<'GQL'
            query ($id: ID!, $mediaFirst: Int!, %s) {
              product(id: $id) { ...ProductFields }
            }
            GQL, self::PRODUCT_METAFIELD_VARIABLES).self::PRODUCT_FIELDS, [
            'id' => $this->toGid('Product', $productId),
            'mediaFirst' => 100,
            ...$this->productMetafieldVariables(),
        ]);

        if (! $data['product']) {
            return null;
        }

        return $this->attachVariants([$data['product']])[0];
    }

    public function findBySku(string $sku): ?array
    {
        return $this->findByVariantField('sku', $sku);
    }

    public function findByBarcode(string $barcode): ?array
    {
        return $this->findByVariantField('barcode', $barcode);
    }

    /**
     * Search is token-based, so candidates are re-checked for an exact match.
     */
    private function findByVariantField(string $field, string $value): ?array
    {
        $productGid = $this->productGidByVariantField($field, $value);

        return $productGid ? $this->findByProductId($productGid) : null;
    }

    private function productGidByVariantField(string $field, string $value): ?string
    {
        $data = $this->query(<<<'GQL'
            query ($query: String!) {
              productVariants(first: 10, query: $query) {
                nodes { sku barcode product { id } }
              }
            }
            GQL, ['query' => sprintf('%s:"%s"', $field, addcslashes($value, '"\\'))]);

        foreach ($data['productVariants']['nodes'] as $variant) {
            if ($variant[$field] === $value) {
                return $variant['product']['id'];
            }
        }

        return null;
    }

    /**
     * @param  array<int, array>  $products  Raw ProductFields nodes.
     */
    private function attachVariants(array $products): array
    {
        if ($products === []) {
            return [];
        }

        $variantsByProduct = $this->variantsForProducts(array_column($products, 'id'));

        return array_map(fn (array $product) => [
            'id' => $this->toLegacyId($product['id']),
            'gid' => $product['id'],
            'title' => $product['title'],
            'handle' => $product['handle'],
            'status' => $product['status'],
            'description' => $product['description'],
            'description_html' => $product['descriptionHtml'],
            'price_range' => [
                'min' => $product['priceRangeV2']['minVariantPrice']['amount'],
                'max' => $product['priceRangeV2']['maxVariantPrice']['amount'],
                'currency' => $product['priceRangeV2']['minVariantPrice']['currencyCode'],
            ],
            'options' => array_map($this->formatOption(...), $product['options']),
            'images' => $this->formatImages($product),
            ...($this->productMetafields ? ['metafields' => $this->formatMetafields($product['metafields'])] : []),
            'variants' => $variantsByProduct[$product['id']] ?? [],
        ], $products);
    }

    private function formatOption(array $option): array
    {
        return [
            'id' => $this->toLegacyId($option['id']),
            'name' => $option['name'],
            'position' => $option['position'],
            'values' => array_map(fn (array $value) => [
                'id' => $this->toLegacyId($value['id']),
                'name' => $value['name'],
                'has_variants' => $value['hasVariants'],
            ], $option['optionValues']),
        ];
    }

    private function formatImages(array $product): array
    {
        $media = $product['media']['nodes'];

        if ($product['media']['pageInfo']['hasNextPage']) {
            $media = array_merge($media, $this->remainingMedia(
                $product['id'],
                $product['media']['pageInfo']['endCursor'],
            ));
        }

        // Non-image media (videos, 3D models) come back as empty objects.
        $images = array_filter($media, fn (array $node) => isset($node['image']));

        return array_values(array_map(fn (array $node) => [
            'id' => $this->toLegacyId($node['id']),
            'url' => $node['image']['url'],
            'alt' => $node['image']['altText'],
            'width' => $node['image']['width'],
            'height' => $node['image']['height'],
        ], $images));
    }

    /**
     * Media beyond the first page, for products with many images.
     */
    private function remainingMedia(string $productGid, string $cursor): array
    {
        $media = [];

        do {
            $data = $this->query(<<<'GQL'
                query ($id: ID!, $after: String) {
                  product(id: $id) {
                    media(first: 100, after: $after) {
                      pageInfo { hasNextPage endCursor }
                      nodes { ...MediaFields }
                    }
                  }
                }
                GQL.self::MEDIA_FIELDS, ['id' => $productGid, 'after' => $cursor]);

            $connection = $data['product']['media'];
            $media = array_merge($media, $connection['nodes']);
            $cursor = $connection['pageInfo']['endCursor'];
        } while ($connection['pageInfo']['hasNextPage']);

        return $media;
    }

    /**
     * @param  string[]  $productGids
     * @return array<string, array<int, array>> Formatted variants keyed by product GID, in position order.
     */
    private function variantsForProducts(array $productGids, bool $inventoryOnly = false): array
    {
        $search = implode(' OR ', array_map(
            fn (string $gid) => 'product_id:'.$this->toLegacyId($gid),
            $productGids,
        ));

        $grouped = [];
        $cursor = null;

        // The lean inventory fragment doesn't use the metafield variables, and
        // GraphQL rejects declared variables that go unused.
        $withMetafields = ! $inventoryOnly && $this->variantMetafields !== [];
        $fields = $inventoryOnly ? self::INVENTORY_VARIANT_FIELDS : self::VARIANT_FIELDS;
        $metafieldDeclarations = $inventoryOnly ? '' : ', $variantMetafieldKeys: [String!], $variantMetafieldsFirst: Int!, $withVariantMetafields: Boolean!';
        $metafieldVariables = $inventoryOnly ? [] : [
            'variantMetafieldKeys' => $this->variantMetafields ?: null,
            'variantMetafieldsFirst' => max(1, count($this->variantMetafields)),
            'withVariantMetafields' => $withMetafields,
        ];

        do {
            $data = $this->query(sprintf(<<<'GQL'
                query ($first: Int!, $after: String, $query: String!, $levelsFirst: Int!, $quantityNames: [String!]!%s) {
                  productVariants(first: $first, after: $after, query: $query) {
                    pageInfo { hasNextPage endCursor }
                    nodes { ...VariantFields }
                  }
                }
                GQL, $metafieldDeclarations).$fields, [
                'first' => $withMetafields ? self::VARIANTS_PER_QUERY_WITH_METAFIELDS : self::VARIANTS_PER_QUERY,
                'after' => $cursor,
                'query' => $search,
                'levelsFirst' => self::LEVELS_PER_VARIANT,
                'quantityNames' => self::QUANTITY_NAMES,
                ...$metafieldVariables,
            ]);

            foreach ($data['productVariants']['nodes'] as $variant) {
                $grouped[$variant['product']['id']][] = $inventoryOnly
                    ? $this->formatInventoryVariant($variant)
                    : $this->formatVariant($variant);
            }

            $pageInfo = $data['productVariants']['pageInfo'];
            $cursor = $pageInfo['endCursor'];
        } while ($pageInfo['hasNextPage']);

        foreach ($grouped as &$variants) {
            usort($variants, fn (array $a, array $b) => $a['position'] <=> $b['position']);
        }

        return $grouped;
    }

    private function formatVariant(array $variant): array
    {
        $item = $variant['inventoryItem'];

        return [
            'id' => $this->toLegacyId($variant['id']),
            'gid' => $variant['id'],
            'title' => $variant['title'],
            'sku' => $variant['sku'],
            'barcode' => $variant['barcode'],
            'position' => $variant['position'],
            'price' => $variant['price'],
            'compare_at_price' => $variant['compareAtPrice'],
            'options' => $variant['selectedOptions'],
            'main_color' => $variant['mainColor']['value'] ?? null,
            'secondary_color' => $variant['secondaryColor']['value'] ?? null,
            ...($this->variantMetafields ? ['metafields' => $this->formatMetafields($variant['metafields'])] : []),
            'inventory_item_id' => $this->toLegacyId($item['id']),
            'inventory_tracked' => $item['tracked'],
            'total_available' => $variant['inventoryQuantity'],
            'inventory' => $this->formatLevels($item),
        ];
    }

    /**
     * @return array{productMetafieldKeys: ?string[], productMetafieldsFirst: int, withProductMetafields: bool}
     */
    private function productMetafieldVariables(): array
    {
        return [
            'productMetafieldKeys' => $this->productMetafields ?: null,
            'productMetafieldsFirst' => max(1, count($this->productMetafields)),
            'withProductMetafields' => $this->productMetafields !== [],
        ];
    }

    /** Approximate query cost of one product's requested metafields. */
    private function productMetafieldsCost(): int
    {
        return $this->productMetafields ? 2 + count($this->productMetafields) : 0;
    }

    /**
     * @param  array{nodes: array<int, array{namespace: string, key: string, value: ?string}>}  $metafields
     * @return array<int, array{namespace: string, key: string, value: ?string}>
     */
    private function formatMetafields(array $metafields): array
    {
        // Queried with `keys:`, Shopify returns the key as "namespace.key";
        // return just the key, as everywhere else in Shopify's API.
        return array_map(fn (array $field) => [
            'namespace' => $field['namespace'],
            'key' => str_starts_with($field['key'], $field['namespace'].'.')
                ? substr($field['key'], strlen($field['namespace']) + 1)
                : $field['key'],
            'value' => $field['value'],
        ], $metafields['nodes']);
    }

    private function formatInventoryVariant(array $variant): array
    {
        return [
            'id' => $this->toLegacyId($variant['id']),
            'gid' => $variant['id'],
            'title' => $variant['title'],
            'sku' => $variant['sku'],
            'barcode' => $variant['barcode'],
            'position' => $variant['position'],
            'inventory' => $this->formatLevels($variant['inventoryItem']),
        ];
    }

    private function formatLevels(array $inventoryItem): array
    {
        $levels = $inventoryItem['inventoryLevels']['nodes'];

        if ($inventoryItem['inventoryLevels']['pageInfo']['hasNextPage']) {
            $levels = array_merge($levels, $this->remainingLevels(
                $inventoryItem['id'],
                $inventoryItem['inventoryLevels']['pageInfo']['endCursor'],
            ));
        }

        return array_map($this->formatLevel(...), $levels);
    }

    private function formatLevel(array $level): array
    {
        $quantities = array_fill_keys(self::QUANTITY_NAMES, 0);

        foreach ($level['quantities'] as $quantity) {
            $quantities[$quantity['name']] = $quantity['quantity'];
        }

        return [
            'location_id' => $this->toLegacyId($level['location']['id']),
            'location_name' => $level['location']['name'],
            'quantities' => $quantities,
        ];
    }

    /**
     * Inventory levels beyond the first page, for items stocked at many locations.
     */
    private function remainingLevels(string $inventoryItemGid, string $cursor): array
    {
        $levels = [];

        do {
            $data = $this->query(<<<'GQL'
                query ($id: ID!, $after: String, $quantityNames: [String!]!) {
                  inventoryItem(id: $id) {
                    inventoryLevels(first: 50, after: $after) {
                      pageInfo { hasNextPage endCursor }
                      nodes {
                        location { id name }
                        quantities(names: $quantityNames) { name quantity }
                      }
                    }
                  }
                }
                GQL, [
                'id' => $inventoryItemGid,
                'after' => $cursor,
                'quantityNames' => self::QUANTITY_NAMES,
            ]);

            $connection = $data['inventoryItem']['inventoryLevels'];
            $levels = array_merge($levels, $connection['nodes']);
            $cursor = $connection['pageInfo']['endCursor'];
        } while ($connection['pageInfo']['hasNextPage']);

        return $levels;
    }

    /**
     * Run a GraphQL query and return its `data`, retrying when Shopify throttles.
     */
    private function query(string $query, array $variables = []): array
    {
        for ($attempt = 0; ; $attempt++) {
            $response = $this->shop->api()->graph($query, $variables);

            if (! $response['errors']) {
                return $response['body']->toArray()['data'];
            }

            // GraphQL errors (HTTP 200) arrive in `errors`; HTTP failures set `errors` to true and put them in `body`.
            $errors = $response['errors'] === true ? $response['body'] : $response['errors'];

            if ($attempt < self::MAX_THROTTLE_RETRIES && $this->isThrottled($errors)) {
                sleep(2 ** $attempt);

                continue;
            }

            throw new ShopifyGraphQLException('Shopify GraphQL request failed.', $errors);
        }
    }

    private function isThrottled(mixed $errors): bool
    {
        foreach ((array) $errors as $error) {
            if (($error['extensions']['code'] ?? null) === 'THROTTLED') {
                return true;
            }
        }

        return false;
    }

    private function toGid(string $type, string|int $id): string
    {
        return str_starts_with((string) $id, 'gid://') ? (string) $id : "gid://shopify/{$type}/{$id}";
    }

    private function toLegacyId(string $gid): int
    {
        return (int) substr($gid, strrpos($gid, '/') + 1);
    }
}
