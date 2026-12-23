<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller;

use App\Exception\ErrorCode;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Keeps the OpenAPI specification in line with the real API:
 * paths with the /api/v1 prefix, path parameters, responses and the error codes of ErrorCode.
 */
class ApiDocFunctionalTest extends WebTestCase
{
    private const string RATE_PATH = '/api/v1/cbr/rates/{date}/{code}';
    private const string CROSS_RATE_PATH = '/api/v1/cbr/rates/{date}/{code}/{baseCode}';

    /**
     * @return array<mixed>
     */
    private function specification(): array
    {
        $client = static::createClient();
        $client->request('GET', '/api/doc.json');

        $this->assertSame(200, $client->getResponse()->getStatusCode());

        $specification = json_decode((string) $client->getResponse()->getContent(), true);
        $this->assertIsArray($specification);

        return $specification;
    }

    /**
     * @param array<mixed> $operation
     *
     * @return list<string>
     */
    private static function parameterNames(array $operation): array
    {
        $names = array_map(static fn (array $parameter): string => $parameter['name'], $operation['parameters']);
        sort($names);

        return $names;
    }

    public function testDocumentsOnlyApiPathsWithVersionPrefix(): void
    {
        $paths = array_keys($this->specification()['paths']);
        sort($paths);

        $this->assertSame([self::RATE_PATH, self::CROSS_RATE_PATH], $paths);
    }

    public function testPathParametersMatchRoutes(): void
    {
        $paths = $this->specification()['paths'];

        $this->assertSame(['code', 'date'], self::parameterNames($paths[self::RATE_PATH]['get']));
        $this->assertSame(['baseCode', 'code', 'date'], self::parameterNames($paths[self::CROSS_RATE_PATH]['get']));
    }

    public function testDocumentsSuccessAndErrorResponses(): void
    {
        $paths = $this->specification()['paths'];

        foreach ([self::RATE_PATH, self::CROSS_RATE_PATH] as $path) {
            $responses = $paths[$path]['get']['responses'];

            foreach ([200, 400, 404, 500, 502] as $status) {
                $this->assertArrayHasKey($status, $responses, sprintf('%s must document %d', $path, $status));
            }

            $this->assertSame(
                '#/components/schemas/RatesResponse',
                $responses[200]['content']['application/json']['schema']['$ref'],
            );
        }
    }

    public function testResponseSchemaHasRatesDates(): void
    {
        $schema = $this->specification()['components']['schemas']['RatesResponse'];

        $this->assertSame(
            ['date', 'ratesDate', 'previousRatesDate', 'rate', 'baseRate', 'crossRate'],
            $schema['required'],
        );
    }

    public function testErrorCodesMatchErrorCodeEnum(): void
    {
        $documented = $this->specification()['components']['schemas']['Error']['properties']['error']['properties']['code']['enum'];
        $actual = array_map(static fn (ErrorCode $code): string => $code->value, ErrorCode::cases());

        sort($documented);
        sort($actual);

        $this->assertSame($actual, $documented);
    }

    public function testSwaggerUiIsAvailable(): void
    {
        $client = static::createClient();
        $client->request('GET', '/api/doc');

        $this->assertSame(200, $client->getResponse()->getStatusCode());
        $this->assertStringContainsString('text/html', (string) $client->getResponse()->headers->get('Content-Type'));
    }
}
