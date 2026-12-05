<?php

namespace App\Support;

final class Commentables
{
    public static function resolve(string $type): ?string
    {
        $key = strtolower(str_replace('-', '_', trim($type)));
        $class = (config('commentables.map', []))[$key] ?? null;

        return is_string($class) && class_exists($class) ? $class : null;
    }
}