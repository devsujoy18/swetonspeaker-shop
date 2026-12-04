<?php

namespace App\Models;

use Cviebrock\EloquentSluggable\Sluggable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Category extends Model
{
    use HasFactory, Sluggable;

    public function scopeOrderedByOrderNo(Builder $query): Builder
    {
        return $query->orderBy('order_no', 'asc')->orderBy('id', 'asc');
    }

    /**
     * Return the sluggable configuration array for this model.
     */
    public function sluggable(): array
    {
        return [
            'slug' => [
                'source' => 'name', // The field you want to use for generating the slug
            ],
        ];
    }

    public function keyfeatures()
    {
        return $this->belongsToMany(Keyfeature::class, 'category_keyfeature')
            ->withPivot('id', 'category_id', 'keyfeature_id', 'keyfeature_value', 'order_no', 'status', 'created_at', 'updated_at')
            ->orderBy('category_keyfeature.order_no');
    }

    public function products()
    {
        return $this->hasMany(Product::class);
    }
}
