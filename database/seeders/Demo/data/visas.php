<?php

/*
 * What the demo agencies' visa services share: how long each country usually
 * takes, how long the visa lasts, and the papers a Filipino traveller brings.
 * Each agency's own file picks ten and sets its fee. Sample data: an
 * embassy's current rules always win.
 */

$common = ['Passport valid for at least six months, with two blank pages', 'Completed application form', 'Recent passport-size photo'];
$funds = ['Bank certificate and three months of bank statements', 'Certificate of employment, or business registration papers'];

return [
    'japan' => [
        'country' => 'Japan',
        'description' => 'Help with a single-entry tourist visa for Japan, from the checklist to the day your passport comes back. We review your papers, fill in the form with you, arrange your day-by-day itinerary and hand everything to an accredited agency.',
        'processing' => [5, 10], 'validity' => 90,
        'requirements' => [...$common, 'PSA birth certificate', ...$funds, 'Daily schedule in Japan'],
    ],
    'south-korea' => [
        'country' => 'South Korea',
        'description' => 'Help with a short-stay tourist visa for South Korea. We check that your papers agree with one another, prepare the application form and book your submission through a designated agency.',
        'processing' => [10, 20], 'validity' => 90,
        'requirements' => [...$common, ...$funds, 'Latest income tax return', 'Travel itinerary'],
    ],
    'china' => [
        'country' => 'China',
        'description' => 'Help with a tourist (L) visa for mainland China. We complete the online form, book the visa centre appointment and prepare you for fingerprinting.',
        'processing' => [7, 12], 'validity' => 90,
        'requirements' => [...$common, ...$funds, 'Hotel booking or invitation letter', 'Return flight booking'],
    ],
    'schengen' => [
        'country' => 'the Schengen area',
        'description' => 'Help with a short-stay visa for one trip through the Schengen countries. We tell you which embassy to apply to, book your appointment, arrange the required travel insurance and write a clear cover letter with you.',
        'processing' => [15, 45], 'validity' => 90,
        'requirements' => [...$common, ...$funds, 'Travel insurance covering at least EUR 30,000', 'Hotel and flight bookings for the whole trip', 'Cover letter'],
    ],
    'uk' => [
        'country' => 'the United Kingdom',
        'description' => 'Help with a Standard Visitor visa for the United Kingdom. We complete the online application with you, organise your documents for upload and book your biometrics appointment.',
        'processing' => [15, 30], 'validity' => 180,
        'requirements' => ['Passport valid for the whole trip, with a blank page', 'Completed online application', ...$funds, 'Travel plan and accommodation details'],
    ],
    'usa' => [
        'country' => 'the United States',
        'description' => 'Help with a B1/B2 visitor visa for the United States. We complete the DS-160 with you, book the embassy interview and hold a practice interview so you know what to expect. The wait for an interview date is set by the embassy.',
        'processing' => [30, 90], 'validity' => 3650,
        'requirements' => ['Passport valid for at least six months beyond the stay', 'DS-160 confirmation page', 'US visa photo, 2 by 2 inches', ...$funds, 'Interview appointment letter'],
    ],
    'canada' => [
        'country' => 'Canada',
        'description' => 'Help with a visitor visa for Canada. We open your online application, prepare the family and travel history forms and book your biometrics appointment.',
        'processing' => [20, 60], 'validity' => 1825,
        'requirements' => ['Passport valid for the whole trip', 'Completed online application', 'Digital photo', ...$funds, 'Family information form', 'Travel history'],
    ],
    'australia' => [
        'country' => 'Australia',
        'description' => 'Help with an Australian Visitor visa (subclass 600). Everything is filed online: we set up your account, upload your papers in the right order and answer any follow-up the case officer sends.',
        'processing' => [15, 35], 'validity' => 365,
        'requirements' => ['Passport valid for at least six months', 'Completed online application', 'PSA birth certificate', ...$funds, 'Travel plan'],
    ],
    'new-zealand' => [
        'country' => 'New Zealand',
        'description' => 'Help with a visitor visa for New Zealand. We complete the online form, check your proof of funds and prepare a simple itinerary that supports your application.',
        'processing' => [20, 40], 'validity' => 270,
        'requirements' => ['Passport valid for at least three months after the trip', 'Completed online application', 'Digital photo', ...$funds, 'Return or onward ticket'],
    ],
    'india' => [
        'country' => 'India',
        'description' => 'Help with an e-Tourist visa for India. The whole application is online: we fill it in, size your photo and passport scan correctly and send you the approval to print.',
        'processing' => [3, 7], 'validity' => 30,
        'requirements' => ['Passport valid for at least six months, with two blank pages', 'Clear scan of the passport information page', 'Square digital photo on a white background', 'Return or onward ticket'],
    ],
    'uae' => [
        'country' => 'the United Arab Emirates',
        'description' => 'Help with a 30-day tourist visa for Dubai and the rest of the Emirates. We file through a licensed sponsor and send the e-visa to your email.',
        'processing' => [3, 7], 'validity' => 60,
        'requirements' => ['Passport valid for at least six months', 'Clear scan of the passport information page', 'Digital photo on a white background', 'Return flight booking', 'Hotel booking'],
    ],
    'turkey' => [
        'country' => 'Türkiye',
        'description' => 'Help with a tourist visa for Türkiye. We check whether you qualify for the e-visa, and prepare the full application when you need one from the consulate.',
        'processing' => [5, 20], 'validity' => 180,
        'requirements' => [...$common, ...$funds, 'Hotel booking', 'Return flight booking'],
    ],
    'egypt' => [
        'country' => 'Egypt',
        'description' => 'Help with a single-entry tourist visa for Egypt. We prepare the form, line up your hotel and flight bookings and follow the application until it is released.',
        'processing' => [10, 25], 'validity' => 90,
        'requirements' => [...$common, ...$funds, 'Hotel booking', 'Return flight booking'],
    ],
];
