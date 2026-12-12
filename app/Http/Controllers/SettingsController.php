<?php

namespace App\Http\Controllers;

use App\Services\Projects\Retention;
use App\Services\Settings\Preferences;
use Inertia\Inertia;
use Inertia\Response;

class SettingsController extends Controller
{
    public function show(Retention $retention, Preferences $preferences): Response
    {
        return Inertia::render('Settings', [
            'retentionHours' => $retention->hours(),
            'preferences' => $preferences->toArray(),
            'strings' => __('settings', ['hours' => $retention->hours()]),
        ]);
    }
}
