<?php

declare(strict_types=1);

// Operator seam for the file-logging surface (review hub Major 40).
// The whole logging config used to be welded: primary channel hardcoded at
// 'debug', every path anchored to <install>/.logs, zero env reads. A busy
// hub at debug then grows one very large file per day — Monolog's
// RotatingFileHandler caps by DAY COUNT, never by bytes — and 30 days of
// that can dominate the disk holding the install root.
//
// S-hub-once-06 closes BOTH halves of that hazard, mirroring the phlix-server
// posture: every disk handler below is a 'size_rotating' handler with a hard
// BYTE ceiling (src/Common/Logger/SizeRotatingFileHandler.php), so each
// channel's worst-case footprint is (max_files + 1) * max_file_size_mb:
//
//     file 240 MB + error 88 MB + hub 64 MB + relay 64 MB + audit 60 MB
//     = ~516 MB total under .logs, regardless of workload loudness.
//
// Routing is now gated per handler too: audit records land ONLY in the audit
// and error sinks (review 035), never in the general app/hub/relay files;
// the error handler is deliberately untagged so every channel's error+ floor
// reaches it. HUB_LOG_LEVEL remains the one verbosity knob and now floors
// every level-driven handler, hub/relay/audit included.
$envStr = static fn (string $k, string $d): string => ($v = getenv($k)) !== false && $v !== '' ? $v : $d;

// Default keeps <install>/.logs: the shipped systemd unit lists exactly
// that path in ReadWritePaths (scripts/install.sh), so changing the default
// would break managed installs. HUB_LOG_DIR relocates all five channels.
$logDir = rtrim($envStr('HUB_LOG_DIR', __DIR__ . '/../.logs'), '/');

// Primary-channel verbosity. Default is 'info' (the old hardcoded 'debug'
// was the hazard this seam exists to close); operators who want everything
// back set HUB_LOG_LEVEL=debug. Invalid names fail loud at boot — the same
// parse-at-the-boundary doctrine as every other config file here.
$logLevel = strtolower(trim($envStr('HUB_LOG_LEVEL', 'info')));
$allowedLevels = ['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'];
if (!in_array($logLevel, $allowedLevels, true)) {
    throw new RuntimeException(
        "Invalid HUB_LOG_LEVEL '{$logLevel}': expected one of " . implode(', ', $allowedLevels) . '.',
    );
}

return [
    'default' => 'file',
    // NB: there is deliberately NO top-level 'level' / 'audit_enabled' key.
    // StructuredLogger reads the PER-HANDLER 'level' below (see
    // src/Common/Logger/StructuredLogger.php) — a top-level key would be
    // read by nothing. Do not re-add one to make a settings key resolve.
    'processors' => [
        // Config-gated stamps, server-twin shape: request_id carries the
        // inbound X-Request-Id header (Workerman publishes request headers
        // into $_SERVER per request) or a fresh per-record id; user_id is
        // the session-shaped stamp (null on today's session-less hub —
        // honestly gated, see the StructuredLogger docblock parity note).
        'request_id' => true,
        'user_id' => true,
    ],
    'handlers' => [
        'file' => [
            'type' => 'size_rotating',
            'path' => $logDir . '/app.log',
            'max_files' => 14,
            'max_file_size_mb' => 16,
            'level' => $logLevel,
            // Every operational channel except audit — audit records belong
            // in the audit/error sinks only (routing law above). hub/relay
            // keep their dedicated files as well as landing here.
            'channels' => ['application', 'http', 'websocket', 'database', 'auth', 'hub', 'relay'],
        ],
        'error' => [
            'type' => 'size_rotating',
            'path' => $logDir . '/error.log',
            'max_files' => 10,
            'max_file_size_mb' => 8,
            'level' => 'error',
            // Untagged on purpose: the error floor is every channel's second
            // sink, audit included.
        ],
        // Hub directory operations: server claims, heartbeats, listings.
        'hub' => [
            'type' => 'size_rotating',
            'path' => $logDir . '/hub.log',
            'max_files' => 7,
            'max_file_size_mb' => 8,
            'level' => 'info',
            'channels' => ['hub'],
        ],
        // Relay/tunnel subsystem.
        'relay' => [
            'type' => 'size_rotating',
            'path' => $logDir . '/relay.log',
            'max_files' => 7,
            'max_file_size_mb' => 8,
            'level' => 'info',
            'channels' => ['relay'],
        ],
        // Audit/security events: signup, login, logout, permission denied.
        'audit' => [
            'type' => 'size_rotating',
            'path' => $logDir . '/audit.log',
            'max_files' => 14,
            'max_file_size_mb' => 4,
            'level' => 'info',
            'channels' => ['audit'],
        ],
    ],
];
