<?php

use Illuminate\Support\Facades\Schedule;

/*
| Dijalankan oleh `php artisan schedule:work` (dinyalakan scripts/dev.ps1). dev.ps1 juga menjalankan
| `menimpa:prune` sekali saat mulai, sehingga pembersihan tetap terjadi walau penjadwal sempat mati.
*/
Schedule::command('menimpa:prune')->hourly()->withoutOverlapping();
