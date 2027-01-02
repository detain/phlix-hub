<?php

declare(strict_types=1);

/**
 * Federation subsystem configuration.
 *
 * Optional env:
 *   HUB_FEDERATION_ENABLED — "false"/"0"/"no"/"off" closes the federation
 *                            subsystem at boot (default true: hub federation
 *                            was always-on before this setting existed).
 *   HUB_FEDERATION_ADMIN_DELEGATION_AUTO_CONSENT — opt out of the leaf-side
 *                            admin-delegation consent gate (default false: an
 *                            inbound grant is a pending request until a local
 *                            admin confirms it). See the resolver below.
 *
 * Load-bearing twin: `federation.enabled` in
 * {@see \Phlix\Hub\Hub\HubSettingsRepository::ALLOWED_KEYS} resolves this
 * file's `enabled` via getDefault(); HubSettingsAllowListTest rule 4 fails CI
 * if the key is renamed or removed. LIVE consumers: FederationController
 * mutators, FederationFrameHandler inbound dispatch, and
 * FederationPeerManager's outbound dial — all default to the boot flag here
 * when no override row / no pool.
 *
 * Note: turning federation off stops NEW dials, DATA frames and mutations.
 * The :8805 federation listener itself stays bound (its socket is created in
 * the pre-fork master; unbinding needs a process restart) and hub-to-hub TCP
 * connections are left open but silent — see the key's helpText.
 *
 * @package Phlix\Hub
 */

// NB: must NOT be written `filter_var(getenv(...) ?: 'true', ...)` — '0' is
// falsy in PHP, so `?: 'true'` would resurrect the default and make
// HUB_FEDERATION_ENABLED=0 impossible to express (same trap the metrics
// envBool in config/server.php documents). Explicit unset check instead.
$federationRaw = getenv('HUB_FEDERATION_ENABLED');
$federationEnabled = $federationRaw === false || $federationRaw === ''
    ? true
    : !in_array(strtolower(trim($federationRaw)), ['0', 'false', 'no', 'off'], true);

// S-tunnel-011: leaf-side CONSENT for inbound admin delegations.
//
// HUB_FEDERATION_ADMIN_DELEGATION_AUTO_CONSENT — opt OUT of the consent gate by
// setting it true; the shipped default is FALSE, which makes a master hub's
// `admin_delegation` grant land as a pending REQUEST that no local privilege row
// answers until an admin confirms it. The flag is read once at boot and is
// deliberately NOT a `hub_settings` twin: it is a posture about who may hand this
// hub admin rights, and an operator's answer should not be changeable over the
// same settings API a delegated admin can reach.
//
// Why the default is the restrictive side (the estate HUB_ENVBOOL idiom, and the
// inverse of `enabled` above): a federation peer that authenticates perfectly
// still cannot make this hub an admin-granting machine without a local yes, and
// an unset variable must never be the permissive answer.
$federationAutoConsentRaw = getenv('HUB_FEDERATION_ADMIN_DELEGATION_AUTO_CONSENT');
$federationAdminDelegationAutoConsent = $federationAutoConsentRaw !== false
    && $federationAutoConsentRaw !== ''
    && in_array(strtolower(trim($federationAutoConsentRaw)), ['1', 'true', 'yes', 'on'], true);

return [
    'enabled' => $federationEnabled,
    'admin_delegation_auto_consent' => $federationAdminDelegationAutoConsent,
];
