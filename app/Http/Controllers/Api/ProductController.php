<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Shopify\ProductInventoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProductController extends Controller
{
    /** Optional "namespace.key" metafields to return with products and variants. */
    private const METAFIELD_RULES = [
        'product_metafields' => ['sometimes', 'array', 'max:10'],
        'product_metafields.*' => ['string', 'distinct', 'regex:/^[A-Za-z0-9_-]{2,255}\.[A-Za-z0-9_-]{2,64}$/'],
        'variant_metafields' => ['sometimes', 'array', 'max:10'],
        'variant_metafields.*' => ['string', 'distinct', 'regex:/^[A-Za-z0-9_-]{2,255}\.[A-Za-z0-9_-]{2,64}$/'],
    ];

    /**
     * GET /api/products?limit=20&cursor=...&product_metafields[]=custom.x&variant_metafields[]=custom.y
     *
     * Walk the catalogue chunk by chunk: pass `page_info.end_cursor` back as
     * `cursor` until `page_info.has_next_page` is false. Requested metafields
     * come back as a `metafields` list on each product / variant.
     */
    public function index(Request $request): JsonResponse
    {
        \Log::info('requesting products', [
            'request' => $request->all(),
            'user' => $request->user(),
        ]);
        $validated = $request->validate([
            'limit' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'cursor' => ['sometimes', 'nullable', 'string'],
            ...self::METAFIELD_RULES,
        ]);

        $page = $this->service($request)->paginate(
            (int) ($validated['limit'] ?? 20),
            $validated['cursor'] ?? null,
        );

        return response()->json([
            'data' => $page['products'],
            'page_info' => $page['page_info'],
        ]);
    }

    /**
     * GET /api/products/lookup?sku=... | ?barcode=... | ?product_id=...
     *
     * Accepts the same product_metafields[] / variant_metafields[] as index.
     */
    public function lookup(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'sku' => ['required_without_all:barcode,product_id', 'prohibits:barcode,product_id', 'string'],
            'barcode' => ['required_without_all:sku,product_id', 'prohibits:sku,product_id', 'string'],
            'product_id' => ['required_without_all:sku,barcode', 'prohibits:sku,barcode', 'string', 'regex:/^(\d+|gid:\/\/shopify\/Product\/\d+)$/'],
            ...self::METAFIELD_RULES,
        ]);

        $service = $this->service($request);

        $product = match (true) {
            isset($validated['sku']) => $service->findBySku($validated['sku']),
            isset($validated['barcode']) => $service->findByBarcode($validated['barcode']),
            default => $service->findByProductId($validated['product_id']),
        };

        if (! $product) {
            return response()->json(['message' => 'Product not found.'], 404);
        }

        return response()->json(['data' => $product]);
    }

    /**
     * GET /api/products/inventory?limit=20&cursor=...
     *
     * Same pagination as index, but each product carries only id, title and its
     * variants' id, title, sku, barcode and per-location inventory.
     */
    public function inventory(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'limit' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'cursor' => ['sometimes', 'nullable', 'string'],
        ]);

        $page = $this->service($request)->paginateInventory(
            (int) ($validated['limit'] ?? 20),
            $validated['cursor'] ?? null,
        );

        return response()->json([
            'data' => $page['products'],
            'page_info' => $page['page_info'],
        ]);
    }

    /**
     * GET /api/products/inventory/lookup?sku=... | ?barcode=... | ?product_id=...
     *
     * Returns only the per-location inventory of each variant of the matched product.
     */
    public function inventoryLookup(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'sku' => ['required_without_all:barcode,product_id', 'prohibits:barcode,product_id', 'string'],
            'barcode' => ['required_without_all:sku,product_id', 'prohibits:sku,product_id', 'string'],
            'product_id' => ['required_without_all:sku,barcode', 'prohibits:sku,barcode', 'string', 'regex:/^(\d+|gid:\/\/shopify\/Product\/\d+)$/'],
        ]);

        $field = array_key_first($validated);
        $product = $this->service($request)->findInventory($field, $validated[$field]);

        if (! $product) {
            return response()->json(['message' => 'Product not found.'], 404);
        }

        return response()->json(['data' => $product]);
    }

    private function service(Request $request): ProductInventoryService
    {
        return new ProductInventoryService(
            $request->user(),
            array_values($request->input('product_metafields', [])),
            array_values($request->input('variant_metafields', [])),
        );
    }
}
