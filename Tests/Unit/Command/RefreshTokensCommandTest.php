<?php

declare(strict_types=1);

namespace MarekSkopal\MsMcpDocs\Tests\Unit\Command;

use MarekSkopal\MsMcpDocs\Command\RefreshTokensCommand;
use MarekSkopal\MsMcpDocs\Repository\OAuthTokenRepositoryInterface;
use MarekSkopal\MsMcpDocs\Service\OAuthTokenService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;
use TYPO3\CMS\Core\Http\RequestFactory;

#[CoversClass(RefreshTokensCommand::class)]
final class RefreshTokensCommandTest extends TestCase
{
    public function testSkipsFreshTokensAndTokensWithoutRefreshToken(): void
    {
        $repository = $this->createMock(OAuthTokenRepositoryInterface::class);
        $repository->expects(self::once())->method('findAll')->willReturn([
            [
                'content_element_uid' => 1,
                'server_url' => 'https://example.com/mcp',
                'client_id' => 'client-1',
                'access_token' => 'access-1',
                'refresh_token' => 'refresh-1',
                // Far in the future — well beyond the lead window, so it is left untouched.
                'expires_at' => time() + 999999,
            ],
            [
                'content_element_uid' => 2,
                'server_url' => 'https://example.com/mcp',
                'client_id' => 'client-2',
                'access_token' => '',
                // No refresh token — nothing to renew.
                'refresh_token' => '',
                'expires_at' => 0,
            ],
        ]);
        $repository->expects(self::never())->method('save');

        $service = new OAuthTokenService(
            $this->createStub(RequestFactory::class),
            $this->createStub(FrontendInterface::class),
            $repository,
        );

        $tester = new CommandTester(new RefreshTokensCommand($repository, $service));
        $exitCode = $tester->execute([]);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertStringContainsString('Refreshed 0, skipped 2, failed 0.', $tester->getDisplay());
    }

    public function testReportsFailureWhenRefreshCannotComplete(): void
    {
        $repository = $this->createMock(OAuthTokenRepositoryInterface::class);
        $repository->expects(self::once())->method('findAll')->willReturn([
            [
                'content_element_uid' => 1,
                'server_url' => 'https://example.com/mcp',
                'client_id' => 'client-1',
                'access_token' => 'access-1',
                'refresh_token' => 'refresh-1',
                // Already expired — a refresh is attempted, but the stubbed HTTP client
                // returns an unparseable body, so discovery/refresh fails.
                'expires_at' => time() - 60,
            ],
        ]);
        $repository->expects(self::never())->method('save');

        $service = new OAuthTokenService(
            $this->createStub(RequestFactory::class),
            $this->createStub(FrontendInterface::class),
            $repository,
        );

        $tester = new CommandTester(new RefreshTokensCommand($repository, $service));
        $exitCode = $tester->execute([]);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertStringContainsString('failed 1.', $tester->getDisplay());
    }
}
