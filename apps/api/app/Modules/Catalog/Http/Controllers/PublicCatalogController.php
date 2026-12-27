<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Controllers;

use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Modules\Catalog\Services\CatalogPresenter;
use Illuminate\Http\JsonResponse;

final class PublicCatalogController
{
    public function __construct(private readonly CatalogPresenter $catalog) {}

    public function categories(): JsonResponse
    {
        return ApiResponse::ok(array_column($this->catalog->categories(), 'category'));
    }

    public function plans(string $slug): JsonResponse
    {
        $result = $this->catalog->categories($slug)[0] ?? null;
        if ($result === null) {
            throw ApiException::make('catalog.category_not_found', 'Unknown product category.', 404);
        }

        return ApiResponse::ok($result);
    }
}
