<?php
declare(strict_types=1);

// POST /_system/ical-sync with X-System-Key (same as bin/ical_sync.php). Imports every OTA calendar not read in the last 15 minutes.
[$n, $failed] = ical_sync_due();
throw new Halt(200, "iCal: $n calendars checked, $failed failed\n", ['Content-Type' => 'text/plain; charset=utf-8']);
