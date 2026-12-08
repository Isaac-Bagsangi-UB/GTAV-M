<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Audit log retention
    |--------------------------------------------------------------------------
    |
    | How many days audit entries are kept. Older entries are removed once a day by the scheduled
    | "model:prune" task (routes/console.php); that task is the only way entries are ever deleted.
    | The website itself can add entries but never edit or delete them.
    |
    | Timestamps are stored in the application timezone (UTC by default), taken from the server clock,
    | which should be kept synchronised with a time server (NTP) so entries from different machines line up.
    |
    */

    'retention_days' => (int) env('AUDIT_RETENTION_DAYS', 365),

];
