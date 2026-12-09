<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Favourite;
use App\Models\Product;
use Illuminate\Http\Request;

class FavouriteController extends Controller
{
    public function toggle(Request $request)
    {
        $request->validate([
            'product_id' => 'required|exists:products,id'
        ]);

        $user = auth()->user();

        $exists = Favourite::where('user_id', $user->id)
            ->where('product_id', $request->product_id)
            ->first();

        if ($exists) {

            $exists->delete();

            return response()->json([
                'status' => true,
                'is_favourite' => false,
                'message' => 'Removed from favourites'
            ]);
        }

        Favourite::create([
            'user_id' => $user->id,
            'product_id' => $request->product_id
        ]);

        return response()->json([
            'status' => true,
            'is_favourite' => true,
            'message' => 'Added to favourites'
        ]);
    }


    public function index()
    {
        $user = auth()->user();

        $favourites = Favourite::with([
            'product.images',
            'product.weightVariants'
        ])
            ->where('user_id', $user->id)
            ->whereHas('product')
            ->latest()
            ->get();

        $data = $favourites->map(function ($fav) {

            $product = $fav->product;

            $variant = $product->weightVariants->first();

            $price = (float) ($product->sale_price ?: $product->price);
            $originalPrice = (float) $product->price;

            $discountPercentage = 0;

            if (
                $product->sale_price &&
                $originalPrice > 0 &&
                $product->sale_price < $product->price
            ) {
                $discountPercentage = round(
                    (($originalPrice - $price) / $originalPrice) * 100
                );
            }

            return [
                'favourite_id' => $fav->id,

                'product_id' => $product->id,
 'slug' => $product->slug,

                'name' => $product->name,

                'thumbnail' => $product->thumbnail_url,

                'weight' => $variant?->weight,

                'cut_type' => $variant?->name,

                'price' => $price,

                'original_price' => $originalPrice,

                'discount_percentage' => $discountPercentage,

                'is_favourite' => true,
            ];
        })->values();

        return response()->json([
            'status' => true,
            'message' => 'Favourite list fetched successfully',
            'data' => $data,
        ]);
    }
}
