<?php

/**
 * Phlix hub component: Commands.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Console\Commands;

use Phlix\Hub\Auth\JwtHandler;
use Phlix\Shared\Auth\JwtClaims;
use Phlix\Shared\Support\Json;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `smoke:jwt` — smoke-test the JWT create/validate round-trip.
 *
 * Console wrapper around `scripts/smoke-jwt-roundtrip.php`. By default it
 * mints an access token with a throwaway 64-character test secret,
 * validates it back through the same {@see JwtHandler}, and asserts the
 * decoded {@see JwtClaims} match what was minted. The point is to prove
 * the cross-repo `JwtHandler` ↔ `Phlix\Shared\Auth\JwtClaims` wiring
 * works — not to exercise the production secret — so the command needs no
 * config and no database.
 *
 * The command's value is failing loudly on a bad credential, so the red
 * exit is reachable on demand rather than only by a future regression
 * (finding phlix-hub-identity-033): `--verify-secret` validates the minted
 * token under a mismatched secret, `--tamper` flips one signature
 * character before validating, and either must take the
 * {@see Command::FAILURE} arm. `--mint-kid` stamps the mint through a kid
 * → secret map (S-hub-identity-20) so both probes can run against the
 * post-rotation token shape. Pinned by
 * `tests/Unit/Console/Commands/SmokeJwtCommandTest.php`.
 *
 * @package Phlix\Hub\Console\Commands
 *
 * @since 0.6.0
 */
#[AsCommand(name: 'smoke:jwt', description: 'Smoke-test the JWT create/validate round-trip')]
final class SmokeJwtCommand extends Command
{
    #[\Override]
    protected function configure(): void
    {
        $this
            ->addOption(
                'mint-kid',
                null,
                InputOption::VALUE_REQUIRED,
                'Stamp the minted token with this kid via a kid → secret map (post-rotation shape, S-hub-identity-20)'
            )
            ->addOption(
                'verify-secret',
                null,
                InputOption::VALUE_REQUIRED,
                'Validate under this different (≥32-byte) secret instead of the mint one — mismatched-secret red-arm'
            )
            ->addOption(
                'tamper',
                null,
                InputOption::VALUE_NONE,
                'Flip one signature character before validating — tampered-token red-arm probe'
            );
    }

    /**
     * Mint → validate → assert the JWT round-trip.
     *
     * Returns {@see Command::SUCCESS} (0) when the decoded claims match
     * the minted ones and {@see Command::FAILURE} (1) on any mismatch or
     * when validation does not return a {@see JwtClaims} — including the
     * deliberate red-arm probes configured by the options above.
     */
    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $mintSecret = str_repeat('s', 64);

        // Post-rotation mint shape: with a kid, the handler signs through a
        // kid → secret map whose only entry IS the mint secret, so the
        // constructor invariant (stamped tokens verify under their own
        // label) holds by construction. Without one, legacy byte-ident mint.
        /** @psalm-suppress MixedAssignment console option value; narrowed by the is_string gate below */
        $mintKid = $input->getOption('mint-kid');
        $currentKid = is_string($mintKid) && $mintKid !== '' ? $mintKid : null;
        $keyedSecrets = $currentKid === null ? [] : [$currentKid => $mintSecret];

        $handler = new JwtHandler($mintSecret, keyedSecrets: $keyedSecrets, currentKid: $currentKid);
        $userId = '8a7f0e2c-1234-4abc-89ef-fedcba012345';
        $scope = ['library:read', 'playback:write'];
        $serverId = 'server-001';

        $token = $handler->createAccessToken($userId, $scope, $serverId);

        if ($input->getOption('tamper') === true) {
            // Swap the final signature character for a different valid
            // base64url one: the segment stays well-formed, so any
            // rejection is genuinely the signature mismatch, not format.
            $last = substr($token, -1);
            $token = substr($token, 0, -1) . ($last === 'A' ? 'B' : 'A');
        }

        /** @psalm-suppress MixedAssignment console option value; narrowed by the is_string gate below */
        $verifySecret = $input->getOption('verify-secret');
        $validator = is_string($verifySecret) && $verifySecret !== ''
            ? new JwtHandler($verifySecret)
            : $handler;

        $claims = $validator->validateAccessToken($token);

        if (!$claims instanceof JwtClaims) {
            $output->writeln('<error>FAIL: validateAccessToken did not return JwtClaims</error>');

            return Command::FAILURE;
        }

        $expected = [
            'iss' => JwtClaims::ISS_PHLIX_HUB,
            'aud' => JwtClaims::AUD_HUB,
            'sub' => $userId,
            'type' => JwtClaims::TYPE_ACCESS,
            'scope' => $scope,
            'serverId' => $serverId,
        ];

        $actual = [
            'iss' => $claims->iss,
            'aud' => $claims->aud,
            'sub' => $claims->sub,
            'type' => $claims->type,
            'scope' => $claims->scope,
            'serverId' => $claims->serverId,
        ];

        foreach ($expected as $key => $value) {
            if ($actual[$key] !== $value) {
                $output->writeln(sprintf(
                    '<error>FAIL: %s mismatch: expected %s, got %s</error>',
                    $key,
                    Json::encode($value, 0),
                    Json::encode($actual[$key], 0),
                ));

                return Command::FAILURE;
            }
        }

        $output->writeln('OK: JWT round-trip succeeded');
        $output->writeln('  Token (first 40 chars): ' . substr($token, 0, 40) . '...');
        $output->writeln('  Decoded claim class:    ' . $claims::class);
        $output->writeln('  iss=' . $claims->iss . ' aud=' . $claims->aud . ' sub=' . $claims->sub);
        $output->writeln(
            '  type=' . $claims->type
            . ' scope=' . implode(',', $claims->scope)
            . ' serverId=' . ($claims->serverId ?? 'null')
        );
        $output->writeln('  iat=' . $claims->iat . ' exp=' . $claims->exp);

        return Command::SUCCESS;
    }
}
