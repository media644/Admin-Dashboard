<?php
/* Services, packages, add ons, prices, areas and payment options for the booking form. */
require __DIR__ . '/../app/api.php';

json_out(['ok' => true] + catalog());
