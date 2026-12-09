<?php

namespace App\Http\Controllers\Admin;

use App\Models\CuttingStyle;
use Illuminate\Http\Request;

class CuttingStyleController extends BaseCrudController
{
    protected $model = CuttingStyle::class;

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name'=>'required',
            'extra_charge'=>'required|numeric',
            'is_active'=>'required'
        ]);

        $style = CuttingStyle::create($validated);

        return response()->json([
            'status'=>true,
            'message'=>'Created',
            'data'=>$style
        ]);
    }

    public function update(Request $request,$id)
    {
        $style = CuttingStyle::findOrFail($id);

        $validated = $request->validate([
            'name'=>'required',
            'extra_charge'=>'required|numeric'
        ]);

        $style->update($validated);

        return response()->json([
            'status'=>true,
            'message'=>'Updated',
            'data'=>$style
        ]);
    }
}