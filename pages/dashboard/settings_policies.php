<?php
declare(strict_types=1);

property_settings_form('Stay & policies', array_merge(['check_in_time', 'check_out_time'], PROPERTY_GROUPS['policies']), '/dashboard/settings/policies',
    'Check-in times, taxes, what guests pay when they book, and your cancellation policy.');
