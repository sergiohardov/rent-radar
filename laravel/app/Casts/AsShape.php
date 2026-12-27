<?php

namespace App\Casts;

use App\Services\Places\Shape;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * Keeps a Shape in a JSON column.
 *
 * @implements CastsAttributes<Shape, Shape>
 */
final class AsShape implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?Shape
    {
        return $value === null ? null : new Shape(json_decode($value, true, flags: JSON_THROW_ON_ERROR));
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value === null ? null : json_encode($value->lines, JSON_THROW_ON_ERROR);
    }
}
