<?php
/* What an order costs, with sales tax for its address, for the payment step: JSON with
   the same choices as book.php. Nothing is saved. */
require __DIR__ . '/../app/api.php';

need_post();
if (rate_limited('quote', 60, 600)) fail('Too many requests. Wait a minute and try again.', 429);
json_out(['ok' => true, 'quote' => checkout_quote(body_json())]);
