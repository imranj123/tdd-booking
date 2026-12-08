<?php
declare(strict_types=1);

$what = [
    '/dashboard/bookings' => ['Bookings', 'See every booking, take manual bookings and update guest details.'],
    '/dashboard/calendar' => ['Calendar', 'A month view of every room, with owner blocks and maintenance.'],
    '/dashboard/rooms' => ['Rooms', 'Room types, units, photos and amenities.'],
    '/dashboard/rates' => ['Rates', 'Seasons, weekend rates and minimum stays.'],
][request_path()];

layout_start($what[0], ['zone' => 'dashboard']);
page_head($what[0]);
?>
<div class="card empty soon-card">
  <span class="pill">Coming soon</span>
  <h2><?= h($what[0]) ?> is on its way</h2>
  <p class="muted"><?= h($what[1]) ?></p>
</div>
<?php layout_end();
