<?php

use Crunz\Schedule;

// This closure must be loaded through ScheduleRunCommand::execute(), not a
// free-function bypass, so the regression test exercises the real
// require-inside-a-method binding that can leak class scope into task
// closures (see load_task_file() in src/Helpers.php for the full
// explanation). ArrayObject is a built-in global class referenced without
// a leading backslash, matching how consumer task files reference their
// own application model classes.
$schedule = new Schedule();
$schedule->run(function () {
    $container = new ArrayObject(['ok']);
    echo $container[0];
})->description('Global class reference');

return $schedule;
