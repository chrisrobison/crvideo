<?php
// Central plan configuration (provisional prices and limits). Read through
// Orgs::plan(); never hardcode a limit anywhere else.
return [
    'personal'     => ['label' => 'Personal',     'price_usd' => 0,   'channels' => 1,  'members' => 1,  'public_eligible' => false, 'ai_writer' => false, 'imports_per_day' => 3, 'announcements_per_month' => 0, 'analytics' => 'none'],
    'independent'  => ['label' => 'Independent',  'price_usd' => 49,  'channels' => 1,  'members' => 2,  'public_eligible' => true, 'ai_writer' => true, 'imports_per_day' => 20, 'announcements_per_month' => 100, 'analytics' => 'basic'],
    'professional' => ['label' => 'Professional', 'price_usd' => 149, 'channels' => 5,  'members' => 10, 'public_eligible' => true, 'ai_writer' => true, 'imports_per_day' => 50, 'announcements_per_month' => 500, 'analytics' => 'advanced'],
    'network'      => ['label' => 'Network',      'price_usd' => 499, 'channels' => 20, 'members' => 50, 'public_eligible' => true, 'ai_writer' => true, 'imports_per_day' => 200, 'announcements_per_month' => 2000, 'analytics' => 'advanced'],
];
