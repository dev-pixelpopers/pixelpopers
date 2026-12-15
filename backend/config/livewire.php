<?php

/*
 * Only the settings that differ from Livewire's defaults. Laravel merges this
 * with vendor/livewire/livewire/config/livewire.php at the top level, so the
 * whole `payload` group is repeated here.
 */

return [

    'payload' => [
        // The blog's rich editor stores content as nested JSON. A table is
        // table > row > cell > paragraph > text, which passes the default 10.
        'max_nesting_depth' => 30,
        // Long articles with tables and pictures can pass the default 1 MB.
        'max_size' => 4 * 1024 * 1024,
        'max_calls' => 50,
        'max_components' => 200,
    ],

];
