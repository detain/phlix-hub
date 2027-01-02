-- migration: 080_federation_admin_delegation_consent
--
-- S-tunnel-011 (review phlix-hub-tunnel-011): the LEAF side of the federation
-- `admin_delegation` envelope used to be an unconditional privilege write. A
-- master that pushed {action: grant, user_id} over a verified channel had
-- FederationPeerManager stamp the row straight into
-- `federation_admin_delegations`, and that row IS an admin claim on this hub —
-- `isUserAdminOnPeer()` reads it. The R17-07 / tunnel-001 / tunnel-012 chain
-- hardened WHO may push and WHAT a push may name (frame shape, the
-- ceremony-bound channel identity, local user resolution, the LOCAL peer row id
-- stamped on every write), but every one of those guards validates the FRAME.
-- Nothing on the leaf ever asked the leaf.
--
-- This file is the storage half of that missing consent: an inbound grant
-- lands here as a REQUEST awaiting a local decision, and
-- `federation_admin_delegations` — the privilege-bearing table — is written
-- only when a local admin confirms. The nearest shipped shape is
-- `federation_incoming_share_offers` (028): a peer's proposal is a row in its
-- own table, not an effect.
--
-- WHY A SEPARATE TABLE AND NOT A `status` COLUMN ON THE DELEGATIONS: adding a
-- pending state to `federation_admin_delegations` would put the consent
-- question inside the privilege table, so EVERY reader of that table —
-- `isUserAdminOnPeer()` above all, which answers an authorization question and
-- today filters only on `revoked_at IS NULL` — becomes a site that can forget
-- the new state and hand out admin rights from an unconfirmed row. A request in
-- its own table cannot be mistaken for a privilege by a reader that was never
-- taught about it: the fail-safe direction is structural, not a discipline
-- every future query has to remember. 028's delegation rows keep meaning
-- exactly one thing.
--
-- WHY THERE IS NO `status` / `responded_at` / `responded_by` COLUMN HERE (the
-- offer table above has all three): a confirmed request and a live delegation
-- are the SAME FACT stored twice, and the second copy goes stale the moment the
-- master withdraws the grant — a row still reading 'confirmed' for a delegation
-- that no longer exists is a standing invitation to re-grant without asking. So
-- the decision IS the removal: confirming claims the row with an atomic
-- DELETE-by-id (its affected-row count is the single-winner signal when two
-- admins respond at once, the same race M-HUB-29 pinned for offers) and then
-- writes the privilege; rejecting claims it and writes nothing. Every row that
-- exists is therefore an unanswered ask — one fact, one home — and the
-- decision's durable record (who, when, and the privilege state before and
-- after) rides the `audit_logs` trail, which is what that table is for.
--
-- WHY THE UNIQUE KEY IS (peer_id, user_id): the master re-pushes its delegation
-- set on every ceremony (the convergence law `handleIncomingOffers()` documents
-- for shares). A re-push must refresh the ask, never stack a second one, and it
-- must not resurrect anything a local decision already consumed — which this
-- table cannot do by construction, since a decided ask has no row. `action`
-- rides in the payload because the master's latest word on a peer/user pair IS
-- the current request.
--
-- WHY BOTH IDENTITY COLUMNS CARRY ON DELETE CASCADE FKs: this is 063's law
-- (relay identity rows follow their anchor out of the database) applied to a
-- table new enough to carry the constraints at creation instead of backfilling
-- them behind an orphan sweep. A pending request names a local user and a local
-- peer row; if either anchor dies the request is about nothing, and confirming
-- it later must be impossible rather merely-unlikely.
-- `federation_admin_delegations` has carried its peer FK since 028 and its user
-- FK since 063 — a request that could outlive either would be the one hole left
-- in the family. Each referencing column also carries its own declared index:
-- InnoDB requires one leading with the FK column, and minting it implicitly
-- after the constraint name is the table-invisible shape phlix-hub-edge-039
-- retired.
--
-- WHY `action` IS AN ENUM OVER THE WIRE GRAMMAR: the frame's `action` field is
-- 'grant'|'revoke' (docs/websockets.md `:8805` DATA table) and a column that
-- cannot hold a hostile value is the cheaper guard. Only 'grant' rows are ever
-- recorded under today's asymmetry law — a peer WITHDRAWING a delegation is
-- never consent-gated, because gating the removal is what makes the gate the
-- attack — but the column states the grammar the envelope carries.

CREATE TABLE IF NOT EXISTS federation_admin_delegation_requests (
    id              CHAR(36) NOT NULL,
    peer_id         CHAR(36) NOT NULL,
    user_id         CHAR(36) NOT NULL,
    action          ENUM('grant', 'revoke') NOT NULL,
    requested_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    CONSTRAINT fk_federation_admin_delegation_requests_peer FOREIGN KEY (peer_id) REFERENCES federation_peers(id) ON DELETE CASCADE,
    CONSTRAINT fk_federation_admin_delegation_requests_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    UNIQUE KEY uq_federation_admin_delegation_requests_peer_user (peer_id, user_id),
    INDEX idx_federation_admin_delegation_requests_user (user_id),
    INDEX idx_federation_admin_delegation_requests_requested_at (requested_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
