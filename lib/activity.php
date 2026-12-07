<?php
declare(strict_types=1);

// Options: property_id, user_id, entity_type, entity_id, meta (array). Never put secrets in meta.
function log_activity(string $action, array $o = []): void
{
    $uid = array_key_exists('user_id', $o) ? $o['user_id'] : (current_user()['id'] ?? null);
    insert('activity_logs', [
        'property_id' => $o['property_id'] ?? null,
        'user_id' => $uid,
        'action' => $action,
        'entity_type' => $o['entity_type'] ?? null,
        'entity_id' => $o['entity_id'] ?? null,
        'meta' => !empty($o['meta']) ? e_json($o['meta']) : null,
        'ip' => client_ip() ?: null,
        'created_at' => now(),
    ]);
}
