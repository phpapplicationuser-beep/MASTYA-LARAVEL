<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

class BaseCrudController extends Controller
{
    protected $model;

    public function index()
    {
        return response()->json([
            'status' => true,
            'data' => $this->model::latest()->paginate(20)
        ]);
    }

    public function show($id)
    {
        $item = $this->model::findOrFail($id);

        return response()->json([
            'status' => true,
            'data' => $item
        ]);
    }

    public function destroy($id)
    {
        $item = $this->model::findOrFail($id);

        $item->delete();

        return response()->json([
            'status' => true,
            'message' => 'Deleted Successfully'
        ]);
    }
}