<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Public event history
    |--------------------------------------------------------------------------
    |
    | How many days after it ends a published event stays in the public "Past
    | events" listing. Set to 0 to keep finished events out of public browsing.
    | Direct links keep working until the event is archived.
    |
    */

    'public_history_days' => (int) env('EVENTS_PUBLIC_HISTORY_DAYS', 365),

];
