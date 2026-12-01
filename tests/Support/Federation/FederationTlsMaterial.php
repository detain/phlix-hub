<?php

/**
 * Throwaway TLS material + child-side port claiming for the real-TLS
 * federation/relay dial E2Es (tests/Unit/Federation/FederationMasterTlsDialTest.php,
 * tests/Unit/Relay/RelayWorkerTlsHandshakeE2ETest.php).
 *
 * Everything is generated IN-PROCESS with ext-openssl — no openssl CLI
 * dependency, no committed key files, nothing that outlives the test tmp dir.
 * The shapes mirror the venue-proven pattern from tests/Support/Alexa/:
 * a CA, a leaf server cert signed by it (SAN DNS:localhost + loopback IPs so
 * peer-name verification genuinely exercises the SAN path for either dial
 * shape — the E2E positive leg dials the literal 127.0.0.1 because
 * AsyncTcpConnection's async connect uses only the FIRST getaddrinfo answer
 * and CI/Docker order ::1 before 127.0.0.1 for 'localhost'), and a SECOND
 * unrelated CA used to prove verify_peer is real —
 * a client trusting only that other anchor must be refused.
 *
 * @copyright 2026 Phlix
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Support\Federation;

use RuntimeException;

/**
 * Generates the disposable certificate chain the TLS dial E2E runs against.
 */
final class FederationTlsMaterial
{
    /**
     * Write ca.pem / server.pem (+ server key inside) / other-ca.pem into $dir.
     *
     * @param string $dir Existing, test-owned directory (removed by the caller).
     *
     * @return array{ca: string, server: string, other_ca: string} Absolute paths.
     */
    public static function generate(string $dir): array
    {
        $caKey = self::privateKey();
        $caCert = self::signCa($caKey, 'Phlix E2E Federation CA #1');

        $otherKey = self::privateKey();
        $otherCert = self::signCa($otherKey, 'Phlix E2E Federation CA #2 (untrusted)');

        $serverKey = self::privateKey();
        $serverCert = self::signServer($serverKey, $caKey, $caCert);

        $paths = [
            'ca' => $dir . '/ca.pem',
            'server' => $dir . '/server.pem',
            'other_ca' => $dir . '/other-ca.pem',
        ];

        self::write($paths['ca'], self::export($caCert));
        self::write($paths['server'], self::export($serverCert) . self::export($serverKey));
        self::write($paths['other_ca'], self::export($otherCert));

        return $paths;
    }

    /**
     * A candidate loopback port for a child TLS listener — NOT a reservation.
     *
     * Deliberately never binds anything: an ephemeral-range pick handed to a
     * child that does the binding keeps the CLAIM inside the child (finding
     * phlix-hub-tunnel-020). The previous bind-then-release reservePort()
     * released the port back to the kernel between the parent's probe and the
     * child's listen(), and a concurrent binder could land in that window and
     * steal it. Here a collision is instead retried — the same wait-and-retry
     * posture tests/Unit/Scripts/WaitForFreePortsTest.php pins for
     * scripts/wait-for-free-ports.sh.
     */
    public static function pickPortCandidate(): int
    {
        return random_int(49152, 65534);
    }

    /**
     * Spawn-and-claim loop that makes the child's own bind the port claim.
     *
     * Protocol per attempt: clear the markers, pick a candidate, call $spawn
     * (which must launch the child bound to that exact port and leave its
     * stdout/stderr in $logPath), then wait for the ready marker the child
     * writes only AFTER a successful bind. A child that dies reporting
     * 'Address already in use' lost a benign race against some other binder —
     * reap it and retry with a fresh candidate (bounded by $attempts). Any
     * other death, or a timeout with the child still silent, throws with the
     * caller's diagnostics appended; the process is reaped before every throw.
     *
     * @param callable(int): resource $spawn        launches the child on the candidate port
     * @param callable(resource): void $stop        reaps one spawned child (group kill + proc_close)
     * @param callable(): string $diagnostics       caller-side failure context (log tails, markers)
     *
     * @return array{port: int, process: resource} the claimed port and its live child
     */
    public static function claimPortThroughChild(
        callable $spawn,
        string $readyPath,
        string $logPath,
        callable $stop,
        callable $diagnostics,
        int $attempts = 5,
        float $readyTimeoutSeconds = 15.0,
    ): array {
        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            @unlink($readyPath);
            @unlink($logPath);
            clearstatcache(true, $readyPath);

            $port = self::pickPortCandidate();
            $process = $spawn($port);

            $deadline = microtime(true) + $readyTimeoutSeconds;
            while (!file_exists($readyPath)) {
                if (microtime(true) >= $deadline) {
                    break;
                }

                if (!proc_get_status($process)['running']) {
                    break;
                }

                usleep(50_000);
            }

            if (file_exists($readyPath)) {
                return ['port' => $port, 'process' => $process];
            }

            $log = is_file($logPath) ? (string) file_get_contents($logPath) : '';
            $alive = proc_get_status($process)['running'];

            if (!$alive && preg_match('/address already in use/i', $log) === 1) {
                $stop($process);
                continue;
            }

            if ($alive) {
                $stop($process);
                throw new RuntimeException(
                    "child never became ready on port $port within {$readyTimeoutSeconds}s: " . $diagnostics()
                );
            }

            $stop($process);
            throw new RuntimeException("child died during startup on port $port: " . $diagnostics());
        }

        throw new RuntimeException("no free port candidate survived $attempts attempts");
    }

    /**
     * @return \OpenSSLAsymmetricKey
     */
    private static function privateKey()
    {
        $key = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);
        if ($key === false) {
            throw new RuntimeException('TLS material: openssl_pkey_new failed: ' . openssl_error_string());
        }

        return $key;
    }

    /**
     * Self-signed CA certificate.
     *
     * @param \OpenSSLAsymmetricKey $key
     *
     * @return \OpenSSLCertificate
     */
    private static function signCa($key, string $cn)
    {
        $csr = openssl_csr_new(
            ['CN' => $cn],
            $key,
            ['digest_alg' => 'sha256', 'config' => self::configPath()],
        );
        if (!$csr instanceof \OpenSSLCertificateSigningRequest) {
            throw new RuntimeException('TLS material: CA csr failed: ' . openssl_error_string());
        }

        $cert = openssl_csr_sign($csr, null, $key, 2, [
            'digest_alg' => 'sha256',
            'x509_extensions' => 'phlix_ca_ext',
            'config' => self::configPath(),
        ]);
        if ($cert === false) {
            throw new RuntimeException('TLS material: CA sign failed: ' . openssl_error_string());
        }

        return $cert;
    }

    /**
     * Server leaf signed by the CA, SAN DNS:localhost + loopback IPs so SNI /
     * peer_name 'localhost' verifies against the SAN (CN fallback is long dead).
     *
     * @param \OpenSSLAsymmetricKey $serverKey
     * @param \OpenSSLAsymmetricKey $caKey
     * @param \OpenSSLCertificate      $caCert
     *
     * @return \OpenSSLCertificate
     */
    private static function signServer($serverKey, $caKey, $caCert)
    {
        $csr = openssl_csr_new(
            ['CN' => 'localhost'],
            $serverKey,
            ['digest_alg' => 'sha256', 'config' => self::configPath()],
        );
        if (!$csr instanceof \OpenSSLCertificateSigningRequest) {
            throw new RuntimeException('TLS material: server csr failed: ' . openssl_error_string());
        }

        $cert = openssl_csr_sign($csr, $caCert, $caKey, 2, [
            'digest_alg' => 'sha256',
            'x509_extensions' => 'phlix_server_ext',
            'config' => self::configPath(),
        ]);
        if ($cert === false) {
            throw new RuntimeException('TLS material: server sign failed: ' . openssl_error_string());
        }

        return $cert;
    }

    /**
     * A tiny openssl.cnf written once per process into the system tmp — the
     * extension blocks openssl_csr_sign's x509_extensions names reference.
     */
    private static function configPath(): string
    {
        $path = sys_get_temp_dir() . '/phlix-federation-tls-' . getmypid() . '.cnf';
        if (is_file($path)) {
            return $path;
        }

        $cnf = <<<'CNF'
        [req]
        distinguished_name = req_dn
        prompt = no

        [req_dn]
        CN = localhost

        [phlix_ca_ext]
        basicConstraints = critical, CA:TRUE
        keyUsage = critical, keyCertSign, cRLSign

        [phlix_server_ext]
        basicConstraints = critical, CA:FALSE
        keyUsage = critical, digitalSignature, keyEncipherment
        extendedKeyUsage = serverAuth
        subjectAltName = DNS:localhost, IP:127.0.0.1, IP:0:0:0:0:0:0:0:1
        CNF;

        file_put_contents($path, $cnf);

        return $path;
    }

    /**
     * @param \OpenSSLCertificate|\OpenSSLAsymmetricKey $thing
     */
    private static function export(object $thing): string
    {
        $out = '';
        if ($thing instanceof \OpenSSLCertificate) {
            if (!openssl_x509_export($thing, $out)) {
                throw new RuntimeException('TLS material: x509 export failed');
            }

            return $out;
        }

        if (!openssl_pkey_export($thing, $out)) {
            throw new RuntimeException('TLS material: key export failed');
        }

        return $out;
    }

    private static function write(string $path, string $contents): void
    {
        if (file_put_contents($path, $contents) === false) {
            throw new RuntimeException("TLS material: cannot write $path");
        }
    }
}
