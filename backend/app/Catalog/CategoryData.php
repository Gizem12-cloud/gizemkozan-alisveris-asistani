<?php

namespace App\Catalog;

final class CategoryData
{
    public function __construct(
        public readonly string $externalId,
        public readonly string $name,
        public readonly string $slug,
        public readonly ?string $parentExternalId, // null = kök
        public readonly bool $isActive,
    ) {
    }
}
