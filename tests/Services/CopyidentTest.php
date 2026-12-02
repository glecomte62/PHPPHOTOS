<?php
declare(strict_types=1);

namespace Tests\Services;

use App\Services\Copyident;
use App\Services\CopyidentException;
use PHPUnit\Framework\TestCase;

final class CopyidentTest extends TestCase
{
    /** @var list<array{method: string, url: string, headers: list<string>, body: ?string}> */
    private array $calls = [];

    /** @param list<array{0: int, 1: string}> $responses */
    private function client(array $responses): Copyident
    {
        return new Copyident('cle', 'jeton', function (string $method, string $url, array $headers, ?string $body) use (&$responses): array {
            $this->calls[] = compact('method', 'url', 'headers', 'body');
            return array_shift($responses) ?? [500, ''];
        }, static fn (int $ms) => null);
    }

    public function testUploadsJpegAsBase64WithAuthHeaders(): void
    {
        $id = $this->client([[200, '{"id":42}']])->uploadImage(7, 'Beffroi d\'Arras', 'octets-jpeg');

        self::assertSame(42, $id);
        $call = $this->calls[0];
        self::assertSame('POST', $call['method']);
        self::assertSame('https://api.copytrack.com/v1/images', $call['url']);
        self::assertContains('x-api-key: cle', $call['headers']);
        self::assertContains('x-auth-token: jeton', $call['headers']);
        self::assertSame(
            ['collection' => 7, 'image' => base64_encode('octets-jpeg'), 'name' => 'Beffroi d\'Arras', 'status' => 'active'],
            json_decode((string) $call['body'], true)
        );
    }

    public function testFindsExistingCollectionByName(): void
    {
        $id = $this->client([[200, '[{"id":3,"name":"Autre"},{"id":9,"name":"guillaumelecomte.net"}]']])
            ->collectionId('guillaumelecomte.net');

        self::assertSame(9, $id);
        self::assertCount(1, $this->calls);
        self::assertSame('GET', $this->calls[0]['method']);
        self::assertStringContainsString('/v1/collections?', $this->calls[0]['url']);
    }

    public function testCreatesCollectionWhenMissing(): void
    {
        $id = $this->client([[200, '[]'], [200, '{"id":15}']])->collectionId('guillaumelecomte.net');

        self::assertSame(15, $id);
        self::assertSame('POST', $this->calls[1]['method']);
        self::assertSame(['name' => 'guillaumelecomte.net'], json_decode((string) $this->calls[1]['body'], true));
    }

    public function testRetriesWhenRateLimited(): void
    {
        $id = $this->client([[429, ''], [200, '{"id":5}']])->uploadImage(1, 'x', 'y');

        self::assertSame(5, $id);
        self::assertCount(2, $this->calls);
    }

    public function testValidationErrorIsPermanent(): void
    {
        try {
            $this->client([[422, '{"code":422,"message":"Data validation error","details":{"general":[{"message":"Image too small"}]}}']])->uploadImage(1, 'x', 'y');
            self::fail('Exception attendue');
        } catch (CopyidentException $e) {
            self::assertTrue($e->permanent);
            self::assertStringContainsString('Image too small', $e->getMessage());
        }
    }

    public function testServerErrorIsTemporary(): void
    {
        try {
            $this->client([[503, 'oops'], [503, 'oops'], [503, 'oops'], [503, 'oops']])->uploadImage(1, 'x', 'y');
            self::fail('Exception attendue');
        } catch (CopyidentException $e) {
            self::assertFalse($e->permanent);
        }
    }

    public function testImageNameJoinsTitleAndAlbum(): void
    {
        self::assertSame('Beffroi — Arras de nuit (12)', Copyident::imageName('Beffroi', 'Arras de nuit', 12));
        self::assertSame('Arras de nuit (12)', Copyident::imageName('', 'Arras de nuit', 12));
        $long = Copyident::imageName(str_repeat('é', 300), 'A', 1234);
        self::assertSame(190, mb_strlen($long));
        self::assertStringEndsWith(' (1234)', $long);
    }
}
