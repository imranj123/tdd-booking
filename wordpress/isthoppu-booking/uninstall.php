<?php
// Removes the plugin's one saved setting when it is deleted from Plugins.
defined('WP_UNINSTALL_PLUGIN') || exit;
delete_option('isthoppu_booking');
