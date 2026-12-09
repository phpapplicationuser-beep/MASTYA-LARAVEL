<?php

namespace App\Exports;

use App\Models\Product;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class  ProductsExport implements FromCollection, WithHeadings, WithStyles, ShouldAutoSize, WithEvents
{
  protected array $filters;
protected array $mergeRanges = [];

    public function __construct(array $filters = [])
    {
        $this->filters = $filters;
    }

    /*
    |--------------------------------------------------------------------------
    | HEADINGS
    |--------------------------------------------------------------------------
    */

    public function headings(): array
    {
        return [
            'SI No',
            'Product Name',
            'Category',
            'Stock',
            'Total Stock',
            'Low Stock (Less than 10)',
            'Store',
            'Variant Name',
            'Size',
            'Price',
            'Quantity',
            'Stock',
            'Low Stock (Less than 5)',
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | PRODUCTS
    |--------------------------------------------------------------------------
    */

    public function collection()
    {
       $selectedZoneId = $this->filters['delivery_zone_id'] ?? null;

$query = Product::with([
    'categories',

    /*
    |--------------------------------------------------------------------------
    | VARIANT INVENTORIES
    |--------------------------------------------------------------------------
    */

    'weightVariants' => function ($variantQuery) use ($selectedZoneId) {

        $variantQuery->with([
            'inventories' => function ($inventoryQuery) use ($selectedZoneId) {

                if (
                    $selectedZoneId !== null &&
                    $selectedZoneId !== ''
                ) {
                    $inventoryQuery->where(
                        'delivery_zone_id',
                        $selectedZoneId
                    );
                }

                $inventoryQuery->with('zone');
            }
        ]);
    },

    /*
    |--------------------------------------------------------------------------
    | PRODUCT INVENTORIES
    |--------------------------------------------------------------------------
    */

    'inventories' => function ($inventoryQuery) use ($selectedZoneId) {

        if (
            $selectedZoneId !== null &&
            $selectedZoneId !== ''
        ) {
            $inventoryQuery->where(
                'delivery_zone_id',
                $selectedZoneId
            );
        }

        $inventoryQuery->with('zone');
    },
]);

        /*
        |--------------------------------------------------------------------------
        | PRODUCT NAME
        |--------------------------------------------------------------------------
        */

        if (
            !empty($this->filters['name'])
        ) {

            $query->where(
                'name',
                'like',
                '%' .
                $this->filters['name'] .
                '%'
            );
        }

        /*
        |--------------------------------------------------------------------------
        | CATEGORY
        |--------------------------------------------------------------------------
        */

        if (
            !empty($this->filters['category_id'])
        ) {

            $query->whereHas(
                'categories',
                function ($q) {

                    $q->where(
                        'categories.id',
                        $this->filters['category_id']
                    );

                }
            );
        }

        /*
        |--------------------------------------------------------------------------
        | DELIVERY ZONE
        |--------------------------------------------------------------------------
        */

        if (
            !empty($this->filters['delivery_zone_id'])
        ) {

            $zoneId =
                $this->filters['delivery_zone_id'];

            $query->where(function ($q) use ($zoneId) {

                $q->whereHas(
                    'weightVariants.inventories',
                    function ($inventoryQuery) use ($zoneId) {

                        $inventoryQuery->where(
                            'delivery_zone_id',
                            $zoneId
                        );

                    }
                );

                $q->orWhereHas(
                    'inventories',
                    function ($inventoryQuery) use ($zoneId) {

                        $inventoryQuery->where(
                            'delivery_zone_id',
                            $zoneId
                        );

                    }
                );

            });
        }

        /*
        |--------------------------------------------------------------------------
        | MANAGE STOCK
        |--------------------------------------------------------------------------
        */

        if (
            isset($this->filters['manage_stock']) &&
            $this->filters['manage_stock'] !== ''
        ) {

            $query->where(
                'manage_stock',
                $this->filters['manage_stock']
            );
        }

        /*
        |--------------------------------------------------------------------------
        | STOCK STATUS
        |--------------------------------------------------------------------------
        */

        if (
            !empty($this->filters['stock_status'])
        ) {

            $status =
                $this->filters['stock_status'];

            if (
                $status === 'in_stock'
            ) {

                $query->where(function ($q) {

                    $q->whereHas(
                        'weightVariants.inventories',
                        function ($inventoryQuery) {

                            $inventoryQuery->where(
                                'stock_status',
                                'in_stock'
                            )->where(
                                'stock',
                                '>',
                                0
                            );

                        }
                    );

                    $q->orWhereHas(
                        'inventories',
                        function ($inventoryQuery) {

                            $inventoryQuery->where(
                                'stock_status',
                                'in_stock'
                            )->where(
                                'stock',
                                '>',
                                0
                            );

                        }
                    );

                });

            } elseif (
                $status === 'out_of_stock'
            ) {

                /*
                 * Product has no positive stock.
                 */
                $query->whereDoesntHave(
                    'weightVariants.inventories',
                    function ($inventoryQuery) {

                        $inventoryQuery->where(
                            'stock',
                            '>',
                            0
                        );

                    }
                )->whereDoesntHave(
                    'inventories',
                    function ($inventoryQuery) {

                        $inventoryQuery->where(
                            'stock',
                            '>',
                            0
                        );

                    }
                );
            }
        }

        /*
        |--------------------------------------------------------------------------
        | PRICE FROM
        |--------------------------------------------------------------------------
        */

        if (
            !empty($this->filters['price_from'])
        ) {

            $query->where(
                'price',
                '>=',
                $this->filters['price_from']
            );
        }

        /*
        |--------------------------------------------------------------------------
        | PRICE TO
        |--------------------------------------------------------------------------
        */

        if (
            !empty($this->filters['price_to'])
        ) {

            $query->where(
                'price',
                '<=',
                $this->filters['price_to']
            );
        }

        /*
        |--------------------------------------------------------------------------
        | SALE PRICE FROM
        |--------------------------------------------------------------------------
        */

        if (
            !empty($this->filters['sale_from'])
        ) {

            $query->where(
                'sale_price',
                '>=',
                $this->filters['sale_from']
            );
        }

        /*
        |--------------------------------------------------------------------------
        | SALE PRICE TO
        |--------------------------------------------------------------------------
        */

        if (
            !empty($this->filters['sale_to'])
        ) {

            $query->where(
                'sale_price',
                '<=',
                $this->filters['sale_to']
            );
        }

        /*
        |--------------------------------------------------------------------------
        | AVAILABILITY
        |--------------------------------------------------------------------------
        */

        if (
            isset($this->filters['availability']) &&
            $this->filters['availability'] !== ''
        ) {

            $query->where(
                'is_available',
                $this->filters['availability']
            );
        }

        /*
        |--------------------------------------------------------------------------
        | SORT
        |--------------------------------------------------------------------------
        */

        switch (
            $this->filters['sort_by'] ?? ''
        ) {

            case 'name_asc':

                $query->orderBy(
                    'name',
                    'asc'
                );

                break;

            case 'name_desc':

                $query->orderBy(
                    'name',
                    'desc'
                );

                break;

            case 'price_low':

                $query->orderBy(
                    'price',
                    'asc'
                );

                break;

            case 'price_high':

                $query->orderBy(
                    'price',
                    'desc'
                );

                break;

            default:

                $query->orderBy(
                    'id',
                    'desc'
                );

                break;
        }

return $this->buildRows(
    $query->get(),
    $selectedZoneId
);
    }

    /*
    |--------------------------------------------------------------------------
    | BUILD EXCEL ROWS
    |--------------------------------------------------------------------------
    */

protected function buildRows(
    Collection $products,
    $selectedZoneId = null
): Collection {

    $rows = collect();

    $siNo = 1;

    foreach ($products as $product) {

        // Excel row where this product starts.
        // Header is row 1, so first data row is 2.
        $startRow = $rows->count() + 2;

        /*
        |--------------------------------------------------------------------------
        | CATEGORY
        |--------------------------------------------------------------------------
        */

        $category = '';

        if (
            $product->categories &&
            $product->categories->count()
        ) {

            $category = $product->categories
                ->pluck('name')
                ->filter()
                ->unique()
                ->implode(', ');

        } elseif (!empty($product->category_names)) {

            $category = collect($product->category_names)
                ->implode(', ');
        }

        if (empty($category)) {
            $category = '-';
        }

        /*
        |--------------------------------------------------------------------------
        | VARIANTS
        |--------------------------------------------------------------------------
        */

        $variants =
            $product->weightVariants ??
            collect();

        /*
        |--------------------------------------------------------------------------
        | TOTAL PRODUCT STOCK
        |--------------------------------------------------------------------------
        */

        $totalStock = 0;

        if ($variants->count()) {

            foreach ($variants as $variant) {

                foreach (
                    ($variant->inventories ?? [])
                    as $inventory
                ) {

                    $totalStock += (int) (
                        $inventory->stock ?? 0
                    );
                }
            }

        } else {

            foreach (
                ($product->inventories ?? [])
                as $inventory
            ) {

                if (
                    !empty($inventory->product_variant_id)
                ) {
                    continue;
                }

                $totalStock += (int) (
                    $inventory->stock ?? 0
                );
            }
        }

        /*
        |--------------------------------------------------------------------------
        | PRODUCT STOCK
        |--------------------------------------------------------------------------
        */

        $productStock =
            $totalStock > 0
                ? 'In stock'
                : 'Out of Stock';

        /*
        |--------------------------------------------------------------------------
        | PRODUCT LOW STOCK
        |--------------------------------------------------------------------------
        */

        $productLowStock =
            $totalStock < 10
                ? 'Yes'
                : 'No';

        /*
        |--------------------------------------------------------------------------
        | BUILD PRODUCT ROWS
        |--------------------------------------------------------------------------
        */

        if ($variants->count()) {

            foreach ($variants as $variant) {

                $inventories =
                    $variant->inventories ??
                    collect();

                /*
                |--------------------------------------------------------------------------
                | VARIANT WITHOUT INVENTORY
                |--------------------------------------------------------------------------
                */

                if ($inventories->count() === 0) {

                    $rows->push(
                        $this->makeRow(
                            $siNo,
                            $product,
                            $category,
                            $productStock,
                            $totalStock,
                            $productLowStock,
                            '-',
                            $variant->size ?? 'Standard',
                            $variant->weight ?? '-',
                            $this->getVariantPrice($variant),
                            0
                        )
                    );

                    continue;
                }

                /*
                |--------------------------------------------------------------------------
                | ONE ROW PER STORE
                |--------------------------------------------------------------------------
                */

                foreach ($inventories as $inventory) {

                    $rows->push(
                        $this->makeRow(
                            $siNo,
                            $product,
                            $category,
                            $productStock,
                            $totalStock,
                            $productLowStock,
                            $inventory->zone?->name ?? 'Store',
                            $variant->size ?? 'Standard',
                            $variant->weight ?? '-',
                            $this->getVariantPrice($variant),
                            (int) (
                                $inventory->stock ?? 0
                            )
                        )
                    );
                }
            }

        } else {

            /*
            |--------------------------------------------------------------------------
            | STANDARD PRODUCT
            |--------------------------------------------------------------------------
            */

            $inventories =
                ($product->inventories ?? collect())
                ->filter(
                    function ($inventory) {

                        return empty(
                            $inventory->product_variant_id
                        );
                    }
                );

            if ($inventories->count()) {

                foreach ($inventories as $inventory) {

                    $rows->push(
                        $this->makeRow(
                            $siNo,
                            $product,
                            $category,
                            $productStock,
                            $totalStock,
                            $productLowStock,
                            $inventory->zone?->name ?? 'Store',
                            'Standard',
                            $product->weight ?? '-',
                            $this->getProductPrice($product),
                            (int) (
                                $inventory->stock ?? 0
                            )
                        )
                    );
                }

            } else {

                $rows->push(
                    $this->makeRow(
                        $siNo,
                        $product,
                        $category,
                        $productStock,
                        $totalStock,
                        $productLowStock,
                        '-',
                        'Standard',
                        $product->weight ?? '-',
                        $this->getProductPrice($product),
                        0
                    )
                );
            }
        }

        /*
        |--------------------------------------------------------------------------
        | EXCEL END ROW FOR THIS PRODUCT
        |--------------------------------------------------------------------------
        */

        $endRow = $rows->count() + 1;

        /*
        |--------------------------------------------------------------------------
        | SAVE SI NO MERGE RANGE
        |--------------------------------------------------------------------------
        */

        $this->mergeRanges[] = [
            'si_no' => $siNo,
            'start' => $startRow,
            'end' => $endRow,
        ];

        $siNo++;
    }

    return $rows;
}

    /*
    |--------------------------------------------------------------------------
    | CREATE ROW
    |--------------------------------------------------------------------------
    */

    protected function makeRow(
        int $siNo,
        $product,
        string $category,
        string $productStock,
        int|float $totalStock,
        string $productLowStock,
        string $store,
        string $variantName,
        string $size,
        int|float $price,
        int|float $quantity
    ): array {

        /*
         * Quantity stock status.
         */
        $quantityStock =
            $quantity > 0
                ? 'In Stock'
                : 'Out of Stock';

        /*
         * Low stock when quantity
         * is less than 5.
         */
        $quantityLowStock =
            $quantity < 5
                ? 'Yes'
                : 'No';

        return [

            /*
             * SI No only on first row
             * of each product.
             */
            $siNo,

            $product->name ?? '-',

            $category,

            $productStock,

            $totalStock,

            $productLowStock,

            $store,

            $variantName,

            $size,

            'Rs ' .
                number_format(
                    (float) $price,
                    2
                ),

            $quantity,

            $quantityStock,

            $quantityLowStock,
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | VARIANT PRICE
    |--------------------------------------------------------------------------
    */

    protected function getVariantPrice(
        $variant
    ): float {

        if (
            isset($variant->effective_price)
        ) {

            return (float)
                $variant->effective_price;
        }

        if (
            isset($variant->sale_price) &&
            $variant->sale_price !== null
        ) {

            return (float)
                $variant->sale_price;
        }

        return (float) (
            $variant->price ?? 0
        );
    }

    /*
    |--------------------------------------------------------------------------
    | PRODUCT PRICE
    |--------------------------------------------------------------------------
    */

    protected function getProductPrice(
        $product
    ): float {

        if (
            isset($product->sale_price) &&
            $product->sale_price !== null
        ) {

            return (float)
                $product->sale_price;
        }

        return (float) (
            $product->price ?? 0
        );
    }

    /*
    |--------------------------------------------------------------------------
    | STYLES
    |--------------------------------------------------------------------------
    */

    public function styles(
        Worksheet $sheet
    ) {

        return [

            1 => [
                'font' => [
                    'bold' => true,
                ],

                'alignment' => [
                    'horizontal' =>
                        'center',
                    'vertical' =>
                        'center',
                    'wrapText' =>
                        true,
                ],
            ],

        ];
    }

    /*
    |--------------------------------------------------------------------------
    | EVENTS
    |--------------------------------------------------------------------------
    */
public function registerEvents(): array
{
    return [

        AfterSheet::class =>
            function (AfterSheet $event) {

                $sheet =
                    $event->sheet->getDelegate();

                $highestRow =
                    $sheet->getHighestRow();

                /*
                |--------------------------------------------------------------------------
                | FREEZE HEADER
                |--------------------------------------------------------------------------
                */

                $sheet->freezePane('A2');

                /*
                |--------------------------------------------------------------------------
                | HEADER
                |--------------------------------------------------------------------------
                */

                $sheet
                    ->getRowDimension(1)
                    ->setRowHeight(30);

                /*
                |--------------------------------------------------------------------------
                | GENERAL STYLE
                |--------------------------------------------------------------------------
                */

                $sheet
                    ->getStyle(
                        'A1:M' . $highestRow
                    )
                    ->getAlignment()
                    ->setVertical('center')
                    ->setWrapText(true);

                /*
                |--------------------------------------------------------------------------
                | HEADER STYLE
                |--------------------------------------------------------------------------
                */

                $sheet
                    ->getStyle('A1:M1')
                    ->getFont()
                    ->setBold(true);

                $sheet
                    ->getStyle('A1:M1')
                    ->getAlignment()
                    ->setHorizontal('center')
                    ->setVertical('center')
                    ->setWrapText(true);

                /*
                |--------------------------------------------------------------------------
                | MERGE SI NO FOR EACH PRODUCT
                |--------------------------------------------------------------------------
                */

                foreach ($this->mergeRanges as $range) {

                    $start = $range['start'];
                    $end   = $range['end'];

                    /*
                     * Only merge when product
                     * contains more than one row.
                     */
                    if ($end > $start) {

                        $sheet->mergeCells(
                            'A' .
                            $start .
                            ':A' .
                            $end
                        );
                    }

                    /*
                     * Center merged SI No.
                     */
                    $sheet
                        ->getStyle(
                            'A' .
                            $start .
                            ':A' .
                            $end
                        )
                        ->getAlignment()
                        ->setHorizontal('center')
                        ->setVertical('center');
                }

                /*
                |--------------------------------------------------------------------------
                | SI NO ALIGNMENT
                |--------------------------------------------------------------------------
                */

                $sheet
                    ->getStyle(
                        'A2:A' . $highestRow
                    )
                    ->getAlignment()
                    ->setHorizontal('center')
                    ->setVertical('center');

                /*
                |--------------------------------------------------------------------------
                | BORDERS
                |--------------------------------------------------------------------------
                */

                $sheet
                    ->getStyle(
                        'A1:M' . $highestRow
                    )
                    ->getBorders()
                    ->getAllBorders()
                    ->setBorderStyle(
                        \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN
                    );

                /*
                |--------------------------------------------------------------------------
                | COLUMN WIDTHS
                |--------------------------------------------------------------------------
                */

                $widths = [
                    'A' => 8,
                    'B' => 30,
                    'C' => 25,
                    'D' => 15,
                    'E' => 14,
                    'F' => 25,
                    'G' => 20,
                    'H' => 20,
                    'I' => 15,
                    'J' => 15,
                    'K' => 12,
                    'L' => 15,
                    'M' => 25,
                ];

                foreach ($widths as $column => $width) {

                    $sheet
                        ->getColumnDimension($column)
                        ->setWidth($width);
                }

                /*
                |--------------------------------------------------------------------------
                | FILTER
                |--------------------------------------------------------------------------
                */

                $sheet->setAutoFilter(
                    'A1:M' . $highestRow
                );
            },
    ];
}
}