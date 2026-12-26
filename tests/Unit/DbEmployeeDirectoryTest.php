<?php

/**
 * @license GNU General Public License version 2 or later
 */

namespace BiotimePortal\Component\Biotime\Tests\Unit;

use BiotimePortal\Component\Biotime\Administrator\Database\DbConfig;
use BiotimePortal\Component\Biotime\Administrator\Database\DbConnector;
use BiotimePortal\Component\Biotime\Administrator\Database\DbEmployeeDirectory;
use BiotimePortal\Component\Biotime\Administrator\Database\DbException;
use BiotimePortal\Component\Biotime\Administrator\Identity\IdentityResolver;
use BiotimePortal\Component\Biotime\Administrator\Identity\MappingManager;
use BiotimePortal\Component\Biotime\Administrator\Identity\UserMapping;
use BiotimePortal\Component\Biotime\Administrator\Security\KeyVault;
use BiotimePortal\Component\Biotime\Administrator\Settings\Settings;
use BiotimePortal\Component\Biotime\Administrator\Settings\SettingsValidator;
use BiotimePortal\Component\Biotime\Administrator\Support\SourceException;
use BiotimePortal\Component\Biotime\Tests\Support\ArrayLogger;
use BiotimePortal\Component\Biotime\Tests\Support\CatalogueQuery;
use BiotimePortal\Component\Biotime\Tests\Support\FixedFieldReader;
use BiotimePortal\Component\Biotime\Tests\Support\MemoryAudit;
use BiotimePortal\Component\Biotime\Tests\Support\MemoryUserMapRepository;
use PHPUnit\Framework\TestCase;

/**
 * Employees from ZKBioTime's database (0.6.1): users are matched, re-checked and mapped from it,
 * and the portal pages read it once the PostgreSQL connection is set up.
 */
final class DbEmployeeDirectoryTest extends TestCase
{
    private const ALICE = ['id' => 11, 'emp_code' => 'E1', 'first_name' => 'Alice', 'last_name' => 'A', 'email' => 'Alice@Example.com'];
    private const BOB   = ['id' => 12, 'emp_code' => 'E2', 'first_name' => 'Bob', 'last_name' => 'B', 'email' => 'bob@example.com'];

    private function directory(array $employees): DbEmployeeDirectory
    {
        $q = new CatalogueQuery('pgsql', [
            'WHERE emp_code = :code' => static fn (array $p): array => array_values(array_filter($employees, static fn (array $e): bool => $e['emp_code'] === $p[':code'])),
            'WHERE id = :id'         => static fn (array $p): array => array_values(array_filter($employees, static fn (array $e): bool => $e['id'] === $p[':id'])),
            'FROM personnel_employee' => $employees,
        ]);

        return new DbEmployeeDirectory(static fn () => $q);
    }

    private function resolver(MemoryUserMapRepository $repo, DbEmployeeDirectory $dir, ?FixedFieldReader $fields = null): IdentityResolver
    {
        return new IdentityResolver($repo, static fn () => $dir, new MemoryAudit(), new ArrayLogger(), true, static fn () => new \DateTimeImmutable('2026-11-15 10:00:00', new \DateTimeZone('UTC')), $fields ?? new FixedFieldReader());
    }

    public function testAnEmployeeWhoLeftIsNotRead(): void
    {
        // 1.3.51 (audit): personnel_resign is part of every employee query, with today's date.
        $sent = [];
        $q    = new CatalogueQuery('pgsql', ['FROM personnel_employee' => static function (array $p) use (&$sent): array {
            $sent[] = $p;

            return [];
        }]);
        $dir = new DbEmployeeDirectory(static fn () => $q, static fn (): string => '2026-11-15');

        self::assertSame([], $dir->employeesByCode('E1'));
        self::assertSame([], $dir->allEmployees());
        self::assertStringContainsString('personnel_resign r WHERE r.employee_id = personnel_employee.id AND r.resign_date <= :today', $q->sent[0]);
        self::assertStringContainsString('personnel_resign', $q->sent[1]);
        self::assertSame('2026-11-15', $sent[0][':today']);

        try {
            $dir->employee(11);
            self::fail('an employee who left is not found');
        } catch (\BiotimePortal\Component\Biotime\Administrator\Support\SourceException $e) {
            self::assertSame(\BiotimePortal\Component\Biotime\Administrator\Support\SourceException::NOT_FOUND, $e->getKind());
        }
    }

    public function testWithoutAccessToResignationsEmployeesAreStillRead(): void
    {
        $q = new CatalogueQuery('pgsql', ['FROM personnel_employee' => static function (array $p, string $sql = ''): array {
            if (\array_key_exists(':today', $p)) {
                throw new \BiotimePortal\Component\Biotime\Administrator\Database\DbException(\BiotimePortal\Component\Biotime\Administrator\Database\DbException::QUERY, 'permission denied for table personnel_resign');
            }

            return [self::ALICE];
        }]);
        $dir = new DbEmployeeDirectory(static fn () => $q);

        self::assertSame('E1', $dir->employeesByCode('E1')[0]['emp_code']);
        self::assertSame('11', $dir->employee(11)['id']);
        self::assertCount(3, $q->sent, 'asked once with resignations, then without');
    }

    public function testConfirmIsRefusedWhenTheEmployeeCodeFieldChanged(): void
    {
        // 1.3.51 (audit): the field was corrected from E1 to E2, which suspended the match;
        // Confirm brought E1 back as an administrator's mapping.
        $repo = new MemoryUserMapRepository();
        $dir  = $this->directory([self::ALICE, self::BOB]);
        $now  = new \DateTimeImmutable('2026-11-15 10:00:00', new \DateTimeZone('UTC'));
        $repo->save(new UserMapping(5, '11', 'E1', 'x@example.com', UserMapping::STATUS_SUSPENDED, UserMapping::SOURCE_AUTO, $now, $now));

        try {
            (new MappingManager($repo, fn () => $dir, new MemoryAudit(), null, new FixedFieldReader([5 => 'E2'])))->confirm(5, 'x@example.com', 1);
            self::fail('refused');
        } catch (\BiotimePortal\Component\Biotime\Administrator\Identity\MappingException $e) {
            self::assertSame('COM_BIOTIME_MAPPING_ERR_FIELD_CHANGED', $e->getMessage());
        }

        self::assertSame(UserMapping::STATUS_SUSPENDED, $repo->find(5)->status);
        // The same code in the field: confirmed.
        (new MappingManager($repo, fn () => $dir, new MemoryAudit(), null, new FixedFieldReader([5 => 'E1'])))->confirm(5, 'x@example.com', 1);
        self::assertTrue($repo->find(5)->isActive());
    }

    public function testUsersAreMatchedByEmailOrCodeFromTheDatabase(): void
    {
        $repo = new MemoryUserMapRepository();
        $dir  = $this->directory([self::ALICE, self::BOB]);

        // By e-mail: found, and waiting for an administrator (1.0.10); confirmed, it is matched.
        self::assertFalse($this->resolver($repo, $dir)->resolve(5, 'alice@example.COM')->isMatched());
        self::assertSame(['11', 'E1', UserMapping::STATUS_PENDING], [$repo->find(5)->employeeId, $repo->find(5)->empCode, $repo->find(5)->status], 'personnel_employee.id');
        (new MappingManager($repo, fn () => $dir, new MemoryAudit()))->confirm(5, 'alice@example.com', 1);
        $byEmail = $this->resolver($repo, $dir)->resolve(5, 'alice@example.COM');
        self::assertSame(['11', 'E1'], [$byEmail->employeeId(), $byEmail->empCode()]);

        $byCode = $this->resolver($repo, $dir, new FixedFieldReader([6 => 'E2']))->resolve(6, 'other@example.com');
        self::assertSame('12', $byCode->employeeId());

        self::assertFalse($this->resolver(new MemoryUserMapRepository(), $dir)->resolve(7, 'nobody@example.com')->isMatched());
    }

    public function testDailyCheckSuspendsAnEmployeeGoneFromTheDatabase(): void
    {
        $repo = new MemoryUserMapRepository();
        $repo->save(new UserMapping(5, '11', 'E1', 'alice@example.com', UserMapping::STATUS_ACTIVE, UserMapping::SOURCE_AUTO, new \DateTimeImmutable('2026-11-01'), new \DateTimeImmutable('2026-11-01')));

        self::assertFalse($this->resolver($repo, $this->directory([self::BOB]))->resolve(5, 'alice@example.com')->isMatched());
        self::assertSame(UserMapping::STATUS_SUSPENDED, $repo->find(5)->status);
    }

    public function testAnUnreachableDatabaseKeepsAVerifiedMapping(): void
    {
        $repo = new MemoryUserMapRepository();
        $repo->save(new UserMapping(5, '11', 'E1', 'alice@example.com', UserMapping::STATUS_ACTIVE, UserMapping::SOURCE_AUTO, new \DateTimeImmutable('2026-11-01'), new \DateTimeImmutable('2026-11-01')));
        $down = new DbEmployeeDirectory(static fn () => throw new DbException(DbException::UNREACHABLE, 'down'));

        self::assertTrue($this->resolver($repo, $down)->resolve(5, 'alice@example.com')->isMatched());

        try {
            $down->employeesByCode('E1');
            self::fail('no exception');
        } catch (SourceException $e) {
            self::assertSame(SourceException::NETWORK, $e->getKind());
            self::assertSame('COM_BIOTIME_ERROR_NETWORK', $e->getLanguageKey(), 'shown to the user as a portal message');
        }

        foreach ([DbException::NOT_CONFIGURED => 'not_configured', DbException::AUTH => 'auth', DbException::QUERY => 'server', DbException::DATABASE => 'server', DbException::SSL => 'network'] as $db => $kind) {
            self::assertSame($kind, SourceException::kindOf(new DbException($db, 'x')));
        }
    }

    public function testAdministratorsMapByCodeFromTheDatabase(): void
    {
        $repo     = new MemoryUserMapRepository();
        $employee = (new MappingManager($repo, fn () => $this->directory([self::ALICE]), new MemoryAudit()))->assign(5, 'alice@example.com', 'E1', 1);

        self::assertSame('Alice', $employee['first_name']);
        self::assertSame('11', $repo->find(5)->employeeId);
    }

    public function testThePagesReadTheDatabaseOnceThePostgresqlConnectionIsSetUp(): void
    {
        $vault     = new KeyVault('a-joomla-configuration-secret-value');
        $validator = new SettingsValidator(static fn (string $p, string $c): string => $vault->encrypt($p, $c), static fn (): bool => true);
        $input     = [
            'connect_timeout' => '5', 'timeout' => '30', 'cache_minutes' => '5',
            'db_engine' => 'pgsql', 'db_server' => 'zkb.example.com:7496', 'db_name' => 'biotime', 'db_user' => 'joomla_portal',
            'db_password' => 'pw', 'db_ssl' => 'require',
        ];

        $values = $validator->validate($input, new Settings());
        self::assertTrue((new Settings($values))->readsDatabase());
        self::assertArrayNotHasKey('server_url', $values, 'no API settings any more');
        self::assertFalse((new Settings())->readsDatabase(), 'not set up');
        self::assertFalse((new Settings(['db_engine' => 'sqlsrv']))->readsDatabase(), 'SQL Server is only checked by Test Database');
    }

    /** Against the PostgreSQL fixture (tests/Support/sql/zkbiotime-pgsql.sql), when BIOTIME_TEST_PG is set. */
    public function testRealPostgres(): void
    {
        $env = getenv('BIOTIME_TEST_PG');

        if (!\is_string($env) || $env === '' || !\extension_loaded('pdo_pgsql')) {
            self::markTestSkipped('BIOTIME_TEST_PG not set');
        }

        [$host, $port, $db, $user, $password] = explode(':', $env, 5);
        $config = new DbConfig('pgsql', $host, (int) $port, $db, $user, $password, DbConfig::SSL_REQUIRE);
        $dir    = new DbEmployeeDirectory(static fn () => (new DbConnector())->connect($config));

        self::assertSame(['1', 'E1', 'a@example.com'], [$dir->employeesByCode('E1')[0]['id'], $dir->employee(1)['emp_code'], $dir->employee('1')['email']]);
        self::assertCount(2, $dir->allEmployees());
        $this->expectException(SourceException::class);
        $dir->employee(999);
    }
}
