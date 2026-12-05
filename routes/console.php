<?php

use Illuminate\Support\Facades\Schedule;

// Upcoming bills and income appear as pending entries 30 days ahead. Safe to run more
// than once: every recurrence remembers how far it got and entries are unique per date.
Schedule::command('recurring:generate')->dailyAt('03:10')->withoutOverlapping()->onOneServer();
