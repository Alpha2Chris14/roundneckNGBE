<?php

namespace App\Services\Catalog;

use Illuminate\Database\Eloquent\Builder;

/** Swap the implementation (Meilisearch/Typesense) later without touching controllers. */
interface SearchEngine
{
    public function apply(Builder $query, string $term): Builder;

    /** @return array<int,string> */
    public function suggest(string $term, int $limit = 6): array;
}
