<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Review;
use Illuminate\Http\Request;

class ReviewController extends Controller
{
    /**
     * =========================================================
     * LIST REVIEWS
     * =========================================================
     */
    public function index(Request $request)
    {
        $query = Review::with([
            'product:id,name,slug,thumbnail',
            'user:id,name,phone,email',
            'order:id,order_number',
        ]);

        /*
        |--------------------------------------------------------------------------
        | SEARCH
        |--------------------------------------------------------------------------
        */

        if ($request->filled('search')) {

            $search = trim($request->search);

            $query->where(function ($q) use ($search) {

                $q->where('review', 'LIKE', "%{$search}%")

                    ->orWhere('reviewer_name', 'LIKE', "%{$search}%")

                    ->orWhereHas('user', function ($userQuery) use ($search) {

                        $userQuery
                            ->where('name', 'LIKE', "%{$search}%")
                            ->orWhere('phone', 'LIKE', "%{$search}%")
                            ->orWhere('email', 'LIKE', "%{$search}%");

                    })

                    ->orWhereHas('product', function ($productQuery) use ($search) {

                        $productQuery
                            ->where('name', 'LIKE', "%{$search}%");

                    });

            });
        }


        /*
        |--------------------------------------------------------------------------
        | PRODUCT
        |--------------------------------------------------------------------------
        */

        if ($request->filled('product_id')) {

            $query->where(
                'product_id',
                $request->product_id
            );
        }


        /*
        |--------------------------------------------------------------------------
        | STATUS
        |--------------------------------------------------------------------------
        */

        if ($request->filled('status')) {

            $query->where(
                'status',
                $request->status
            );
        }


        /*
        |--------------------------------------------------------------------------
        | RATING
        |--------------------------------------------------------------------------
        */

        if ($request->filled('rating')) {

            $query->where(
                'rating',
                $request->rating
            );
        }


        /*
        |--------------------------------------------------------------------------
        | PROMOTIONAL
        |--------------------------------------------------------------------------
        */

        if ($request->filled('is_promotional')) {

            $query->where(
                'is_promotional',
                $request->is_promotional
            );
        }


        /*
        |--------------------------------------------------------------------------
        | FROM DATE
        |--------------------------------------------------------------------------
        */

        if ($request->filled('from_date')) {

            $query->whereDate(
                'created_at',
                '>=',
                $request->from_date
            );
        }


        /*
        |--------------------------------------------------------------------------
        | TO DATE
        |--------------------------------------------------------------------------
        */

        if ($request->filled('to_date')) {

            $query->whereDate(
                'created_at',
                '<=',
                $request->to_date
            );
        }


        /*
        |--------------------------------------------------------------------------
        | SORT
        |--------------------------------------------------------------------------
        */

        $query->orderByDesc('created_at');


        /*
        |--------------------------------------------------------------------------
        | PAGINATION
        |--------------------------------------------------------------------------
        */

        $reviews = $query->paginate(
            $request->get('per_page', 20)
        );


        /*
        |--------------------------------------------------------------------------
        | RESPONSE
        |--------------------------------------------------------------------------
        */

        return response()->json([
            'status' => true,

            'message' =>
                'Reviews fetched successfully.',

            'data' => $reviews,
        ]);
    }


    /**
     * =========================================================
     * APPROVE REVIEW
     * =========================================================
     */
    public function approve($id)
    {
        $review = Review::findOrFail($id);

        $review->update([
            'status' => 1,
        ]);

        return response()->json([
            'status' => true,

            'message' =>
                'Review approved successfully.',

            'data' => $review,
        ]);
    }


    /**
     * =========================================================
     * REJECT REVIEW
     * =========================================================
     */
    public function reject($id)
    {
        $review = Review::findOrFail($id);

        $review->update([
            'status' => 0,
        ]);

        return response()->json([
            'status' => true,

            'message' =>
                'Review rejected successfully.',

            'data' => $review,
        ]);
    }


    /**
     * =========================================================
     * CREATE PROMOTIONAL REVIEW
     * =========================================================
     */
    public function storePromotional(Request $request)
    {
        $validated = $request->validate([

            'product_id' => [
                'required',
                'integer',
                'exists:products,id',
            ],

            'reviewer_name' => [
                'required',
                'string',
                'max:255',
            ],

            'rating' => [
                'required',
                'integer',
                'min:1',
                'max:5',
            ],

            'review' => [
                'required',
                'string',
            ],

        ]);


        $review = Review::create([

            'product_id' =>
                $validated['product_id'],

            'user_id' => null,

            'reviewer_name' =>
                $validated['reviewer_name'],

            'order_id' => null,

            'rating' =>
                $validated['rating'],

            'review' =>
                $validated['review'],

            'status' => 1,

            'is_promotional' => 1,

            'likes' => [],

        ]);


        /*
        |--------------------------------------------------------------------------
        | LOAD PRODUCT
        |--------------------------------------------------------------------------
        */

        $review->load([
            'product:id,name,slug,thumbnail',
        ]);


        return response()->json([
            'status' => true,

            'message' =>
                'Promotional review created successfully.',

            'data' => $review,
        ]);
    }


    /**
     * =========================================================
     * DELETE REVIEW
     * =========================================================
     */
    public function destroy($id)
    {
        $review = Review::findOrFail($id);

        $review->delete();

        return response()->json([
            'status' => true,

            'message' =>
                'Review deleted successfully.',
        ]);
    }
}