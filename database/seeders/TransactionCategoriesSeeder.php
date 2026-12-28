<?php

namespace Database\Seeders;

use App\Models\TransactionCategory;
use Illuminate\Database\Seeder;

class TransactionCategoriesSeeder extends Seeder
{
    public function run(): void
    {
        // slug, name, type, treatment, statement_line, flags
        $rows = [
            ['room-rate',              'Room rental',                                'income',  'operating',        'rental',             ['is_system_locked' => true]],
            ['extras',                 'Extras & add-ons',                           'income',  'operating',        'extras',             []],
            ['parking-fee',            'Parking fees',                               'income',  'operating',        'parking',            []],
            ['pet-fee',                'Pet fees',                                   'income',  'management_only',  'pet_fees',           ['is_system_locked' => true]],
            ['forfeited-deposit',      'Forfeited deposit',                          'income',  'operating',        'forfeited_deposit',  ['is_system_locked' => true]],
            ['cleaning-laundry',       'Cleaning and Laundry Fees',                  'expense', 'operating',        'cleaning',           []],
            ['agent-commission',       'Agent commission',                           'expense', 'operating',        'agent',              []],
            ['ads-share',              'Ads Fee',                                    'expense', 'operating',        'ads',                []],
            ['guest-treats',           'Guest Treats & Welcome Amenities (Default)', 'expense', 'operating',        'treats',             []],
            ['prorated-dues',          'Prorated Assoc Dues',                        'expense', 'operating',        'dues',               ['is_system_locked' => true, 'owner_addback' => true]],
            ['internet',               'Internet Fee',                               'expense', 'operating',        'internet',           []],
            ['netflix',                'Netflix',                                    'expense', 'operating',        'misc',               []],
            ['electric',               'Electric Fee (SFELAPCO)',                    'expense', 'operating',        'electric',           ['requires_monthly_entry' => true]],
            ['water',                  'Water Bill',                                 'expense', 'operating',        'water',              ['requires_monthly_entry' => true]],
            ['misc',                   'Miscellaneous',                              'expense', 'operating',        'misc',               []],
            ['association-dues-owner', 'Association dues paid for the owner',        'expense', 'owner_settlement', 'owner_dues',         []],
            ['parking-dues-owner',     'Parking dues',                               'expense', 'owner_settlement', 'owner_parking_dues', []],
            ['owner-deduction',        'Other deduction',                            'expense', 'owner_settlement', 'owner_other',        []],
            ['owner-credit',           'Other credit',                               'income',  'owner_settlement', 'owner_other',        []],
            ['early-check-in',         'Early Check-In Fee',                         'income',  'operating',        'extras',             []],
            ['late-checkout',          'Late Check-Out Fee',                         'income',  'operating',        'extras',             []],
            ['extra-towels',           'Extra Towels',                               'income',  'management_only',  'km_extras',          []],
            ['extra-guest-kits',       'Extra Guest Kits',                           'income',  'management_only',  'km_extras',          []],
            ['extra-amenities',        'Extra Amenities',                            'income',  'management_only',  'km_extras',          []],
            ['birthday-setup',         'Birthday / Event Setup',                     'income',  'management_only',  'km_extras',          []],
            ['extra-towels-cost',      'Extra Towels (KM Cost)',                     'expense', 'management_only',  'km_extras_cost',     []],
            ['extra-guest-kits-cost',  'Extra Guest Kits (KM Cost)',                 'expense', 'management_only',  'km_extras_cost',     []],
            ['extra-amenities-cost',   'Extra Amenities (KM Cost)',                  'expense', 'management_only',  'km_extras_cost',     []],
            ['birthday-setup-cost',    'Birthday / Event Setup (KM Cost)',           'expense', 'management_only',  'km_extras_cost',     []],
        ];

        foreach ($rows as $i => [$slug, $name, $type, $treatment, $line, $flags]) {
            TransactionCategory::query()->firstOrCreate(['slug' => $slug], [
                'name' => $name,
                'type' => $type,
                'treatment' => $treatment,
                'statement_line' => $line,
                'sort_order' => ($i + 1) * 10,
            ] + $flags);
        }
    }
}