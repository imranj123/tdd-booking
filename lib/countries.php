<?php
declare(strict_types=1);

// Countries for the guest form: name => dialling code. Sri Lanka first, then the most common guest countries, then A–Z.
const COUNTRIES = [
    'Sri Lanka' => '94', 'India' => '91', 'United Kingdom' => '44', 'Germany' => '49', 'Australia' => '61', 'China' => '86',
    'Russia' => '7', 'United States' => '1', 'France' => '33', 'Netherlands' => '31', 'Maldives' => '960', 'Japan' => '81',
    'Argentina' => '54', 'Austria' => '43', 'Bahrain' => '973', 'Bangladesh' => '880', 'Belgium' => '32', 'Brazil' => '55',
    'Canada' => '1', 'Czech Republic' => '420', 'Denmark' => '45', 'Egypt' => '20', 'Finland' => '358', 'Greece' => '30',
    'Hong Kong' => '852', 'Hungary' => '36', 'Indonesia' => '62', 'Iran' => '98', 'Ireland' => '353', 'Israel' => '972',
    'Italy' => '39', 'Kazakhstan' => '7', 'Kuwait' => '965', 'Malaysia' => '60', 'Mexico' => '52', 'Nepal' => '977',
    'New Zealand' => '64', 'Norway' => '47', 'Oman' => '968', 'Pakistan' => '92', 'Philippines' => '63', 'Poland' => '48',
    'Portugal' => '351', 'Qatar' => '974', 'Romania' => '40', 'Saudi Arabia' => '966', 'Singapore' => '65', 'South Africa' => '27',
    'South Korea' => '82', 'Spain' => '34', 'Sweden' => '46', 'Switzerland' => '41', 'Taiwan' => '886', 'Thailand' => '66',
    'Turkey' => '90', 'Ukraine' => '380', 'United Arab Emirates' => '971', 'Vietnam' => '84', 'Other' => '',
];
