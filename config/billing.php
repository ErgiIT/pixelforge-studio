<?php

return [

    // Users pay the Pixelforge cost plus this percentage, rounded UP to a whole nanodollar.
    'markup_percent' => (int) env('BILLING_MARKUP_PERCENT', 25),

];
