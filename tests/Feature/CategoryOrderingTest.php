<?php

use App\Models\Category;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;

uses(DatabaseTransactions::class);

test('categories are ordered by order number with id as a deterministic tie breaker', function (): void {
    $categories = collect([
        ['name' => 'Later', 'order_no' => 10],
        ['name' => 'First duplicate', 'order_no' => 2],
        ['name' => 'Earlier', 'order_no' => 1],
        ['name' => 'Second duplicate', 'order_no' => 2],
    ])->map(function (array $attributes): Category {
        return Category::unguarded(fn (): Category => Category::create([
            ...$attributes,
            'slug' => Str::uuid()->toString(),
            'type_id' => 1,
            'status' => 0,
            'shop_status' => 0,
            'show_on_home' => 0,
            'shop_order_no' => 0,
            'shop_show_on_home' => 0,
        ]));
    });

    expect(Category::query()->whereKey($categories->pluck('id'))->orderedByOrderNo()->pluck('id')->all())
        ->toBe([
            $categories[2]->id,
            $categories[1]->id,
            $categories[3]->id,
            $categories[0]->id,
        ]);
});
