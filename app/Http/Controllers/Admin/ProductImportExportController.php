<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Services\Catalog\PricingService;
use App\Services\Catalog\ProductService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * CSV import/export, Shopify-style: one row per variant, rows with the same `handle` form one product.
 * Prices in the file are in MAJOR units (12.50); the database stores minor units.
 */
class ProductImportExportController extends Controller
{
    private const HEADERS = ['handle', 'name', 'status', 'currency', 'base_price', 'description', 'tags', 'category_slugs',
        'option1_name', 'option1_value', 'option2_name', 'option2_value', 'option3_name', 'option3_value',
        'variant_sku', 'variant_price', 'variant_sale_price', 'variant_stock'];

    public function __construct(private ProductService $products, private PricingService $pricing) {}

    public function export(): StreamedResponse
    {
        return response()->streamDownload(function () {
            $out = fopen('php://output', 'w');
            fputcsv($out, self::HEADERS);
            Product::with(['variants.optionValues.option', 'variants.levels', 'categories:id,slug'])->orderBy('id')->chunk(200, function ($chunk) use ($out) {
                foreach ($chunk as $p) {
                    $dec = $this->pricing->decimals($p->currency);
                    foreach ($p->variants as $i => $v) {
                        $opts = $v->optionValues->sortBy('product_option_id')->values();
                        $row = [$p->slug, $i === 0 ? $p->name : '', $p->status, $p->currency, number_format($p->base_price / 10 ** $dec, $dec, '.', ''),
                            $i === 0 ? strip_tags((string) $p->description) : '', implode('|', $p->tags ?? []), implode('|', $p->categories->pluck('slug')->all())];
                        for ($k = 0; $k < 3; $k++) {
                            $row[] = $opts[$k]->option->name ?? '';
                            $row[] = $opts[$k]->value ?? '';
                        }
                        $row[] = $v->sku;
                        $row[] = $v->price === null ? '' : number_format($v->price / 10 ** $dec, $dec, '.', '');
                        $row[] = $v->sale_price === null ? '' : number_format($v->sale_price / 10 ** $dec, $dec, '.', '');
                        $row[] = $v->levels->sum('on_hand');
                        fputcsv($out, array_map(fn ($c) => $this->csvSafe($c), $row));
                    }
                }
            });
            fclose($out);
        }, 'products-'.date('Ymd').'.csv', ['Content-Type' => 'text/csv']);
    }

    /** Neutralise spreadsheet formula injection in exported cells. */
    private function csvSafe(mixed $v): mixed
    {
        return is_string($v) && $v !== '' && in_array($v[0], ['=', '+', '-', '@'], true) && ! is_numeric($v) ? "'".$v : $v;
    }

    public function import(Request $request): JsonResponse
    {
        $request->validate(['file' => ['required', 'file', 'mimes:csv,txt', 'max:5120'], 'dry_run' => ['sometimes', 'boolean']]);
        $fh = fopen($request->file('file')->getRealPath(), 'r');
        $header = array_map(fn ($h) => strtolower(trim($h)), fgetcsv($fh) ?: []);
        abort_unless(in_array('handle', $header, true) && in_array('variant_sku', $header, true), 422, 'CSV must contain handle and variant_sku columns.');

        $groups = [];
        $line = 1;
        while (($cells = fgetcsv($fh)) !== false) {
            $line++;
            if (count($cells) !== count($header)) {
                $groups['__errors'][] = "Line $line: wrong number of columns.";
                continue;
            }
            $row = array_combine($header, $cells);
            if (trim($row['handle']) === '') {
                continue;
            }
            $groups[$row['handle']][] = $row + ['_line' => $line];
        }
        fclose($fh);

        $created = 0;
        $updated = 0;
        $errors = $groups['__errors'] ?? [];
        unset($groups['__errors']);

        foreach ($groups as $handle => $rows) {
            try {
                $payload = $this->payload($handle, $rows);
                if ($request->boolean('dry_run')) {
                    continue;
                }
                $existing = Product::withTrashed()->where('slug', $handle)->first();
                DB::transaction(fn () => $this->products->save($payload, $existing, $request->user()->id));
                $existing ? $updated++ : $created++;
            } catch (BusinessRuleException|\Illuminate\Validation\ValidationException $e) {
                $errors[] = "Product '$handle' (line {$rows[0]['_line']}): ".$e->getMessage();
            }
        }
        return response()->json(['created' => $created, 'updated' => $updated, 'errors' => $errors, 'dry_run' => $request->boolean('dry_run')]);
    }

    private function payload(string $handle, array $rows): array
    {
        $first = $rows[0];
        $currency = strtoupper($first['currency'] ?: config('shop.base_currency'));
        if (! $this->pricing->isEnabled($currency)) {
            throw new BusinessRuleException("Currency $currency is not enabled.");
        }
        $dec = $this->pricing->decimals($currency);
        $minor = fn ($v) => ($v === '' || $v === null) ? null : (int) round(((float) $v) * 10 ** $dec);

        $options = [];
        $variants = [];
        foreach ($rows as $r) {
            $sel = [];
            for ($k = 1; $k <= 3; $k++) {
                $n = trim($r["option{$k}_name"] ?? '');
                $val = trim($r["option{$k}_value"] ?? '');
                if ($n !== '' && $val !== '') {
                    $options[$n][$val] = true;
                    $sel[$n] = $val;
                }
            }
            $variants[] = array_filter([
                'sku' => trim($r['variant_sku']), 'option_values' => $sel ?: null, 'price' => $minor($r['variant_price']),
                'sale_price' => $minor($r['variant_sale_price']), 'stock' => $r['variant_stock'] === '' ? null : (int) $r['variant_stock'],
            ], fn ($v) => $v !== null);
        }
        $payload = [
            'name' => $first['name'] ?: $handle, 'slug' => $handle, 'status' => in_array($first['status'], ['draft', 'active', 'archived'], true) ? $first['status'] : 'draft',
            'currency' => $currency, 'base_price' => $minor($first['base_price']) ?? 0, 'description' => $first['description'] ?: null,
            'tags' => array_values(array_filter(explode('|', $first['tags']))),
            'options' => array_map(fn ($name, $vals) => ['name' => $name, 'values' => array_map(fn ($v) => ['value' => $v], array_keys($vals))], array_keys($options), array_values($options)),
            'variants' => $variants,
        ];
        $slugs = array_filter(explode('|', $first['category_slugs']));
        if ($slugs) {
            $payload['category_ids'] = \App\Models\Category::whereIn('slug', $slugs)->pluck('id')->all();
        }
        return $payload;
    }
}
