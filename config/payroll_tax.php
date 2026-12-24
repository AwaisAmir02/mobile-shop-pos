<?php

/*
 * Income tax on salary, by tax year (1 July to 30 June; tax year 2027 is
 * July 2026 to June 2027), from the First Schedule, Part I, Division I of
 * the Income Tax Ordinance 2001. Each band is [up to (null = no top),
 * fixed tax, percent of the income above the band below]. A surcharge is a
 * percent of the tax itself where the year's income is above its limit.
 *
 * Tax year 2027 was taken from three tax-guide sites that agree with each
 * other (qaaf.com.pk, truefiler.pk, taxcalcpk.com) and has not been checked
 * against the Finance Act 2026 itself: confirm it before relying on it.
 * Add the next year here when its Finance Act is passed; a year missing
 * from this table gets no automatic tax.
 */

return [
    'income_tax' => [
        2026 => [
            'label' => 'Tax year 2026 (July 2025 to June 2026), Finance Act 2025',
            'bands' => [
                [600000, 0, 0],
                [1200000, 0, 1],
                [2200000, 6000, 11],
                [3200000, 116000, 23],
                [4100000, 346000, 30],
                [null, 616000, 35],
            ],
            'surcharge' => ['above' => 10000000, 'percent' => 9],
        ],
        2027 => [
            'label' => 'Tax year 2027 (July 2026 to June 2027), Finance Act 2026',
            'bands' => [
                [600000, 0, 0],
                [1200000, 0, 1],
                [2200000, 6000, 11],
                [3200000, 116000, 20],
                [4100000, 316000, 25],
                [5600000, 541000, 29],
                [7000000, 976000, 32],
                [null, 1424000, 35],
            ],
            'surcharge' => null,
        ],
    ],
];
