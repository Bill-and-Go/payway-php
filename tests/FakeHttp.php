<?php

declare(strict_types=1);

namespace BasilBook\Payway\Tests;

use GuzzleHttp\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/** A PSR-18 client answering what the test says, remembering what it was asked. Never ABA. */
final class FakeHttp implements ClientInterface
{
    /** @var list<array{url: string, body: array<string, mixed>, raw: string, headers: array<string, list<string>>}> */
    public array $calls = [];

    /** @var \Closure(RequestInterface): ResponseInterface */
    private \Closure $handler;

    /** @param array<string, mixed>|null $json */
    public static function answering(?array $json, int $status = 200): self
    {
        $fake = new self();
        $fake->answer($json, $status);
        return $fake;
    }

    public static function offline(): self
    {
        $fake = new self();
        $fake->handler = static function (RequestInterface $request): ResponseInterface {
            throw new class ('offline', $request) extends \RuntimeException implements NetworkExceptionInterface {
                public function __construct(string $message, private readonly RequestInterface $request)
                {
                    parent::__construct($message);
                }

                public function getRequest(): RequestInterface
                {
                    return $this->request;
                }
            };
        };
        return $fake;
    }

    /** @param array<string, mixed>|null $json */
    public function answer(?array $json, int $status = 200): void
    {
        $this->handler = static fn (): ResponseInterface => new Response($status, ['content-type' => 'application/json'], $json === null ? '' : json_encode($json, JSON_THROW_ON_ERROR));
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $raw = (string) $request->getBody();
        $this->calls[] = [
            'url' => (string) $request->getUri(),
            'body' => (array) json_decode($raw, true),
            'raw' => $raw,
            'headers' => $request->getHeaders(),
        ];
        return ($this->handler)($request);
    }

    /** @return array{url: string, body: array<string, mixed>, raw: string, headers: array<string, list<string>>} */
    public function last(): array
    {
        $last = end($this->calls);
        if ($last === false) {
            throw new \LogicException('Nothing was sent');
        }
        return $last;
    }
}
