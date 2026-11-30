<?php

namespace Database\Seeders;

use App\Models\Category;
use App\Services\Catalog\ProductService;
use Illuminate\Database\Seeder;

/** php artisan db:seed --class=DemoSeeder : a small catalogue so you can click around straight away. */
class DemoSeeder extends Seeder
{
    public function run(ProductService $products): void
    {
        $cur = config('shop.base_currency');
        $men = Category::firstOrCreate(['slug' => 'men'], ['name' => 'Men']);
        $tees = Category::firstOrCreate(['slug' => 'men-t-shirts'], ['name' => 'T-Shirts', 'parent_id' => $men->id]);

        $products->save([
            'name' => 'Classic Cotton Tee', 'status' => 'active', 'currency' => $cur, 'base_price' => 850000, 'sale_price' => 700000, 'is_featured' => true,
            'description' => '<p>Soft, breathable everyday tee.</p>', 'category_ids' => [$tees->id], 'weight_grams' => 220, 'tags' => ['summer', 'cotton'],
            'options' => [['name' => 'Size', 'values' => ['S', 'M', 'L']], ['name' => 'Color', 'values' => [['value' => 'Black', 'swatch' => '#111111'], ['value' => 'White', 'swatch' => '#ffffff']]]],
            'variants' => collect(['S', 'M', 'L'])->flatMap(fn ($s) => collect(['Black', 'White'])->map(fn ($c) => [
                'sku' => "TEE-$s-".strtoupper($c), 'option_values' => ['Size' => $s, 'Color' => $c], 'stock' => 25,
            ]))->all(),
        ]);
        $products->save([
            'name' => 'Canvas Tote Bag', 'status' => 'active', 'currency' => $cur, 'base_price' => 450000, 'weight_grams' => 300,
            'sku' => 'TOTE', 'variants' => [['sku' => 'TOTE-001', 'stock' => 40]],
        ]);
    }
}
