<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Tests\Feature;

use Aansh\NchlNpi\Contracts\ConnectionProvider;
use Aansh\NchlNpi\Domain\Accounts;
use Aansh\NchlNpi\Domain\Billers;
use Aansh\NchlNpi\Domain\BillersGateway;
use Aansh\NchlNpi\Domain\Directory;
use Aansh\NchlNpi\Domain\Nfc;
use Aansh\NchlNpi\Domain\Payments;
use Aansh\NchlNpi\Domain\R2p;
use Aansh\NchlNpi\Domain\Reports;
use Aansh\NchlNpi\Domain\Settlement;
use Aansh\NchlNpi\Domain\Tokenization;
use Aansh\NchlNpi\Domain\Vpa;
use Aansh\NchlNpi\Facades\NchlNpi;
use Aansh\NchlNpi\NchlNpiManager;
use Aansh\NchlNpi\Tests\TestCase;
use Illuminate\Contracts\Container\BindingResolutionException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * Every domain has to be reachable from the facade, from the manager, and be
 * memoised per connection. A domain that is built but unreachable is the kind
 * of gap a linter cannot see.
 */
final class DomainWiringTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->configureConnection();
    }

    /**
     * @return array<string, array{0: class-string}>
     */
    public static function domainProvider(): array
    {
        return [
            'payments' => [Payments::class],
            'accounts' => [Accounts::class],
            'reports' => [Reports::class],
            'directory' => [Directory::class],
            'billers' => [Billers::class],
            'billers gateway' => [BillersGateway::class],
            'vpa' => [Vpa::class],
            'r2p' => [R2p::class],
            'tokenization' => [Tokenization::class],
            'settlement' => [Settlement::class],
            'nfc' => [Nfc::class],
        ];
    }

    /**
     * @param  class-string  $class
     */
    #[Test]
    #[DataProvider('domainProvider')]
    public function it_resolves_every_domain(string $class): void
    {
        $domain = $this->manager()->domain($class);

        self::assertInstanceOf($class, $domain);
    }

    #[Test]
    public function the_manager_exposes_a_named_accessor_for_each_domain(): void
    {
        $manager = $this->manager();

        self::assertInstanceOf(Payments::class, $manager->payments());
        self::assertInstanceOf(Accounts::class, $manager->accounts());
        self::assertInstanceOf(Reports::class, $manager->reports());
        self::assertInstanceOf(Directory::class, $manager->directory());
        self::assertInstanceOf(Billers::class, $manager->billers());
        self::assertInstanceOf(BillersGateway::class, $manager->billersGateway());
        self::assertInstanceOf(Vpa::class, $manager->vpa());
        self::assertInstanceOf(R2p::class, $manager->r2p());
        self::assertInstanceOf(Tokenization::class, $manager->tokenization());
        self::assertInstanceOf(Settlement::class, $manager->settlement());
        self::assertInstanceOf(Nfc::class, $manager->nfc());
    }

    #[Test]
    public function the_facade_resolves_the_new_domains(): void
    {
        self::assertInstanceOf(Vpa::class, NchlNpi::vpa());
        self::assertInstanceOf(R2p::class, NchlNpi::r2p());
        self::assertInstanceOf(Tokenization::class, NchlNpi::tokenization());
        self::assertInstanceOf(Settlement::class, NchlNpi::settlement());
        self::assertInstanceOf(Nfc::class, NchlNpi::nfc());
        self::assertInstanceOf(BillersGateway::class, NchlNpi::billersGateway());
    }

    #[Test]
    public function domains_are_memoised_per_connection(): void
    {
        $manager = $this->manager();

        // Two resolutions must share the connection-scoped client, otherwise
        // every call would build a fresh transport and token provider.
        self::assertSame($manager->vpa(), $manager->vpa());
        self::assertSame($manager->nfc(), $manager->nfc());
    }

    #[Test]
    public function forget_drops_the_memoised_domains_for_that_connection(): void
    {
        $manager = $this->manager();

        $before = $manager->vpa();

        $manager->forget('default');

        // A rebuild is expected: credentials and keystore may have rotated.
        self::assertNotSame($before, $manager->vpa());
    }

    #[Test]
    public function forget_leaves_other_connections_alone(): void
    {
        $this->configureConnection([
            'username' => 'second-user',
            'password' => 'second-password',
        ], name: 'second');

        $manager = $this->manager();

        $second = $manager->domain(Vpa::class, 'second');
        $first = $manager->vpa();

        $manager->forget('default');

        self::assertSame($second, $manager->domain(Vpa::class, 'second'));
        self::assertNotSame($first, $manager->vpa());
    }

    #[Test]
    public function each_domain_carries_the_client_for_its_own_connection(): void
    {
        $this->configureConnection([
            'username' => 'second-user',
            'password' => 'second-password',
            'user_id' => 'SECOND@999',
        ], name: 'second');

        $manager = $this->manager();

        self::assertSame('TESTUSER@999', $manager->vpa()->client()->config()->userId);
        self::assertSame('SECOND@999', $manager->domain(Vpa::class, 'second')->client()->config()->userId);
    }

    #[Test]
    public function an_uninstantiable_domain_class_is_not_silently_faked(): void
    {
        // Guards against a typo silently resolving something unexpected through
        // the container: an interface with no binding must fail loudly.
        $this->expectException(
            BindingResolutionException::class,
        );

        $this->manager()->domain(ConnectionProvider::class.'Nonexistent');
    }

    #[Test]
    public function webhook_routes_are_absent_until_enabled(): void
    {
        // The default is off: these routes accept payment instructions, so they
        // must never appear without an explicit opt-in.
        self::assertFalse((bool) config('nchl-npi.webhooks.enabled'));

        self::assertNull(
            app('router')->getRoutes()->getByName('nchl-npi.webhook.r2p-payer'),
            'The R2P webhook must not be routed unless webhooks are enabled.',
        );
        self::assertNull(
            app('router')->getRoutes()->getByName('nchl-npi.webhook.mandate-cancel'),
        );
    }

    private function manager(): NchlNpiManager
    {
        return app(NchlNpiManager::class);
    }
}
