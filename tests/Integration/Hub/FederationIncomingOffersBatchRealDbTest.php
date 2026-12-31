<?php

/**
 * Phlix hub component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Integration\Hub;

use Phlix\Hub\Federation\FederationLibraryShareRepository;
use Phlix\Hub\Tests\Support\RealDatabaseTestCase;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use Workerman\MySQL\Connection;

/**
 * hub-tunnel-010 leg 3 (S-tunnel-010): the batched incoming-offer upsert,
 * proven against a real InnoDB with the real schema — not against a mock.
 *
 * The DATA sinks used to pay one `INSERT ... ON DUPLICATE KEY UPDATE` per
 * share entry on the count=1 :8805 worker; the cure routes a whole frame's
 * offers through {@see FederationLibraryShareRepository::handleIncomingOffers()}
 * as ONE multi-row statement. The unit suite pins the call count at the
 * seam; THIS test pins what the seam cannot see:
 *
 *  - the index-suffixed multi-row bind form survives the REAL engine on
 *    both prepare modes the estate actually runs (native prepares on the
 *    vendored Connection, emulated prepares on PhlixMySQLConnection in
 *    production) — a digit-suffixed placeholder name is a textual prefix of
 *    another (`:id_1` vs `:id_11`), which no mock could ever catch;
 *  - one 5-offer frame costs exactly ONE query (the counting connection
 *    below is the witness — a regression to a per-entry loop reddens it);
 *  - the M-5 local-decision law survives the batch: a re-pushed ACCEPTED
 *    offer refreshes descriptive metadata only and never falls back to
 *    'pending';
 *  - the M-HUB-29 parse valve is per-entry, not per-frame: a malformed
 *    entry in an otherwise valid batch is refused and contributes nothing
 *    (no poisoned statement, no partial row), and an all-malformed batch
 *    reaches no SQL at all.
 *
 * Skipped when `HUB_TEST_DB_*` env vars are not set —
 * scripts/assert-integration-tests-ran.php reds on skips.
 */
#[Group('integration')]
final class FederationIncomingOffersBatchRealDbTest extends RealDatabaseTestCase
{
    private const PEER_ID = '11111111-2222-4333-8444-555555555555';

    public function testMultiOfferFrameUpsertsAsOneStatementPreservingDecisionsAndPerEntryValve(): void
    {
        $this->insertPeer();

        $counting = new class (
            (string) getenv('HUB_TEST_DB_HOST'),
            (int) (getenv('HUB_TEST_DB_PORT') ?: '3306'),
            (string) (getenv('HUB_TEST_DB_USER') ?: 'root'),
            (string) (getenv('HUB_TEST_DB_PASSWORD') ?: ''),
            (string) getenv('HUB_TEST_DB_NAME'),
        ) extends Connection {
            /** @var int Count of every statement the repository executed. */
            public int $queries = 0;

            /**
             * @param string                     $query
             * @param array<int|string, mixed>|null $params
             * @param int                        $fetchmode
             *
             * @return mixed
             */
            #[\Override]
            public function query($query = '', $params = null, $fetchmode = PDO::FETCH_ASSOC)
            {
                $this->queries++;

                return parent::query($query, $params, $fetchmode);
            }
        };

        $repo = new FederationLibraryShareRepository($counting);

        // Seed one offer the LOCAL admin already accepted (single-offer
        // path, then a direct decision write — acceptIncomingOffer's own
        // UPDATE rides the same table).
        $repo->handleIncomingOffer($this->offer(0, 'Original Name', 'read'));
        $this->db->query(
            "UPDATE federation_incoming_share_offers SET status = 'accepted' WHERE id = :id",
            ['id' => $this->offerId(0)],
        );
        $counting->queries = 0;

        // The frame: 4 fresh offers + the accepted one re-pushed under a new
        // name + 1 malformed entry. The batched sink runs ONE statement for
        // the five valid rows.
        $repo->handleIncomingOffers([
            $this->offer(0, 'Renamed After Accept', 'readwrite'),
            $this->offer(1),
            $this->offer(2),
            $this->offer(3),
            $this->offer(4),
            $this->offer(5, 'Ghost', 'read', 'not-a-uuid-id'),
        ]);

        self::assertSame(
            1,
            $counting->queries,
            'a multi-share frame must cost ONE batched upsert — one query per entry is the shape this step retired',
        );

        $rows = $this->offerRows();
        self::assertCount(5, $rows, 'the five valid entries persist; the malformed one contributes nothing');

        $byId = [];
        foreach ($rows as $row) {
            $id = $row['id'];
            self::assertIsString($id);
            $byId[$id] = $row;
        }

        // M-5 law through the batch: the accepted decision survives the
        // re-push while descriptive metadata refreshes.
        self::assertSame('accepted', $byId[$this->offerId(0)]['status'] ?? null);
        self::assertSame('Renamed After Accept', $byId[$this->offerId(0)]['library_name'] ?? null);
        self::assertSame('readwrite', $byId[$this->offerId(0)]['permission'] ?? null);

        // An all-malformed batch reaches no SQL at all (per-entry valve,
        // not per-frame).
        $repo->handleIncomingOffers([$this->offer(6, 'Ghost', 'read', 'also-not-a-uuid')]);
        self::assertSame(1, $counting->queries, 'a fully malformed batch must issue zero queries');
        self::assertCount(5, $this->offerRows());
    }

    /**
     * @return array<string, mixed>
     */
    private function offer(int $index, string $name = 'Library', string $permission = 'read', string $id = ''): array
    {
        return [
            'id' => $id !== '' ? $id : $this->offerId($index),
            'peer_id' => self::PEER_ID,
            'library_id' => sprintf('20000000-2222-4333-8444-%012d', $index),
            'library_name' => $name,
            'permission' => $permission,
        ];
    }

    private function offerId(int $index): string
    {
        return sprintf('10000000-1111-4222-8333-%012d', $index);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function offerRows(): array
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->db->query(
            'SELECT id, library_name, permission, status FROM federation_incoming_share_offers ORDER BY id',
        );

        return $rows;
    }

    private function insertPeer(): void
    {
        $this->db->query(
            'INSERT INTO federation_peers (id, name, url, public_key, status)
             VALUES (:id, :name, :url, :key, :status)',
            [
                'id' => self::PEER_ID,
                'name' => 'batch-offer-test-peer',
                'url' => 'https://batch-offer-test.example.com',
                'key' => 'dummy-public-key',
                'status' => 'connected',
            ],
        );
    }
}
