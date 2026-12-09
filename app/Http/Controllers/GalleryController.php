<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class GalleryController extends Controller
{
    public function index(): JsonResponse
    {
        $gallery = DB::table('gallery')
            ->orderBy('section')
            ->orderBy('display_order')
            ->orderBy('id')
            ->get();

        $gallery->transform(function ($item) {
            $item->url = $item->file_name
                ? asset('storage/gallery/' . $item->file_name)
                : null;

            return $item;
        });

        return response()->json([
            'status' => true,
            'data' => $gallery,
        ]);
    }

    public function sections(): JsonResponse
    {
        $gallery = DB::table('gallery')
            ->orderBy('section')
            ->orderBy('display_order')
            ->orderBy('id')
            ->get()
            ->groupBy('section');

        $gallery->transform(function ($items) {
            return $items->map(function ($item) {
                $item->url = $item->file_name
                    ? asset('storage/gallery/' . $item->file_name)
                    : null;

                return $item;
            })->values();
        });

        return response()->json([
            'status' => true,
            'data' => $gallery,
        ]);
    }
}
