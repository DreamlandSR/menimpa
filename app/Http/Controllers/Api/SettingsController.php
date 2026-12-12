<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateSettingsRequest;
use App\Services\Settings\Preferences;
use Illuminate\Http\JsonResponse;

class SettingsController extends Controller
{
    /** PATCH /settings → {settings} */
    public function update(UpdateSettingsRequest $request, Preferences $preferences): JsonResponse
    {
        if ($request->has('auto_detect')) {
            $preferences->setAutoDetect($request->boolean('auto_detect'));
        }
        if ($request->has('mask_dilate')) {
            $preferences->setMaskDilate($request->integer('mask_dilate'));
        }

        return response()->json(['settings' => $preferences->toArray()]);
    }
}
