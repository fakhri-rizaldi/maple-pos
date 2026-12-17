<?php

// Card texts per template; App\Services\Insights\Cards fills the placeholders from the card's payload.
return [
    'opportunity' => [
        'title' => ':attach_pct% of :menu_a orders also take :menu_b',
        'body' => 'Counted over :orders_a orders with :menu_a in the last :days days. Together they cost :price_together. Offering them as a bundle can sell more :menu_b.',
    ],
    'warning' => [
        'title' => ':ingredient runs out :when',
        'body' => 'About :daily_usage :unit a day is expected to be used and :stock :unit is left. Order it :order_by at the latest.',
    ],
    'warning_out' => [
        'title' => ':ingredient is :when',
        'body' => 'About :daily_usage :unit a day is expected to be used and none is left. Order it :order_by at the latest.',
    ],
    'risk_cost' => [
        'title' => 'Margin on :menu fell from :margin_before_pct% to :margin_after_pct%',
        'body' => ':cause costs :cause_pct% more than :days days ago, so a portion now costs :cost_after instead of :cost_before. Look at the price (:price_after) or the recipe.',
    ],
    'risk_price' => [
        'title' => 'Margin on :menu fell from :margin_before_pct% to :margin_after_pct%',
        'body' => 'The price went from :price_before to :price_after in the last :days days, while a portion costs :cost_after. Check that the lower price is still worth it.',
    ],
    'busiest' => [
        'title' => ':day looks like the busiest day',
        'body' => 'Net sales of about :forecast are expected, :above_pct% above the average day of the coming week.',
    ],
    'above' => [
        'title' => 'Sales were :diff_pct% above the forecast',
        'body' => 'The last 7 days brought :actual where :forecast was expected. Check stock and staff if this goes on.',
    ],
    'below' => [
        'title' => 'Sales were :diff_pct% below the forecast',
        'body' => 'The last 7 days brought :actual where :forecast was expected. See which days fell behind.',
    ],
];
