<?php
declare(strict_types=1);

// Seeds are idempotent: they skip anything that already exists.
// Passwords are generated and returned so the caller can print them once. They are never stored in plain text.

function seed_amenities(): void
{
    // Same list as migrations/019_inventory.sql (tests truncate tables, so they re-seed from here).
    $list = [
        ['Air conditioning', 'ac', 'room', 1],
        ['Ceiling fan', 'fan', 'room', 2],
        ['Wi-Fi', 'wifi', 'room', 3],
        ['TV', 'tv', 'room', 4],
        ['Mini fridge', 'fridge', 'room', 5],
        ['Tea & coffee', 'coffee', 'room', 6],
        ['Work desk', 'desk', 'room', 7],
        ['In-room safe', 'safe', 'room', 8],
        ['Wardrobe', 'wardrobe', 'room', 9],
        ['Balcony', 'balcony', 'room', 10],
        ['Mosquito net', 'net', 'room', 11],
        ['Private bathroom', 'bath', 'bathroom', 20],
        ['Hot water', 'water', 'bathroom', 21],
        ['Bathtub', 'tub', 'bathroom', 22],
        ['Rain shower', 'shower', 'bathroom', 23],
        ['Toiletries', 'toiletries', 'bathroom', 24],
        ['Hair dryer', 'dryer', 'bathroom', 25],
        ['Mountain view', 'mountain', 'view', 30],
        ['Garden view', 'garden', 'view', 31],
        ['Pool view', 'pool', 'view', 32],
        ['Sea view', 'sea', 'view', 33],
        ['Tea estate view', 'leaf', 'view', 34],
        ['Swimming pool', 'pool', 'property', 40],
        ['Breakfast available', 'breakfast', 'property', 41],
        ['Breakfast included', 'breakfast', 'property', 42],
        ['Free parking', 'parking', 'property', 43],
        ['Kitchen', 'kitchen', 'property', 44],
        ['Restaurant', 'restaurant', 'property', 45],
        ['Room service', 'bell', 'property', 46],
        ['Laundry', 'laundry', 'property', 47],
        ['Airport transfer', 'car', 'property', 48],
        ['BBQ area', 'bbq', 'property', 49],
        ['Garden', 'garden', 'property', 50],
        ['Backup generator', 'power', 'property', 51],
    ];
    foreach ($list as [$name, $icon, $cat, $order]) {
        q('INSERT INTO amenities (name, icon, category, sort_order, created_at) VALUES (?, ?, ?, ?, NOW())
           ON DUPLICATE KEY UPDATE icon = VALUES(icon), category = VALUES(category), sort_order = VALUES(sort_order)', [$name, $icon, $cat, $order]);
    }
}

// Returns the generated password, or null if a super admin with that email already exists.
function seed_super_admin(string $email, string $name = 'Admin'): ?string
{
    $email = mb_strtolower(trim($email));
    $u = row('SELECT * FROM users WHERE email = ?', [$email]);
    if ($u && $u['is_super_admin']) return null;
    $pass = generate_password();
    if ($u) {
        q('UPDATE users SET is_super_admin = 1, password_hash = ? WHERE id = ?', [password_hash($pass, PASSWORD_DEFAULT), $u['id']]);
    } else {
        insert('users', ['name' => $name, 'email' => $email, 'password_hash' => password_hash($pass, PASSWORD_DEFAULT), 'is_super_admin' => 1, 'created_at' => now(), 'updated_at' => now()]);
    }
    return $pass;
}

// Demo property "Serendib Hills Villa". Returns ['owner_email', 'password'] or null if it already exists.
// $o replaces property fields (lib/demo.php uses it for the public demo).
function seed_demo_property(string $ownerEmail = 'demo@thedifferencedigital.com', array $o = []): ?array
{
    if (val('SELECT id FROM properties WHERE slug = ?', [$o['slug'] ?? 'serendib-hills'])) return null;
    seed_amenities();
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $pid = insert('properties', $o + [
            'name' => 'Serendib Hills Villa', 'slug' => 'serendib-hills', 'code' => 'SHV', 'type' => 'villa', 'status' => 'active',
            'email' => 'stay@serendibhills.example', 'phone' => '+94 77 123 4567', 'whatsapp' => '+94 77 123 4567',
            'address' => 'Passara Road', 'city' => 'Ella', 'district' => 'Badulla', 'country' => 'Sri Lanka',
            'latitude' => '6.8667000', 'longitude' => '81.0466000',
            'description' => 'A quiet hillside villa above Ella with views of Little Adam\'s Peak and the Ella Gap. Demo property for testing.',
            'check_in_time' => '14:00:00', 'check_out_time' => '11:00:00', 'currency' => 'LKR', 'timezone' => 'Asia/Colombo',
            'primary_color' => '#1F4D3A', 'secondary_color' => '#C9A227',
            'vat_percent' => '18.00', 'service_charge_percent' => '10.00', 'deposit_type' => 'percent', 'deposit_percent' => '30.00',
            'cancellation_policy' => "Free cancellation until 14 days before arrival.\nCancellations within 14 days of arrival: 50% of the booking total is charged.\nCancellations within 3 days of arrival, and no-shows: non-refundable.",
            'terms' => "Check-in from 14:00, check-out by 11:00.\nA 30% deposit confirms the booking. The balance is paid on arrival.\nPrices include 18% VAT and 10% service charge.",
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $pass = null;
        $owner = row('SELECT * FROM users WHERE email = ?', [$ownerEmail]);
        if (!$owner) {
            $pass = generate_password();
            $oid = insert('users', ['name' => 'Demo Owner', 'email' => $ownerEmail, 'password_hash' => password_hash($pass, PASSWORD_DEFAULT), 'created_at' => now(), 'updated_at' => now()]);
        } else {
            $oid = (int)$owner['id'];
        }
        insert('property_users', ['property_id' => $pid, 'user_id' => $oid, 'role' => 'owner', 'created_at' => now()]);

        $amen = array_column(rows('SELECT id, name FROM amenities'), 'id', 'name');
        $types = [
            ['Garden Room', 'garden-room', 2, 1, 3, '1 queen bed', '28', '18000.00', ['Garden Room 1', 'Garden Room 2'],
                ['Wi-Fi', 'Hot water', 'Private bathroom', 'Garden view', 'Tea & coffee']],
            ['Hill View Suite', 'hill-view-suite', 2, 2, 4, '1 king bed + 1 sofa bed', '42', '28000.00', ['Hill View Suite 1', 'Hill View Suite 2'],
                ['Wi-Fi', 'Air conditioning', 'Hot water', 'Private bathroom', 'Balcony', 'Mountain view', 'Mini fridge', 'Tea & coffee']],
            ['Entire Villa', 'entire-villa', 8, 4, 8, '3 bedrooms (2 king, 1 queen) + sofa beds', null, '85000.00', ['Entire Villa'],
                ['Wi-Fi', 'Air conditioning', 'Hot water', 'Balcony', 'Mountain view', 'Kitchen', 'Free parking', 'Breakfast included']],
        ];
        foreach ($types as $i => [$name, $slug, $adults, $kids, $occ, $beds, $size, $rate, $units, $ams]) {
            $rt = insert('room_types', [
                'property_id' => $pid, 'name' => $name, 'slug' => $slug, 'description' => null,
                'max_adults' => $adults, 'max_children' => $kids, 'max_occupancy' => $occ, 'bed_config' => $beds,
                'size_sqm' => $size, 'base_rate' => $rate, 'base_occupancy' => $slug === 'entire-villa' ? 6 : 2, 'includes_all_rooms' => $slug === 'entire-villa' ? 1 : 0, 'sort_order' => $i, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now(),
            ]);
            foreach ($units as $u) insert('units', ['property_id' => $pid, 'room_type_id' => $rt, 'name' => $u, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
            foreach ($ams as $a) if (isset($amen[$a])) insert('room_type_amenities', ['property_id' => $pid, 'room_type_id' => $rt, 'amenity_id' => $amen[$a]]);
            foreach (demo_seasons((float)$rate) as $s) insert('rate_seasons', ['property_id' => $pid, 'room_type_id' => $rt] + $s + ['created_at' => now(), 'updated_at' => now()]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return ['owner_email' => $ownerEmail, 'password' => $pass];
}

// High season 15 Dec – 15 Apr (+30%, min 2 nights); low season the rest of the year (base rate).
// Covers from 16 Apr this year to 15 Apr two years ahead.
function demo_seasons(float $base): array
{
    $y = (int)date('Y');
    if (date('m-d') <= '04-15') $y--;
    $high = number_format(round($base * 1.3, 2), 2, '.', '');
    $low = number_format($base, 2, '.', '');
    $out = [];
    for ($i = 0; $i < 2; $i++) {
        $yy = $y + $i;
        $out[] = ['name' => 'Low season', 'start_date' => "$yy-04-16", 'end_date' => "$yy-12-14", 'nightly_rate' => $low, 'min_nights' => 1];
        $out[] = ['name' => 'High season', 'start_date' => "$yy-12-15", 'end_date' => ($yy + 1) . '-04-15', 'nightly_rate' => $high, 'min_nights' => 2];
    }
    return $out;
}
