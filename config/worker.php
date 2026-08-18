<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Real-time match policy
    |--------------------------------------------------------------------------
    |
    | Shared with the player room payload and the assigned worker. Used only
    | for rooms that already carry the existing is_bot flag. Values are seconds.
    |
    */

    'war_start_after_s' => (int) env('WAR_START_AFTER_S', 600),
    'war_end_after_s' => (int) env('WAR_END_AFTER_S', 3600),
    'human_disconnect_end_s' => (int) env('HUMAN_DISCONNECT_END_S', 300),

];
