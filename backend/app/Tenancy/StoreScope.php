<?php

namespace App\Tenancy;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

// Mimari revizyon 1: BelongsToStore modellerinin tek merkezdeki filtresi (StoreContext'e bakar).
final class StoreScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $context = app(StoreContext::class);
        $column = $model->qualifyColumn('store_id');

        if ($context->isStore()) {
            $builder->where($column, $context->id());
        } elseif ($context->isSite()) {
            $builder->whereNull($column);
        }
    }
}
