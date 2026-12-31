<?php

return [

    // Users pay the Pixelforge cost plus this percentage, rounded UP to a whole nanodollar.
    'markup_percent' => (int) env('BILLING_MARKUP_PERCENT', 25),

    // Credits are free to "buy", so these caps are what limits our own Pixelforge bill.
    'daily_generations_per_user' => (int) env('BILLING_DAILY_GENERATIONS_PER_USER', 20),
    'daily_generations_total' => (int) env('BILLING_DAILY_GENERATIONS_TOTAL', 100),

];
