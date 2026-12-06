<?php

return [
    /*
    |--------------------------------------------------------------------------
    | View Storage Paths
    |--------------------------------------------------------------------------
    |
    | Most templates are stored in the resources/views directory. These paths
    | are searched when the framework loads a view.
    |
    */

    'paths' => [
        resource_path('views'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Compiled View Path
    |--------------------------------------------------------------------------
    |
    | Blade stores compiled templates in this directory. Do not use realpath()
    | here: on a fresh extraction the directory may not exist yet, and
    | realpath() would return false, causing Laravel to throw
    | "Please provide a valid cache path" during application boot.
    |
    */

    'compiled' => env('VIEW_COMPILED_PATH') ?: storage_path('framework/views'),
];
