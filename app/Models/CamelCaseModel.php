<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

abstract class CamelCaseModel extends Model
{
    use HasUuids;

    public static $snakeAttributes = false;

    protected $guarded = [];

    public function attributesToArray(): array
    {
        $raw = parent::attributesToArray();
        $camel = [];
        foreach ($raw as $key => $value) {
            $camel[Str::camel($key)] = $value;
        }

        return $camel;
    }
}
