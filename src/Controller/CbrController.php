<?php

declare(strict_types=1);

namespace App\Controller;

use App\Contract\CbrRatesCalculatorInterface;
use App\Dto\CbrRates\CbrRateRequestDto;
use App\Validator\CbrRates\CbrRatesValidatorInterface;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * OpenAPI: parameters and error responses shared by both endpoints are declared on the class,
 * reusable schemas (RatesResponse, RateValues, Error) live in config/packages/nelmio_api_doc.yaml.
 */
#[Route('/cbr')]
#[OA\Tag(name: 'CBR rates')]
#[OA\Parameter(
    name: 'date',
    description: 'Rate date, from 1992-07-01 to tomorrow (Moscow time).',
    in: 'path',
    required: true,
    schema: new OA\Schema(type: 'string', format: 'date'),
    example: '2024-01-15',
)]
#[OA\Parameter(
    name: 'code',
    description: 'ISO 4217 code of the currency.',
    in: 'path',
    required: true,
    schema: new OA\Schema(type: 'string', pattern: '^[A-Z]{3}$'),
    example: 'USD',
)]
#[OA\Response(
    response: 400,
    description: 'Wrong date format, date out of range or unknown currency code (`validation_error`, see `details`).',
    content: new OA\JsonContent(ref: '#/components/schemas/Error'),
)]
#[OA\Response(
    response: 404,
    description: 'CBR has no rates for the date or no rate for the currency (`rate_not_found`).',
    content: new OA\JsonContent(ref: '#/components/schemas/Error'),
)]
#[OA\Response(
    response: 502,
    description: 'cbr.ru is unavailable (`upstream_unavailable`) or returned invalid data (`parse_error`).',
    content: new OA\JsonContent(ref: '#/components/schemas/Error'),
)]
#[OA\Response(
    response: 500,
    description: 'Unexpected error (`internal_error`).',
    content: new OA\JsonContent(ref: '#/components/schemas/Error'),
)]
final class CbrController extends AbstractController
{
    #[Route('/rates/{date}/{code}', name: 'app_currency', methods: ['GET'])]
    #[OA\Get(
        description: 'Rate of one unit of the currency in roubles (`RUB`) and its change against the previous CBR rates.',
        summary: 'Currency rate in roubles',
    )]
    #[OA\Response(
        response: 200,
        description: 'Rates of the currency, of the rouble and the cross rate.',
        content: new OA\JsonContent(ref: '#/components/schemas/RatesResponse'),
    )]
    public function rate(
        CbrRatesValidatorInterface $validator,
        CbrRatesCalculatorInterface $calculator,
        string $date,
        string $code,
    ): JsonResponse {
        return $this->respond($validator, $calculator, new CbrRateRequestDto($date, $code));
    }

    #[Route('/rates/{date}/{code}/{baseCode}', name: 'app_currency_with_base', methods: ['GET'])]
    #[OA\Get(
        description: 'Rate of one unit of the currency in units of the base currency and its change against the previous CBR rates.',
        summary: 'Cross rate of two currencies',
    )]
    #[OA\Parameter(
        name: 'baseCode',
        description: 'ISO 4217 code of the base currency: `RUB` for roubles (the legacy code `RUR` is accepted as an alias).',
        in: 'path',
        required: true,
        schema: new OA\Schema(type: 'string', pattern: '^[A-Z]{3}$'),
        example: 'EUR',
    )]
    #[OA\Response(
        response: 200,
        description: 'Rates of both currencies and the cross rate.',
        content: new OA\JsonContent(ref: '#/components/schemas/RatesResponse'),
    )]
    public function crossRate(
        CbrRatesValidatorInterface $validator,
        CbrRatesCalculatorInterface $calculator,
        string $date,
        string $code,
        string $baseCode,
    ): JsonResponse {
        return $this->respond($validator, $calculator, new CbrRateRequestDto($date, $code, $baseCode));
    }

    private function respond(
        CbrRatesValidatorInterface $validator,
        CbrRatesCalculatorInterface $calculator,
        CbrRateRequestDto $request,
    ): JsonResponse {
        $validator->validate($request);

        return $this->json($calculator->calculate($request)->toArray());
    }
}
