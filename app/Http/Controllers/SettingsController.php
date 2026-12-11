<?php

namespace App\Http\Controllers;

use App\Services\Projects\Retention;
use Inertia\Inertia;
use Inertia\Response;

class SettingsController extends Controller
{
    public function show(Retention $retention): Response
    {
        return Inertia::render('Settings', [
            'retentionHours' => $retention->hours(),
            'strings' => __('settings', ['hours' => $retention->hours()]),
        ]);
    }
}
