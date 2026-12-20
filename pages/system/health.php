<?php
declare(strict_types=1);

// GET /_system/health, for an outside uptime monitor. Says only ok or problem; the details are on /admin/health.
try { $bad = (bool)array_filter(health_critical(), fn($c) => $c[1] === 'bad'); } catch (Throwable $e) { error_log('[tdd-booking] health: ' . $e->getMessage()); $bad = true; }
throw new Halt($bad ? 503 : 200, $bad ? "problem\n" : "ok\n", ['Content-Type' => 'text/plain; charset=utf-8']);
