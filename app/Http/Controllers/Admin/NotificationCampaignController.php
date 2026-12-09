<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Admin;
use App\Models\NotificationCampaign;
use App\Models\NotificationCampaignUser;
use App\Models\User;
use App\Models\DeliveryZone;
use App\Services\NotificationService;

use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Storage;
class NotificationCampaignController extends Controller
{
    public function index(Request $request)
{
    $campaigns = NotificationCampaign::latest()->paginate(20);

    return response()->json([
        'status' => true,
        'data' => $campaigns
    ]);
}

public function show($id)
{
    $campaign = NotificationCampaign::with('users')->find($id);

    if (!$campaign) {
        return response()->json([
            'status' => false,
            'message' => 'Campaign not found.'
        ]);
    }

    return response()->json([
        'status' => true,
        'data' => $campaign
    ]);
}
public function store(Request $request)
{
    $validator = Validator::make($request->all(), [
        'title' => 'required|max:255',
        'message' => 'required',
        'target_type' => 'required|in:all,selected,delivery_zone,radius',
        'image' => 'nullable|image',
        'user_ids' => 'required_if:target_type,selected|array',
'user_ids.*' => 'exists:users,id',
        'delivery_zone_id' => 'nullable|exists:delivery_zones,id',
        'latitude' => 'nullable',
        'longitude' => 'nullable',
        'radius_km' => 'nullable'
    ]);

    if ($validator->fails()) {
        return response()->json([
            'status'=>false,
            'message'=>$validator->errors()->first()
        ]);
    }

    $image = null;

    if ($request->hasFile('image')) {

        $image = $request->file('image')
            ->store('notification_campaigns','public');
    }

    $campaign = NotificationCampaign::create([

        'admin_id'=>auth()->id(),

        'title'=>$request->title,

        'message'=>$request->message,

        'image'=>$image,

        'target_type'=>$request->target_type,

        'latitude'=>$request->latitude,

        'longitude'=>$request->longitude,

        'radius_km'=>$request->radius_km,
    ]);

    if($request->target_type=='selected'){

        $campaign->users()->sync($request->user_ids);
    }

    return response()->json([
        'status'=>true,
        'message'=>'Campaign created successfully.',
        'data'=>$campaign
    ]);
}
public function update(Request $request,$id)
{
    $campaign=NotificationCampaign::find($id);

    if(!$campaign){

        return response()->json([
            'status'=>false,
            'message'=>'Campaign not found.'
        ]);
    }

    $validator=Validator::make($request->all(),[
        'title'=>'required',
        'message'=>'required',
        'target_type'=>'required|in:all,selected,delivery_zone,radius',
        'image'=>'nullable|image'
    ]);

    if($validator->fails()){

        return response()->json([
            'status'=>false,
            'message'=>$validator->errors()->first()
        ]);
    }

    if($request->hasFile('image')){

        if($campaign->image){
            Storage::disk('public')->delete($campaign->image);
        }

        $campaign->image=$request->file('image')
            ->store('notification_campaigns','public');
    }

    $campaign->title=$request->title;
    $campaign->message=$request->message;
    $campaign->target_type=$request->target_type;
    $campaign->latitude=$request->latitude;
    $campaign->longitude=$request->longitude;
    $campaign->radius_km=$request->radius_km;

    $campaign->save();

    if($campaign->target_type=='selected'){

        $campaign->users()->sync($request->user_ids);
    }else{

        $campaign->users()->detach();
    }

    return response()->json([
        'status'=>true,
        'message'=>'Campaign updated successfully.'
    ]);
}

public function destroy($id)
{
    $campaign=NotificationCampaign::find($id);

    if(!$campaign){

        return response()->json([
            'status'=>false,
            'message'=>'Campaign not found.'
        ]);
    }

    if($campaign->image){

        Storage::disk('public')->delete($campaign->image);
    }

    $campaign->delete();

    return response()->json([
        'status'=>true,
        'message'=>'Campaign deleted successfully.'
    ]);
}
public function sendNotification($id)
{
    $campaign=NotificationCampaign::with('users')->find($id);

    if(!$campaign){

        return response()->json([
            'status'=>false,
            'message'=>'Campaign not found.'
        ]);
    }

    switch ($campaign->target_type){

        case 'all':

            $users=User::all();

        break;

        case 'selected':

            $users=$campaign->users;

        break;

        case 'delivery_zone':

            $zone=DeliveryZone::find($campaign->delivery_zone_id);

            $users=User::where('current_address','LIKE','%'.$zone->pincode.'%')->get();

        break;

        case 'radius':

            $users=User::select('*')
                ->selectRaw("(
                    6371 *
                    acos(
                        cos(radians(?))
                        * cos(radians(latitude))
                        * cos(radians(longitude)-radians(?))
                        + sin(radians(?))
                        * sin(radians(latitude))
                    )
                ) as distance",[
                    $campaign->latitude,
                    $campaign->longitude,
                    $campaign->latitude
                ])
                ->having('distance','<=',$campaign->radius_km)
                ->get();

        break;

        default:

            $users=collect();
    }

    $notificationService=app(NotificationService::class);

    foreach($users as $user){

        $notificationService->send(

            $user->id,

            'customer',

            'campaign',

            $campaign->title,

            $campaign->message,

            $campaign->id,

            NotificationCampaign::class,

            [
                'image'=>$campaign->image_url
            ]
        );
    }

    return response()->json([
        'status'=>true,
        'message'=>'Notification sent successfully.'
    ]);
}

}
