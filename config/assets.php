<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Public asset origin
    |--------------------------------------------------------------------------
    |
    | Prefix written into room options for /assets/* files. The process that
    | loads those files must be able to reach this origin.
    |
    */
    'public_origin' => env(
        'PUBLIC_ASSET_ORIGIN',
        'https://dead4w.github.io/kriegsspiel_frontend/public'
    ),

];
