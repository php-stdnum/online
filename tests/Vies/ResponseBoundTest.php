<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use Stdnum\EU\Vat;
use Stdnum\Online\Outcome;
use Stdnum\Online\Transport;
use Stdnum\Online\VerificationVerdict;
use Stdnum\Online\Vies\ViesClient;
use Stdnum\Tests\Vies\Support\InMemoryCache;
use Stdnum\Tests\Vies\Support\QueueHttpClient;

function boundResponse(int $status, string $body): ResponseInterface
{
    $factory = new Psr17Factory();

    return $factory->createResponse($status)->withBody($factory->createStream($body));
}

function boundBody(bool $isValid, string $userError = ''): string
{
    return (string) json_encode(['isValid' => $isValid, 'userError' => $userError, 'name' => '---', 'address' => '---']);
}

function boundVerifier(QueueHttpClient $client): ViesClient
{
    return new ViesClient(new Transport($client, new Psr17Factory()), new InMemoryCache(), 'test-cache-key-secret', 3600);
}

function boundSubject(): Vat
{
    return new Vat('IT70000000011');
}

it('returns a transport error when accessing the response body fails', function (): void {
    $response = $this->createStub(ResponseInterface::class);
    $response->method('getStatusCode')->willReturn(200);
    $response->method('getHeader')->willReturn([]);
    $response->method('getBody')->willThrowException(new RuntimeException('Simulated body access failure.'));

    $result = boundVerifier(new QueueHttpClient($response))->verify(boundSubject());

    expect($result->verdict)->toBe(VerificationVerdict::Undetermined)
        ->and($result->reason)->toBe(Outcome::TransportError)
        ->and($result->trader)->toBeNull();
});

it('reads a seekable response from the beginning after middleware consumed it', function (): void {
    $response = boundResponse(200, boundBody(true, 'VALID'));
    $body = $response->getBody();
    $body->getContents();

    expect($body->tell())->toBe($body->getSize())
        ->and(boundVerifier(new QueueHttpClient($response))->verify(boundSubject())->verdict)->toBe(VerificationVerdict::Positive);
});

it('classifies a failed response rewind as a transport error', function (): void {
    $body = $this->createMock(StreamInterface::class);
    $body->method('isSeekable')->willReturn(true);
    $body->expects($this->once())->method('rewind')->willThrowException(new RuntimeException('Stream rewind failed.'));
    $body->expects($this->never())->method('read');
    $response = boundResponse(200, '')->withBody($body);

    expect(boundVerifier(new QueueHttpClient($response))->verify(boundSubject())->reason)
        ->toBe(Outcome::TransportError);
});

it('returns a retryable transport error when the stream fails after a valid-looking chunk', function (): void {
    $stream = $this->createStub(StreamInterface::class);
    $stream->method('tell')->willReturn(0);
    $stream->method('getSize')->willReturn(null);
    $stream->method('eof')->willReturn(false);
    $served = false;
    $stream->method('read')->willReturnCallback(static function () use (&$served): string {
        if ($served) {
            throw new RuntimeException('Simulated read timeout.');
        }

        $served = true;

        return boundBody(true, 'VALID');
    });
    $client = new QueueHttpClient(
        boundResponse(200, '')->withBody($stream),
        boundResponse(200, boundBody(true, 'VALID')),
    );
    $verifier = boundVerifier($client);
    $subject = boundSubject();

    $result = $verifier->verify($subject);

    expect($result->verdict)->toBe(VerificationVerdict::Undetermined)
        ->and($result->reason)->toBe(Outcome::TransportError)
        ->and($result->trader)->toBeNull()
        ->and($verifier->verify($subject)->verdict)->toBe(VerificationVerdict::Positive)
        ->and($client->calls)->toBe(2);
});

it('requires a complete response before accepting a valid-looking prefix', function (): void {
    $body = $this->createStub(StreamInterface::class);
    $body->method('tell')->willReturn(0);
    $body->method('getSize')->willReturn(null);
    $body->method('eof')->willReturn(false);
    // A nonblocking body can run out of available bytes before the message ends.
    $body->method('read')->willReturn(boundBody(true, 'VALID'), '');
    $response = boundResponse(200, '')->withBody($body);
    $result = boundVerifier(new QueueHttpClient($response))->verify(boundSubject());

    expect($result->reason)->toBe(Outcome::Unavailable);
});

it('declines an advertised over-limit response before reading any bytes', function (): void {
    $body = $this->createMock(StreamInterface::class);
    $body->method('getSize')->willReturn(65537);
    $body->expects($this->never())->method('read');
    $response = boundResponse(200, '')->withBody($body);

    expect(boundVerifier(new QueueHttpClient($response))->verify(boundSubject())->reason)
        ->toBe(Outcome::TooLarge);
});

it('accepts a complete 64 KiB verdict from a known-size stream', function (): void {
    $json = boundBody(true, 'VALID');
    $body = str_pad($json, 65536, ' ');
    $response = boundResponse(200, $body);

    expect(boundVerifier(new QueueHttpClient($response))->verify(boundSubject())->verdict)->toBe(VerificationVerdict::Positive);
});

it('accepts exactly 64 KiB when a stream signals EOF in its final nonempty read', function (): void {
    $stream = (new Psr17Factory())->createStream(str_pad(boundBody(true, 'VALID'), 65536, ' '));
    $body = $this->createMock(StreamInterface::class);
    $body->method('isSeekable')->willReturn(false);
    $body->expects($this->never())->method('rewind');
    $body->method('tell')->willReturn(0);
    $body->method('getSize')->willReturn(null);
    $body->method('eof')->willReturnCallback(fn (): bool => $stream->tell() === 65536);
    $body->method('read')->willReturnCallback($stream->read(...));
    $response = boundResponse(200, '')->withBody($body);

    expect(boundVerifier(new QueueHttpClient($response))->verify(boundSubject())->verdict)->toBe(VerificationVerdict::Positive);
});

it('checks for excess bytes following a valid 64 KiB prefix of an unknown-size response', function (): void {
    $stream = (new Psr17Factory())->createStream(str_pad(boundBody(true, 'VALID'), 65536, ' ').' ');
    $body = $this->createStub(StreamInterface::class);
    $body->method('tell')->willReturn(0);
    $body->method('getSize')->willReturn(null);
    $body->method('eof')->willReturnCallback($stream->eof(...));
    $body->method('read')->willReturnCallback($stream->read(...));
    $response = boundResponse(200, '')->withBody($body);

    expect(boundVerifier(new QueueHttpClient($response))->verify(boundSubject())->reason)
        ->toBe(Outcome::TooLarge);
});

it('an over-limit response body is bounded to undetermined, not materialised', function (): void {
    // A 10 MB body with a known size: the bound rejects it on the advertised size,
    // before reading a byte.
    $huge = str_repeat('7', 10_000_000);
    $vies = boundVerifier(new QueueHttpClient(boundResponse(200, $huge)));

    // Warm up so first-call autoload/JIT noise is excluded from the delta.
    boundVerifier(new QueueHttpClient(boundResponse(200, boundBody(true, 'VALID'))))->verify(boundSubject());

    memory_reset_peak_usage();
    $before = memory_get_peak_usage();
    $result = $vies->verify(boundSubject());
    $delta = memory_get_peak_usage() - $before;

    expect($result->verdict)->toBe(VerificationVerdict::Undetermined)
        ->and($result->reason)->toBe(Outcome::TooLarge)
        ->and($result->verdict)->not->toBe(VerificationVerdict::Negative)
        // The whole point: the 10 MB body is NOT copied into a PHP string, let alone
        // decoded on top of it. Pre-fix this allocated ~2x the body.
        ->and($delta)->toBeLessThan(1_048_576, sprintf('over-limit body materialised %d bytes', $delta));
});

it('a large body just under the limit is still read and interpreted (no false reject)', function (): void {
    // Pad a genuine positive verdict with whitespace to ~60 KiB — under the 64 KiB
    // bound — and confirm it is parsed normally, so the bound cannot refuse a real
    // (even verbose) response.
    $padded = str_repeat(' ', 60_000).boundBody(true, 'VALID');   // leading whitespace is JSON-insignificant
    expect(strlen($padded))->toBeLessThan(65536);

    $result = boundVerifier(new QueueHttpClient(boundResponse(200, $padded)))->verify(boundSubject());

    expect($result->verdict)->toBe(VerificationVerdict::Positive)
        ->and($result->verdict)->not->toBe(VerificationVerdict::Undetermined);
});

it('an unknown-size streaming body is read in bounded chunks and cannot exhaust memory', function (): void {
    // The defence-in-depth path: a body that omits its size (getSize()===null) and
    // would stream far past the cap. readBounded() stops at the cap regardless.
    $streamingHuge = new class () implements StreamInterface {
        private int $served = 0;

        private const TOTAL = 5_000_000; // 5 MB, well over the 64 KiB cap

        public function read(mixed $length): string
        {
            $n = max(0, min($length, self::TOTAL - $this->served));
            $this->served += $n;

            return str_repeat('7', $n);
        }

        public function eof(): bool
        {
            return $this->served >= self::TOTAL;
        }

        public function getSize(): ?int
        {
            return null; // size unknown — forces the chunked path
        }

        public function __toString(): string
        {
            return '';
        }

        public function close(): void
        {
        }

        public function detach()
        {
            return null;
        }

        public function tell(): int
        {
            return $this->served;
        }

        public function isSeekable(): bool
        {
            return false;
        }

        public function seek(mixed $offset, mixed $whence = SEEK_SET): void
        {
        }

        public function rewind(): void
        {
        }

        public function isWritable(): bool
        {
            return false;
        }

        public function write(mixed $string): int
        {
            return 0;
        }

        public function isReadable(): bool
        {
            return true;
        }

        public function getContents(): string
        {
            return '';
        }

        public function getMetadata(mixed $key = null): mixed
        {
            return null;
        }
    };

    $client = new QueueHttpClient(boundResponse(200, '')->withBody($streamingHuge));

    memory_reset_peak_usage();
    $before = memory_get_peak_usage();
    $result = boundVerifier($client)->verify(boundSubject());
    $delta = memory_get_peak_usage() - $before;

    expect($result->verdict)->toBe(VerificationVerdict::Undetermined)
        ->and($result->reason)->toBe(Outcome::TooLarge)
        ->and($delta)->toBeLessThan(1_048_576, sprintf('streaming body read %d bytes past the cap', $delta));
});
