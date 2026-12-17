<?php

declare(strict_types=1);

namespace Solo\Inertia\Tests;

use DateTimeImmutable;
use JsonException;
use JsonSerializable;
use Solo\Inertia\Contracts\SsrGatewayInterface;
use Solo\Inertia\CookieFlashStore;
use Solo\Inertia\Flash;
use Solo\Inertia\Header;
use Solo\Inertia\Inertia;
use Solo\Inertia\PhpRootView;
use Solo\Inertia\Ssr\RenderedPage;
use stdClass;

final class BigIntegersTest extends TestCase
{
    private const int SAFE = 9_007_199_254_740_991;
    private const int ID = 900_719_925_474_099_988;
    private const array MARKER = ['$bigint' => '900719925474099988'];

    private static function view(): PhpRootView
    {
        return new PhpRootView(__DIR__ . '/Fixtures/templates/root.php');
    }

    public function testOnlyUnsafeIntegersBecomeMarkers(): void
    {
        $values = [
            self::SAFE, -self::SAFE, self::SAFE + 1, -self::SAFE - 1,
            PHP_INT_MAX, PHP_INT_MIN, (string) self::ID, 1.25, true, null,
        ];
        $page = self::page(self::inertia()->render(
            self::xhr(),
            self::response(),
            'Numbers',
            ['values' => $values],
            preserveBigIntegers: true,
        ));

        self::assertTrue($page['preserveBigIntegers']);
        self::assertSame([
            self::SAFE, -self::SAFE, ['$bigint' => '9007199254740992'], ['$bigint' => '-9007199254740992'],
            ['$bigint' => (string) PHP_INT_MAX], ['$bigint' => (string) PHP_INT_MIN],
            '900719925474099988', 1.25, true, null,
        ], self::props($page)['values']);
    }

    public function testOptInAndOptOutAreLocalToOneRender(): void
    {
        foreach ([true, false] as $enabled) {
            $inertia = new Inertia(self::view(), preserveBigIntegers: $enabled);
            foreach ([null, !$enabled, null] as $override) {
                $page = self::page($inertia->render(
                    self::xhr(),
                    self::response(),
                    'Numbers',
                    ['id' => self::ID, 'text' => '900719925474099988'],
                    preserveBigIntegers: $override,
                ));

                if ($override ?? $enabled) {
                    self::assertTrue($page['preserveBigIntegers']);
                    self::assertSame(self::MARKER, self::props($page)['id']);
                } else {
                    self::assertArrayNotHasKey('preserveBigIntegers', $page);
                    self::assertSame(self::ID, self::props($page)['id']);
                }
            }
        }
    }

    public function testExistingMarkerObjectsStayPlainByDefault(): void
    {
        $page = self::pageOf(self::xhr(), 'Numbers', ['custom' => self::MARKER, 'id' => self::ID]);

        self::assertArrayNotHasKey('preserveBigIntegers', $page);
        self::assertSame(self::MARKER, self::props($page)['custom']);
        self::assertSame(self::ID, self::props($page)['id']);
    }

    public function testFirstVisitIncludesSharedPropsAndBothKindsOfFlash(): void
    {
        $store = new CookieFlashStore(self::SECRET);
        $response = $store->put(self::visit(), self::response(), new Flash(['saved' => self::ID]));
        $request = self::visit(cookies: [
            'inertia_flash' => self::cookieValue(self::setCookies($response)['inertia_flash']),
        ]);
        $request = Inertia::share($request, ['auth.id' => fn() => self::ID]);
        $inertia = new Inertia(self::view(), flash: $store, preserveBigIntegers: true);

        $page = self::htmlPage($inertia->render($request, self::response(), 'Users', flash: ['id' => self::ID]));

        self::assertTrue($page['preserveBigIntegers']);
        self::assertSame(['id' => self::MARKER], self::props($page)['auth']);
        self::assertSame(['saved' => self::MARKER, 'id' => self::MARKER], $page['flash']);
    }

    public function testObjectsKeepTheirJsonShapeAndOriginalValues(): void
    {
        $record = new readonly class (self::ID) {
            public function __construct(public int $id)
            {
            }
        };
        $object = (object) ['0' => self::ID];
        $date = new class ('2026-01-01 UTC') extends DateTimeImmutable {
        };
        $json = new class ($record) implements JsonSerializable {
            public function __construct(private object $record)
            {
            }

            public function jsonSerialize(): mixed
            {
                return ['record' => $this->record, 'enum' => LargeKey::Order];
            }
        };
        $response = (new Inertia(self::view(), preserveBigIntegers: true))->render(
            self::xhr(),
            self::response(),
            'Users',
            ['record' => $record, 'nested' => (object) ['value' => $json], 'map' => $object, 'date' => $date],
        );

        $page = self::page($response);
        self::assertSame(['id' => self::MARKER], self::props($page)['record']);
        self::assertSame(
            ['value' => ['record' => ['id' => self::MARKER], 'enum' => self::MARKER]],
            self::props($page)['nested'],
        );
        self::assertSame(self::decode(json_encode($date, JSON_THROW_ON_ERROR)), self::props($page)['date']);
        self::assertStringContainsString('"errors":{}', (string) $response->getBody());
        self::assertStringContainsString('"map":{"0":{"$bigint":"900719925474099988"}}', (string) $response->getBody());
        self::assertSame(self::ID, $record->id);
        self::assertSame(self::ID, $object->{'0'});
    }

    public function testPartialReloadOnlyEncodesResolvedData(): void
    {
        $inertia = new Inertia(self::view(), preserveBigIntegers: true);
        $page = self::page($inertia->render(
            self::reload('Orders', ['id'], headers: [Header::EXCEPT_ONCE_PROPS => 'id']),
            self::response(),
            'Orders',
            [
                'id' => Inertia::defer(fn() => self::ID)->live('changed', 'orders')->once(),
                'unused' => fn() => throw new \RuntimeException('Unrequested'),
            ],
        ));

        self::assertSame(['errors' => [], 'id' => self::MARKER], $page['props']);
        self::assertArrayHasKey('liveProps', $page);
        self::assertTrue($page['preserveBigIntegers']);
    }

    public function testSsrAndFallbackSeeTheSameEncodedValues(): void
    {
        $ssr = new class implements SsrGatewayInterface {
            /** @var array<string, mixed> */
            public array $page;

            public function render(array $page): ?RenderedPage
            {
                $this->page = $page;
                return null;
            }
        };
        $inertia = new Inertia(self::view(), ssr: $ssr, preserveBigIntegers: true);

        $page = self::htmlPage($inertia->render(self::visit(), self::response(), 'Users', ['id' => self::ID]));

        self::assertTrue($ssr->page['preserveBigIntegers']);
        self::assertSame(self::MARKER, self::props($ssr->page)['id']);
        self::assertSame(self::props($ssr->page)['id'], self::props($page)['id']);
    }

    public function testObjectSerializingToItselfIsWrittenByItsProperties(): void
    {
        $object = new class implements JsonSerializable {
            public int $id = 900_719_925_474_099_988;

            public function jsonSerialize(): mixed
            {
                return $this;
            }
        };
        $inertia = new Inertia(self::view(), preserveBigIntegers: true);

        $page = self::page($inertia->render(self::xhr(), self::response(), 'Users', ['object' => $object]));

        self::assertSame(['id' => self::MARKER], self::props($page)['object']);
    }

    public function testCyclesStillFailAsJsonErrors(): void
    {
        $object = new stdClass();
        $object->self = $object;

        $this->expectException(JsonException::class);
        $this->expectExceptionCode(JSON_ERROR_RECURSION);
        $inertia = new Inertia(self::view(), preserveBigIntegers: true);
        $inertia->render(self::xhr(), self::response(), 'Users', ['object' => $object]);
    }
}

enum LargeKey: int
{
    case Order = 900_719_925_474_099_988;
}
