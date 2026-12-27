<?php
// Central plan configuration (provisional prices and limits). Read through
// Orgs::plan(); never hardcode a limit anywhere else.
return [
    'personal'     => ['label' => 'Personal',     'price_usd' => 0,   'channels' => 1,  'members' => 1,  'public_eligible' => false],
    'independent'  => ['label' => 'Independent',  'price_usd' => 49,  'channels' => 1,  'members' => 2,  'public_eligible' => true],
    'professional' => ['label' => 'Professional', 'price_usd' => 149, 'channels' => 5,  'members' => 10, 'public_eligible' => true],
    'network'      => ['label' => 'Network',      'price_usd' => 499, 'channels' => 20, 'members' => 50, 'public_eligible' => true],
];
