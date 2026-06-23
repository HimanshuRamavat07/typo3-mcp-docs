<?php

declare(strict_types=1);

namespace MarekSkopal\MsMcpDocs\Command;

use MarekSkopal\MsMcpDocs\Repository\OAuthTokenRepositoryInterface;
use MarekSkopal\MsMcpDocs\Service\OAuthTokenService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Proactively refreshes the OAuth access/refresh token of every authorized content
 * element before it lapses. Because the MCP server rotates the refresh token on each
 * exchange, running this on a schedule (more frequently than the server's refresh-token
 * lifetime) keeps a content element authorized indefinitely without manual re-authorization.
 *
 * Register as a TYPO3 Scheduler task ("Execute console commands") to run e.g. daily.
 */
#[AsCommand(
    name: 'mcp-docs:refresh-tokens',
    description: 'Refresh stored MCP OAuth tokens that are nearing expiry so authorizations never lapse',
)]
final class RefreshTokensCommand extends Command
{
    /**
     * Tokens whose access token expires within this many seconds from now are refreshed.
     * One day by default: comfortably larger than the access-token lifetime, so a daily
     * (or more frequent) schedule always renews tokens well ahead of expiry.
     */
    private const int DEFAULT_LEAD_TIME = 86400;

    public function __construct(
        private readonly OAuthTokenRepositoryInterface $oAuthTokenRepository,
        private readonly OAuthTokenService $oAuthTokenService,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption(
            'lead-time',
            'l',
            InputOption::VALUE_REQUIRED,
            'Refresh tokens that expire within this many seconds from now.',
            (string) self::DEFAULT_LEAD_TIME,
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $leadTimeOption = $input->getOption('lead-time');
        $leadTime = is_numeric($leadTimeOption) ? (int) $leadTimeOption : self::DEFAULT_LEAD_TIME;
        $threshold = time() + max(0, $leadTime);

        $refreshed = 0;
        $skipped = 0;
        $failed = 0;

        foreach ($this->oAuthTokenRepository->findAll() as $token) {
            if ($token['refresh_token'] === '') {
                // Never authorized, or authorized without a refresh token — nothing to renew.
                $skipped++;
                continue;
            }

            if ($token['expires_at'] > $threshold) {
                // Still valid well beyond the lead window; leave it untouched.
                $skipped++;
                continue;
            }

            try {
                $metadata = $this->oAuthTokenService->discoverOAuthMetadata($token['server_url']);
                $newTokens = $this->oAuthTokenService->refreshAccessToken($metadata, $token['refresh_token'], $token['client_id']);

                $this->oAuthTokenRepository->save(
                    contentElementUid: $token['content_element_uid'],
                    serverUrl: $token['server_url'],
                    clientId: $token['client_id'],
                    accessToken: $newTokens->accessToken,
                    refreshToken: $newTokens->refreshToken,
                    expiresAt: time() + $newTokens->expiresIn,
                );

                $refreshed++;
                $io->writeln(sprintf(
                    '<info>Refreshed</info> token for content element %d (%s).',
                    $token['content_element_uid'],
                    $token['server_url'],
                ));
            } catch (\Throwable $e) {
                $failed++;
                $io->writeln(sprintf(
                    '<error>Failed</error> to refresh token for content element %d (%s): %s',
                    $token['content_element_uid'],
                    $token['server_url'],
                    $e->getMessage(),
                ));
            }
        }

        $io->writeln(sprintf('Refreshed %d, skipped %d, failed %d.', $refreshed, $skipped, $failed));

        if ($failed > 0) {
            $io->warning('Some tokens could not be refreshed; re-authorization may be required for those content elements.');

            return Command::FAILURE;
        }

        $io->success('Token refresh completed.');

        return Command::SUCCESS;
    }
}
