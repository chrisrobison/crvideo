<?php
// Managed storage (Cloudflare R2) plans. Provisional prices; billed monthly
// through Square, separately from the broadcasting plan.
return [
    'storage_100' => ['label' => '100 GB', 'price_usd' => 5,  'bytes' => 100 * 1000 ** 3],
    'storage_500' => ['label' => '500 GB', 'price_usd' => 19, 'bytes' => 500 * 1000 ** 3],
    'storage_1000' => ['label' => '1 TB',  'price_usd' => 35, 'bytes' => 1000 ** 4],
];
